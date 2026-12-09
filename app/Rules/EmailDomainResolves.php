<?php

namespace App\Rules;

use App\Support\DisposableEmail;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Pastikan domain email benar-benar ada (punya record MX atau A).
 *
 * Menggantikan `email:rfc,dns` bawaan karena dua alasan:
 *
 * 1. **Fail-open.** `dns` bawaan menolak alamat sah ketika resolver sedang
 *    bermasalah. Pada STB ini lookup domain tak dikenal bisa memakan ~550 ms,
 *    dan kegagalan resolusi sementara akan memblokir pendaftaran yang sah.
 *    Aturan ini hanya menolak bila resolver MENJAWAB bahwa domain tidak ada.
 *
 * 2. **Allowlist.** Domain internal dan domain lembaga yang belum dipublikasikan
 *    ke DNS tetap harus bisa mendaftar (mis. `@dharmasagi.local` untuk staf).
 *
 * Tujuan utamanya menutup domain yang jelas fiktif (`example.invalid`,
 * `test.local`) yang lolos `email:rfc` karena RFC 5322 hanya memeriksa sintaks.
 */
class EmailDomainResolves implements ValidationRule
{
    /**
     * Pengganti resolver untuk pengujian.
     *
     * Tanpa ini, setiap test yang menyentuh validasi email memanggil DNS
     * SUNGGUHAN: lambat, tidak deterministik, dan gagal saat mesin uji tanpa
     * jaringan. Test menyetelnya lewat `EmailDomainResolves::fakeDomainResolver()`.
     *
     * @var (\Closure(string): bool)|null
     */
    private static ?\Closure $domainResolver = null;

    /**
     * @param  (\Closure(string): bool)|null  $resolver
     */
    public static function fakeDomainResolver(?\Closure $resolver): void
    {
        self::$domainResolver = $resolver;
    }
    /**
     * Domain yang selalu diterima tanpa lookup DNS.
     *
     * @var list<string>
     */
    private const ALLOWLIST = [
        'dharmasagi.local',
        'dharmasagi.co.id',
        'dmi.co.id',
        'example.com',
        'example.org',
        'example.net',
    ];

    /**
     * TLD yang secara RFC dijamin tidak akan pernah ada di DNS.
     *
     * @var list<string>
     */
    private const RESERVED_TLDS = [
        'invalid',
        'test',
        'localhost',
        // `.local` adalah TLD mDNS (RFC 6762) — tidak pernah ada di DNS publik.
        'local',
        'internal',
        'example',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (! DisposableEmail::hasPublicDomain($value)) {
            $fail('Alamat email harus memakai domain publik yang valid (contoh: nama@domain.com).');

            return;
        }

        $domain = DisposableEmail::domainOf($value);

        if (in_array($domain, self::ALLOWLIST, true)) {
            return;
        }

        $tld = substr((string) strrchr($domain, '.'), 1);
        if (in_array($tld, self::RESERVED_TLDS, true)) {
            $fail('Domain email tersebut tidak valid (TLD khusus/percobaan). Gunakan domain email aktif.');

            return;
        }

        // Fail-open: hanya tolak bila resolver memberi jawaban negatif yang jelas.
        if (! $this->domainHasRecords($domain)) {
            $fail('Domain email tersebut tidak ditemukan. Periksa kembali alamat email Anda.');
        }
    }

    /**
     * True bila domain punya MX atau A/AAAA, atau bila resolver tidak bisa
     * dipakai (fail-open — jangan hukum pengguna atas gangguan jaringan).
     */
    /**
     * Hasil lookup di-cache: satu pendaftaran bisa memicu beberapa pemeriksaan,
     * dan domain yang sama tidak perlu di-resolve berulang kali.
     */
    private function domainHasRecords(string $domain): bool
    {
        $cacheKey = 'dmi:email:dns:'.sha1($domain);

        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (is_bool($cached)) {
            return $cached;
        }

        $resolved = $this->resolveDomain($domain);

        // Positif 6 jam, negatif 5 menit (lihat resolveDomain()).
        \Illuminate\Support\Facades\Cache::put(
            $cacheKey,
            $resolved,
            $resolved ? now()->addHours(6) : now()->addMinutes(5)
        );

        return $resolved;
    }

    /**
     * Apakah domain ini dianggap ada.
     *
     * Hanya MX yang diperiksa. Sebelumnya berantai `MX -> A -> AAAA -> DNS_ANY`,
     * dan setiap tautan adalah lookup jaringan SINKRON di dalam request:
     * terukur 264 ms untuk domain tanpa MX, dan ~5 detik saat resolver lambat
     * (`checkdnsrr('gmail.com','A')`). Dengan `pm.max_children` kecil, beberapa
     * pendaftaran bersamaan cukup untuk menghabiskan seluruh worker FPM.
     *
     * Alasannya MX cukup: alamat email yang benar-benar menerima surat selalu
     * punya MX (provider surel mewajibkannya). Domain tanpa MX tidak bisa
     * menerima email verifikasi/reset, jadi menolaknya justru benar.
     *
     * Fail-open dijaga: bila resolver tidak bisa dihubungi (`false`), domain
     * dianggap ada. Kita tidak menghukum pengguna atas gangguan jaringan.
     *
     * Hasil negatif di-cache lebih pendek (5 menit) daripada hasil positif
     * (6 jam): NXDOMAIN sementara karena resolver bermasalah tidak boleh
     * mengunci domain sah selama berjam-jam.
     */
    private function resolveDomain(string $domain): bool
    {
        if (self::$domainResolver !== null) {
            return (bool) (self::$domainResolver)($domain);
        }

        $raw = @dns_get_record($domain, DNS_MX);

        if ($raw === false) {
            // Resolver error/timeout: jangan blokir pendaftaran.
            return true;
        }

        return $raw !== [];
    }
}
