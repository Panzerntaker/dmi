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
        }

        // wave-18: mb_strtolower (strtolower byte-wise tidak menurunkan
        // É/İ). İ (U+0130) dipetakan eksplisit ke i menyamai folding
        // utf8mb4_unicode_ci yang terbukti di lane 1.
        $email = strtr($email, ["\u{0130}" => 'i']);

        return mb_strtolower($email, 'UTF-8');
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
