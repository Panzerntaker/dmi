<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Kunci login per AKUN — satu sumber kebenaran untuk web DAN API.
 *
 * Sebelumnya kedua transport memelihara penghitungnya sendiri dengan kunci
 * cache berbeda dan ambang berbeda:
 *
 *   web : `login-lock:`, `login-fail:` — 5 kegagalan / 600 detik
 *   API : `login:fail:`, `login:fail:<...>:until` — 10 kegagalan / 900 detik
 *
 * Karena kuncinya berbeda, keduanya tidak saling melihat. Penyerang yang
 * bergantian memakai web dan API mendapat jatah EFEKTIF 15 tebakan per jendela,
 * bukan 5 atau 10. Kunci yang sama sekarang dipakai oleh keduanya.
 *
 * PILIHAN AMBANG: 5 kegagalan / 600 detik untuk kedua transport.
 *
 *   1. Ini yang LEBIH KETAT di antara dua kontrak lama (web 5/600, API 10/900).
 *      Menyatukan ke 10/900 justru melonggarkan web dari 5 menjadi 10 — regresi
 *      keamanan, bukan perbaikan.
 *   2. Jendela 600 detik lebih pendek, dan itu penting sekarang: sejak
 *      AUTH380-06 kunci menolak kata sandi BENAR juga, jadi setiap menit kunci
 *      adalah menit pemilik akun ikut tertahan. Jendela lebih pendek memperkecil
 *      permukaan DoS tertarget tanpa melemahkan batas tebakan (5 per 10 menit
 *      per akun, tidak bisa dikalahkan rotasi IP).
 *   3. Tidak ada verifikasi eksternal yang bergantung pada angka 10/900:
 *      temuan yang diverifikasi pentester adalah ORACLE-nya (kata sandi benar
 *      dilayani saat terkunci), bukan ambangnya.
 *
 * Catatan: penghitung di sini hanya berlaku saat kredensial SALAH. Percobaan
 * saat akun terkunci keluar lebih awal (kunci diperiksa sebelum verifikasi)
 * sehingga tidak pernah menambah atau memperpanjang kunci.
 */
final class LoginLockout
{
    /** Jumlah kegagalan yang memicu kunci. */
    public const MAX_FAILURES = 5;

    /** Lama jendela kunci, detik. */
    public const LOCK_SECONDS = 600;

    /**
     * Lama jendela penghitung kegagalan, detik.
     *
     * HARUS sama dengan jendela yang diklaim (5 gagal / 600 detik). Dulu 3600,
     * sehingga empat salah ketik yang tersebar dalam 59 menit + satu lagi
     * langsung mengunci — perilakunya 5 gagal per JAM, bukan per 10 menit.
     */
    public const WINDOW_SECONDS = 600;

    /**
     * Normalisasi kunci email: NFKC + lowercase + trim. MariaDB
     * utf8mb4_unicode_ci menyamakan NFC≡NFD dan İ≡i saat lookup akun
     * (wave-18 L1-F1), jadi kunci lockout WAJIB menyamakan keduanya —
     * tanpa ini penyerang mengunci bucket varian lalu login bebas
     * lewat varian lain. intl selalu tersedia (dependensi NFKC legacy).
     */
    public static function normalizeEmail(string $email): string
    {
        $email = trim($email);
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($email, \Normalizer::FORM_KC);
            if ($normalized !== false) {
                $email = $normalized;
            }
        }

