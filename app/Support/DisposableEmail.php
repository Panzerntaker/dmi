<?php

namespace App\Support;

/**
 * Deteksi alamat email sekali-pakai (temp mail / disposable).
 *
 * Sumber data: `resources/data/disposable-email-domains.txt` (daftar domain
 * publik disposable-email-domains, ~10.5k entri) ditambah daftar fragmen merek
 * layanan temp-mail yang tidak ambigu. Pemeriksaan murni lokal (tanpa DNS)
 * supaya tidak menambah latensi maupun ketergantungan jaringan pada form
 * pendaftaran; domain yang tidak ada di daftar tetap diterima.
 *
 * Kebijakan: domain umum (gmail, yahoo, proton, dsb.) TIDAK pernah diblokir.
 * Yang diblokir hanya domain yang memang menjual/menyediakan kotak surat
 * sementara, beserta subdomainnya.
 */
final class DisposableEmail
{
    /**
     * Fragmen merek temp-mail. Dicocokkan sebagai substring pada label domain,
     * jadi `mail.tempmail.co` dan `tempmail-asia.net` ikut tertangkap.
     *
     * Hanya fragmen yang tidak mungkin muncul pada domain institusi sah —
     * jangan tambahkan kata umum seperti "mail", "temp", atau "trash".
     *
     * @var list<string>
     */
    private const BRAND_FRAGMENTS = [
        'tempmail',
        'temp-mail',
        'tempinbox',
        'temporarymail',
        '10minutemail',
        '10minmail',
        '20minutemail',
        'minutemail',
        'guerrillamail',
        'mailinator',
        'yopmail',
        'trashmail',
        'trash-mail',
        'throwawaymail',
        'mailnesia',
        'getnada',
        'mohmal',
        'maildrop',
        'mintemail',
        '1secmail',
        'dispostable',
        'discardmail',
        'fakemail',
        'fakeinbox',
        'burnermail',
        'spamgourmet',
        'emailondeck',
        'mailsac',
        'luxusmail',
        'etempmail',
        'mailcatch',
    ];

    /**
     * Domain yang sengaja diizinkan walau cocok pola, mis. domain internal
     * untuk pengujian. Jangan diisi domain temp-mail sungguhan.
     *
     * @var list<string>
     */
    private const ALLOWLIST = [
        'example.com',
        'example.org',
        'example.net',
        'dharmasagi.local',
    ];

    /**
     * @var array<string, true>|null
     */
    private static ?array $blockedDomains = null;

    /**
     * Lokasi daftar domain, dihitung dari letak berkas ini (app/Support) supaya
     * tidak bergantung pada container Laravel — kelas ini juga dipakai di unit
     * test murni yang tidak mem-boot aplikasi.
     */
    public static function blocklistPath(): string
    {
        return dirname(__DIR__, 2).'/resources/data/disposable-email-domains.txt';
    }

    /**
     * Apakah domain email termasuk penyedia surat sementara.
     */
    public static function isDisposable(string $email): bool
    {
        $domain = self::domainOf($email);

        if ($domain === '') {
            return false;
        }

        if (in_array($domain, self::ALLOWLIST, true)) {
            return false;
        }

        // Cocok persis, atau merupakan subdomain dari domain terblokir.
        $candidate = $domain;
        while ($candidate !== '') {
            if (isset(self::blocked()[$candidate])) {
                return true;
            }

            $dot = strpos($candidate, '.');
            if ($dot === false) {
                break;
            }
            $candidate = substr($candidate, $dot + 1);
        }

        foreach (self::BRAND_FRAGMENTS as $fragment) {
            if (str_contains($domain, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Domain (huruf kecil, tanpa titik di ujung) dari sebuah alamat email.
     */
    public static function domainOf(string $email): string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false) {
            return '';
        }

        return rtrim(substr($email, $at + 1), '.');
    }

    /**
     * Domain harus memakai TLD sungguhan (mengandung titik). Menolak
     * `user@localhost` yang lolos aturan `email:rfc`.
     */
    public static function hasPublicDomain(string $email): bool
    {
        $domain = self::domainOf($email);

        return $domain !== '' && str_contains($domain, '.') && ! str_ends_with($domain, '.');
    }

    /**
     * @return array<string, true>
     */
    private static function blocked(): array
    {
        if (self::$blockedDomains !== null) {
            return self::$blockedDomains;
        }

        $path = self::blocklistPath();
        $map = [];

        if (is_readable($path)) {
            $handle = fopen($path, 'rb');

            if ($handle !== false) {
                while (($line = fgets($handle)) !== false) {
                    $line = strtolower(trim($line));

                    // Abaikan komentar/baris kosong.
                    if ($line === '' || $line[0] === '#') {
                        continue;
                    }

                    $map[$line] = true;
                }

                fclose($handle);
            }
        }

        return self::$blockedDomains = $map;
    }
}
