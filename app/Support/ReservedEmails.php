<?php

namespace App\Support;

/**
 * Alamat email yang tidak boleh didaftarkan sendiri oleh publik.
 *
 * Bukan soal eskalasi hak akses (peran tetap ditentukan allowlist `admins`),
 * melainkan kredibilitas dan pencegahan penyalahgunaan alur reset kata sandi:
 * alamat seperti `admin@…` yang dipegang pihak lain membuat korespondensi
 * resmi lembaga bisa dibelokkan.
 */
final class ReservedEmails
{
    /**
     * Local-part yang dicadangkan pada domain apa pun.
     *
     * @var list<string>
     */
    private const RESERVED_LOCAL_PARTS = [
        'admin',
        'administrator',
        'admisi',
        'admission',
        'billing',
        'cs',
        'customercare',
        'help',
        'helpdesk',
        'hr',
        'info',
        'keuangan',
        'legal',
        'marketing',
        'noreply',
        'no-reply',
        'operator',
        'owner',
        'pembayaran',
        'pendaftaran',
        'postmaster',
        'root',
        'security',
        'support',
        'sysadmin',
        'tuk',
        'webmaster',
    ];

    /**
     * Domain lembaga: SEMUA local-part di sini dicadangkan.
     *
     * @var list<string>
     */
    private const RESERVED_DOMAINS = [
        'dharmasagi.local',
        'dmi.co.id',
    ];

    public static function isReserved(string $email): bool
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false) {
            return false;
        }

        $local = substr($email, 0, $at);
        // wave-17 H5-F07: trailing dot (user@dmi.co.id.) dan subdomain
        // lembaga (mail.dmi.co.id) menunjuk host yang sama — normalisasi.
        $domain = rtrim(substr($email, $at + 1), '.');

        if (in_array($domain, self::RESERVED_DOMAINS, true)) {
            return true;
        }
        foreach (self::RESERVED_DOMAINS as $reservedDomain) {
            if (str_ends_with($domain, '.'.$reservedDomain)) {
                return true;
            }
        }

        return in_array($local, self::RESERVED_LOCAL_PARTS, true);
    }
}