        // W20 (LOCKOUT-VARIANT-BYPASS): BUANG AKSEN. utf8mb4_unicode_ci
        // mengabaikan weight sekunder, jadi lookup `User::where('email', ...)`
        // menemukan akun kanonik untuk "récon@..." persis seperti
        // "recon@...". Kunci lockout yang tidak ikut membuang aksen membuat
        // tiap varian menjadi bucket BARU: 5 tebakan salah per varian dan
        // ambang 5/600 detik tidak pernah tercapai (diverifikasi live di
        // d6a47ba). NFD + buang nonspacing mark = pemetaan yang sama dengan
        // kolasi. Karena users.email unik di bawah kolasi itu, dua akun yang
        // hanya berbeda aksen memang tidak bisa hidup berdampingan, jadi
        // bucket bersama di sini bukan tabrakan palsu.
        if (class_exists(\Transliterator::class)) {
            $fold = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');
            if ($fold instanceof \Transliterator) {
                $email = (string) $fold->transliterate($email);
            }
        } elseif (function_exists('iconv')) {
            // STB php8.3-intl ABSENT (risiko LOCKOUT-VARIANT-BYPASS): pangkas
            // aksen ke ASCII via iconv agar kunci tidak terpecah per varian.
            // //IGNORE membuang karakter yang tidak terpeta, bukan gagal total.
            $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $email);
            if ($folded !== false && $folded !== '') {
                $email = $folded;
            }
        } else {
            // Tanpa intl DAN tanpa iconv: buang combining mark (bentuk NFD:
            // "e" + U+0301 -> "e") lalu petakan huruf beraksen Latin-1/
            // Latin-A lewat tabel di bawah. Tetap hanya memori, tanpa I/O.
            $stripped = preg_replace(
                '/[\x{0300}-\x{036F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}\x{20D0}-\x{20FF}\x{FE20}-\x{FE2F}]/u',
                '',
                $email
            );
            if ($stripped !== null) {
                $email = $stripped;
            }
            static $accentMap = null;
            if ($accentMap === null) {
                $accentMap = self::accentFoldMap();
            }
            $email = strtr($email, $accentMap);
        }

        // wave-18: mb_strtolower (strtolower byte-wise tidak menurunkan
        // É/İ). İ (U+0130) dipetakan eksplisit ke i menyamai folding
        // utf8mb4_unicode_ci yang terbukti di lane 1.
        $email = strtr($email, ["\u{0130}" => 'i']);

        return mb_strtolower($email, 'UTF-8');
    }

    /**
     * Tabel lipat aksen untuk jalur terakhir tanpa intl/iconv.
     *
     * Mengikuti NFKD + buang mark untuk Latin-1/Latin Extended-A, dengan
     * pengecualian huruf khusus tanpa dekomposisi: ß→ss, æ→ae, œ→oe,
     * ø→o, þ→th, đ→d, ł→l, ð→d, ĳ→ij, ſ→s, ı→i, İ→I (diturunkan
     * berikutnya). Huruf di luar blok ini (mis. yunani/krilik beraksen)
     * tidak terlipat di jalur ini — iconv/intl menutupinya; lihat catatan
     * di docs. Kembalikan huruf besar agar mb_strtolower menyatukannya.
     */
    private static function accentFoldMap(): array
    {
        return [
            "\u{00C0}" => 'A', "\u{00C1}" => 'A', "\u{00C2}" => 'A', "\u{00C3}" => 'A',
            "\u{00C4}" => 'A', "\u{00C5}" => 'A', "\u{00C6}" => 'AE', "\u{00C7}" => 'C',
            "\u{00C8}" => 'E', "\u{00C9}" => 'E', "\u{00CA}" => 'E', "\u{00CB}" => 'E',
            "\u{00CC}" => 'I', "\u{00CD}" => 'I', "\u{00CE}" => 'I', "\u{00CF}" => 'I',
            "\u{00D0}" => 'D', "\u{00D1}" => 'N', "\u{00D2}" => 'O', "\u{00D3}" => 'O',
            "\u{00D4}" => 'O', "\u{00D5}" => 'O', "\u{00D6}" => 'O', "\u{00D8}" => 'O',
            "\u{00D9}" => 'U', "\u{00DA}" => 'U', "\u{00DB}" => 'U', "\u{00DC}" => 'U',
            "\u{00DD}" => 'Y', "\u{00DE}" => 'TH', "\u{00DF}" => 'ss',
            "\u{00E0}" => 'a', "\u{00E1}" => 'a', "\u{00E2}" => 'a', "\u{00E3}" => 'a',
            "\u{00E4}" => 'a', "\u{00E5}" => 'a', "\u{00E6}" => 'ae', "\u{00E7}" => 'c',
            "\u{00E8}" => 'e', "\u{00E9}" => 'e', "\u{00EA}" => 'e', "\u{00EB}" => 'e',
            "\u{00EC}" => 'i', "\u{00ED}" => 'i', "\u{00EE}" => 'i', "\u{00EF}" => 'i',
            "\u{00F0}" => 'd', "\u{00F1}" => 'n', "\u{00F2}" => 'o', "\u{00F3}" => 'o',
            "\u{00F4}" => 'o', "\u{00F5}" => 'o', "\u{00F6}" => 'o', "\u{00F8}" => 'o',
            "\u{00F9}" => 'u', "\u{00FA}" => 'u', "\u{00FB}" => 'u', "\u{00FC}" => 'u',
            "\u{00FD}" => 'y', "\u{00FE}" => 'th', "\u{00FF}" => 'y',
            "\u{0100}" => 'A', "\u{0101}" => 'a', "\u{0102}" => 'A', "\u{0103}" => 'a',
            "\u{0104}" => 'A', "\u{0105}" => 'a', "\u{0106}" => 'C', "\u{0107}" => 'c',
            "\u{0108}" => 'C', "\u{0109}" => 'c', "\u{010A}" => 'C', "\u{010B}" => 'c',
            "\u{010C}" => 'C', "\u{010D}" => 'c', "\u{010E}" => 'D', "\u{010F}" => 'd',
            "\u{0110}" => 'D', "\u{0111}" => 'd', "\u{0112}" => 'E', "\u{0113}" => 'e',
            "\u{0114}" => 'E', "\u{0115}" => 'e', "\u{0116}" => 'E', "\u{0117}" => 'e',
            "\u{0118}" => 'E', "\u{0119}" => 'e', "\u{011A}" => 'E', "\u{011B}" => 'e',
            "\u{011C}" => 'G', "\u{011D}" => 'g', "\u{011E}" => 'G', "\u{011F}" => 'g',
            "\u{0120}" => 'G', "\u{0121}" => 'g', "\u{0122}" => 'G', "\u{0123}" => 'g',
            "\u{0124}" => 'H', "\u{0125}" => 'h', "\u{0128}" => 'I', "\u{0129}" => 'i',
            "\u{012A}" => 'I', "\u{012B}" => 'i', "\u{012C}" => 'I', "\u{012D}" => 'i',
            "\u{012E}" => 'I', "\u{012F}" => 'i', "\u{0130}" => 'I', "\u{0131}" => 'i',
            "\u{0132}" => 'IJ', "\u{0133}" => 'ij', "\u{0134}" => 'J', "\u{0135}" => 'j',
            "\u{0136}" => 'K', "\u{0137}" => 'k', "\u{0139}" => 'L', "\u{013A}" => 'l',
            "\u{013B}" => 'L', "\u{013C}" => 'l', "\u{013D}" => 'L', "\u{013E}" => 'l',
            "\u{0141}" => 'L', "\u{0142}" => 'l', "\u{0143}" => 'N', "\u{0144}" => 'n',
            "\u{0145}" => 'N', "\u{0146}" => 'n', "\u{0147}" => 'N', "\u{0148}" => 'n',
            "\u{014C}" => 'O', "\u{014D}" => 'o', "\u{014E}" => 'O', "\u{014F}" => 'o',
            "\u{0150}" => 'O', "\u{0151}" => 'o', "\u{0152}" => 'OE', "\u{0153}" => 'oe',
            "\u{0154}" => 'R', "\u{0155}" => 'r', "\u{0156}" => 'R', "\u{0157}" => 'r',
            "\u{0158}" => 'R', "\u{0159}" => 'r', "\u{015A}" => 'S', "\u{015B}" => 's',
            "\u{015C}" => 'S', "\u{015D}" => 's', "\u{015E}" => 'S', "\u{015F}" => 's',
            "\u{0160}" => 'S', "\u{0161}" => 's', "\u{0162}" => 'T', "\u{0163}" => 't',
            "\u{0164}" => 'T', "\u{0165}" => 't', "\u{0168}" => 'U', "\u{0169}" => 'u',
            "\u{016A}" => 'U', "\u{016B}" => 'u', "\u{016C}" => 'U', "\u{016D}" => 'u',
            "\u{016E}" => 'U', "\u{016F}" => 'u', "\u{0170}" => 'U', "\u{0171}" => 'u',
            "\u{0172}" => 'U', "\u{0173}" => 'u', "\u{0174}" => 'W', "\u{0175}" => 'w',
            "\u{0176}" => 'Y', "\u{0177}" => 'y', "\u{0178}" => 'Y', "\u{0179}" => 'Z',
            "\u{017A}" => 'z', "\u{017B}" => 'Z', "\u{017C}" => 'z', "\u{017D}" => 'Z',
            "\u{017E}" => 'z', "\u{017F}" => 's',
        ];
    }

    private static function failKey(string $email): string
    {
        return 'login-fail:'.sha1(self::normalizeEmail($email));
    }

    private static function untilKey(string $email): string
    {
        return self::failKey($email).':until';
    }

    /**
     * Waktu (unix) sampai kunci berakhir, atau null bila tidak terkunci.
     */
    public static function lockedUntil(string $email): ?int
    {
        $until = Cache::get(self::untilKey($email));

        // JANGAN `is_int()`. RedisStore/MemcachedStore mengembalikan nilai
        // numerik sebagai STRING, dan NullStore sebagai null; dengan cek tipe
        // ketat, kunci terbaca null SELAMANYA dan lockout mati senyap begitu
        // CACHE_STORE dipindah dari array/file.
        $until = filter_var($until, FILTER_VALIDATE_INT);

        if ($until === false || $until <= time()) {
            return null;
        }

        return $until;
    }

    public static function isLocked(string $email): bool
    {
        return self::lockedUntil($email) !== null;
    }

    /**
     * Sisa menit kunci, minimal 1. Hanya dipanggil saat terkunci.
     */
    public static function remainingMinutes(string $email): int
    {
        $until = self::lockedUntil($email);

        if ($until === null) {
            return 0;
        }

        return max(1, (int) ceil(($until - time()) / 60));
    }

    /**
     * Catat satu kegagalan kredensial. Mengembalikan jumlah kegagalan dalam
     * jendela sekarang, dan mengunci akun saat ambang tercapai.
     */
    public static function registerFailure(string $email): int
    {
        // wave-17 H1-T5: increment store file tidak atomik (read-modify-
        // write) sehingga kegagalan konkuren hilang sebelum ambang.
        // Bungkus dengan lock bila store mendukungnya; database store
        // sudah atomik namun lock tetap aman (block pendek).
        $lock = Cache::lock('lockout:'.sha1(self::normalizeEmail($email)), 5);
        try {
            $lock->block(3);
        } catch (\Throwable) {
            // Timeout lock: lanjut tanpa lock daripada menggagalkan login.
        }
        try {
            return self::registerFailureLocked($email);
        } finally {
            try { $lock->release(); } catch (\Throwable) { }
        }
    }

    private static function registerFailureLocked(string $email): int
    {
        // wave-19 F2: kunci yang sudah terpasang TIDAK boleh memulai
        // jendela counter baru. Sebelumnya kegagalan yang dicatat burst
        // setelah ambang me-forget counter lalu increment kembali ke 1,
        // sehingga urutan 1,2,3,4,5,1,2,... memberi evaluasi tak terbatas
        // di jendela yang sama. Di belakang kunci, laporkan ambang dan
        // jangan sentuh counter sama sekali.
        if (self::isLocked($email)) {
            return self::MAX_FAILURES;
        }

        $failKey = self::failKey($email);

        Cache::add($failKey, 0, now()->addSeconds(self::WINDOW_SECONDS));
        $failures = (int) Cache::increment($failKey);

        if ($failures < self::MAX_FAILURES) {
            return $failures;
        }

        // TTL entri `until` HARUS >= LOCK_SECONDS. Memakai WINDOW_SECONDS
        // membuat kunci terhapus sebelum waktunya bila WINDOW kelak diperpendek
        // di bawah LOCK — lockout jadi fail-open tanpa gejala.
        Cache::put(
            self::untilKey($email),
            time() + self::LOCK_SECONDS,
            now()->addSeconds(max(self::WINDOW_SECONDS, self::LOCK_SECONDS))
        );
        Cache::forget($failKey);

        return $failures;
    }

    /**
     * Login berhasil: bersihkan penghitung dan kunci.
     */
    public static function clear(string $email): void
    {
        Cache::forget(self::failKey($email));
        Cache::forget(self::untilKey($email));
    }
}
