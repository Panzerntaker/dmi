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
     * Kunci lockout mengikuti kesamaan lookup akun di `utf8mb4_unicode_ci`:
     * varian yang kolasi samakan (ß≡ss, œ≡oe, ligature, ªº, ZWSP,
     * fullwidth, ②≡2, aksen, İ≡i) satu bucket; yang kolasi bedakan
     * (æ, ø, ł, đ, þ, ı, ð, µ, ẞ, soft-hyphen) beda bucket. Transliterator
     * dan iconv tidak dipakai sebagai sumber pemetaan — yang pertama
     * membiarkan ß/œ terpisah, yang kedua menyamakan juga pasangan yang
     * kolasi bedakan dan menghancurkan non-Latin ke `?`.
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

        static $specialMap = null;
        if ($specialMap === null) {
            $specialMap = self::specialFoldMap();
        }
        $email = strtr($email, $specialMap);

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($email, \Normalizer::FORM_D);
            if ($decomposed !== false) {
                $email = $decomposed;
            }
        }

        $stripped = preg_replace(
            '/[\x{0300}-\x{036F}\x{0483}-\x{0489}\x{0591}-\x{05BD}\x{05BF}\x{05C1}-\x{05C2}\x{05C4}-\x{05C7}\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E4}\x{06E7}-\x{06E8}\x{06EA}-\x{06ED}\x{0711}\x{0730}-\x{074A}\x{07A6}-\x{07B0}\x{07EB}-\x{07F3}\x{0816}-\x{0828}\x{0859}-\x{085B}\x{0890}-\x{0891}\x{0898}-\x{089F}\x{08CA}-\x{0902}\x{093A}\x{093C}\x{0941}-\x{0948}\x{094D}\x{0951}-\x{0957}\x{0962}-\x{0963}\x{0981}\x{09BC}\x{09C1}-\x{09C4}\x{09CD}\x{09E2}-\x{09E3}\x{09FE}\x{0A01}-\x{0A02}\x{0A3C}\x{0A41}-\x{0A42}\x{0A47}-\x{0A48}\x{0A4B}-\x{0A4D}\x{0A51}\x{0A70}-\x{0A71}\x{0A75}\x{0A81}-\x{0A82}\x{0ABC}\x{0AC1}-\x{0AC5}\x{0AC7}-\x{0AC8}\x{0ACD}\x{0AE2}-\x{0AE3}\x{0B01}\x{0B3C}\x{0B3F}\x{0B41}-\x{0B44}\x{0B4D}\x{0B56}\x{0B62}-\x{0B63}\x{0B82}\x{0BC0}\x{0BCD}\x{0C3E}-\x{0C40}\x{0C46}-\x{0C48}\x{0C4A}-\x{0C4D}\x{0C55}-\x{0C56}\x{0C62}-\x{0C63}\x{0C81}\x{0CBC}\x{0CBF}\x{0CC6}\x{0CCC}-\x{0CCD}\x{0CE2}-\x{0CE3}\x{0D01}\x{0D41}-\x{0D44}\x{0D4D}\x{0D62}-\x{0D63}\x{0DCA}\x{0DD2}-\x{0DD4}\x{0DD6}\x{0E47}-\x{0E4B}\x{0E4E}\x{0EC8}-\x{0ECB}\x{0F18}-\x{0F19}\x{0F35}\x{0F37}\x{0F39}\x{0F71}-\x{0F7E}\x{0F80}-\x{0F84}\x{0F86}-\x{0F87}\x{0F8D}-\x{0F97}\x{0F99}-\x{0FBC}\x{0FC6}\x{102D}-\x{1030}\x{1032}-\x{1037}\x{1039}-\x{103A}\x{103D}-\x{103E}\x{1058}-\x{1059}\x{105E}-\x{1060}\x{1071}-\x{1074}\x{1082}\x{1085}-\x{1086}\x{108D}\x{109D}\x{135D}-\x{135F}\x{1712}-\x{1714}\x{1732}-\x{1734}\x{1752}-\x{1753}\x{1772}-\x{1773}\x{17B4}-\x{17B5}\x{17B7}-\x{17BD}\x{17C6}\x{17C9}-\x{17D3}\x{17DD}\x{180B}-\x{180E}\x{18A9}\x{1920}-\x{1922}\x{1927}-\x{1928}\x{1932}\x{1939}-\x{193B}\x{1A17}-\x{1A18}\x{1A1B}\x{1A56}\x{1A58}-\x{1A5E}\x{1A60}\x{1A62}\x{1A65}-\x{1A6C}\x{1A73}-\x{1A7C}\x{1A7F}\x{1AB0}-\x{1AFF}\x{1B00}-\x{1B03}\x{1B34}\x{1B36}-\x{1B3A}\x{1B3C}\x{1B42}\x{1B6B}-\x{1B73}\x{1B80}-\x{1B81}\x{1BA2}-\x{1BA5}\x{1BA8}-\x{1BA9}\x{1BAB}\x{1BE6}\x{1BE8}-\x{1BE9}\x{1BED}\x{1BEF}-\x{1BF1}\x{1C2C}-\x{1C33}\x{1C36}-\x{1C37}\x{1CED}\x{1CF4}\x{1CF8}-\x{1CF9}\x{1DC0}-\x{1DFF}\x{200C}-\x{200D}\x{20D0}-\x{20F0}\x{2CEF}-\x{2CF1}\x{2D7F}\x{2DE0}-\x{2DFF}\x{302A}-\x{302D}\x{3099}-\x{309A}\x{A66F}-\x{A672}\x{A674}-\x{A67D}\x{A69E}-\x{A69F}\x{A6F0}-\x{A6F1}\x{A802}\x{A806}\x{A80B}\x{A825}-\x{A826}\x{A8C4}\x{A8E0}-\x{A8F1}\x{A8FF}\x{A926}-\x{A92D}\x{A947}-\x{A951}\x{A980}-\x{A982}\x{A9B3}\x{A9B6}-\x{A9B9}\x{A9BC}\x{A9E5}\x{AA29}-\x{AA2E}\x{AA31}-\x{AA32}\x{AA35}-\x{AA36}\x{AA43}\x{AA4C}\x{AA7C}\x{AAB0}\x{AAB2}-\x{AAB4}\x{AAB7}-\x{AAB8}\x{AABE}-\x{AABF}\x{AAC1}\x{AAC4}-\x{AAC5}\x{AAC7}-\x{AAC9}\x{AAEC}-\x{AAED}\x{AAF6}\x{ABE5}\x{ABE8}\x{ABED}\x{FB1E}\x{FE00}-\x{FE0F}\x{FE20}-\x{FE2F}]/u',
            '',
            $email
        );
        if ($stripped !== null) {
            $email = $stripped;
        }

        $email = self::foldNonAsciiDigits($email);

        $email = strtr($email, [
            "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '',
            "\u{2060}" => '', "\u{FEFF}" => '', "\u{180E}" => '',
        ]);

        static $accentMap = null;
        if ($accentMap === null) {
            $accentMap = self::accentFoldMap();
        }
        $email = strtr($email, $accentMap);

        $email = strtr($email, ["\u{0130}" => 'i']);

        return mb_strtolower($email, 'UTF-8');
    }

    /**
     * Pemetaan khusus sebelum mb_strtolower agar sejajar pelipatan kolasi MariaDB.
     */
    private static function specialFoldMap(): array
    {
        return [
            "\u{00DF}" => 'ss',
            "\u{1E9E}" => 'ss',
            "\u{0153}" => 'oe', "\u{0152}" => 'OE',
            "\u{017F}" => 's',
            "\u{0133}" => 'ij', "\u{0132}" => 'IJ',
            "\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl',
            "\u{FB03}" => 'ffi', "\u{FB04}" => 'ffl',
            "\u{FB05}" => 'st', "\u{FB06}" => 'st',
            "\u{2776}" => '1', "\u{2777}" => '2', "\u{2778}" => '3', "\u{2779}" => '4',
            "\u{277A}" => '5', "\u{277B}" => '6', "\u{277C}" => '7', "\u{277D}" => '8',
            "\u{277E}" => '9', "\u{277F}" => '10',
            "\u{00AA}" => 'a', "\u{00BA}" => 'o',
        ];
    }

    private static function accentFoldMap(): array
    {
        return [
            "\u{00C0}" => 'A', "\u{00C1}" => 'A', "\u{00C2}" => 'A', "\u{00C3}" => 'A',
            "\u{00C4}" => 'A', "\u{00C5}" => 'A', "\u{00C7}" => 'C',
            "\u{00C8}" => 'E', "\u{00C9}" => 'E', "\u{00CA}" => 'E', "\u{00CB}" => 'E',
            "\u{00CC}" => 'I', "\u{00CD}" => 'I', "\u{00CE}" => 'I', "\u{00CF}" => 'I',
            "\u{00D1}" => 'N',
            "\u{00D2}" => 'O', "\u{00D3}" => 'O', "\u{00D4}" => 'O', "\u{00D5}" => 'O',
            "\u{00D6}" => 'O', "\u{00D8}" => "\u{00D8}",
            "\u{00D9}" => 'U', "\u{00DA}" => 'U', "\u{00DB}" => 'U', "\u{00DC}" => 'U',
            "\u{00DD}" => 'Y',
            "\u{00E0}" => 'a', "\u{00E1}" => 'a', "\u{00E2}" => 'a', "\u{00E3}" => 'a',
            "\u{00E4}" => 'a', "\u{00E5}" => 'a', "\u{00E7}" => 'c',
            "\u{00E8}" => 'e', "\u{00E9}" => 'e', "\u{00EA}" => 'e', "\u{00EB}" => 'e',
            "\u{00EC}" => 'i', "\u{00ED}" => 'i', "\u{00EE}" => 'i', "\u{00EF}" => 'i',
            "\u{00F1}" => 'n',
            "\u{00F2}" => 'o', "\u{00F3}" => 'o', "\u{00F4}" => 'o', "\u{00F5}" => 'o',
            "\u{00F6}" => 'o',
            "\u{00F9}" => 'u', "\u{00FA}" => 'u', "\u{00FB}" => 'u', "\u{00FC}" => 'u',
            "\u{00FD}" => 'y', "\u{00FF}" => 'y',
            "\u{0100}" => 'A', "\u{0101}" => 'a', "\u{0102}" => 'A', "\u{0103}" => 'a',
            "\u{0104}" => 'A', "\u{0105}" => 'a', "\u{0106}" => 'C', "\u{0107}" => 'c',
            "\u{0108}" => 'C', "\u{0109}" => 'c', "\u{010A}" => 'C', "\u{010B}" => 'c',
            "\u{010C}" => 'C', "\u{010D}" => 'C', "\u{010E}" => 'D', "\u{010F}" => 'd',
            "\u{0114}" => 'E', "\u{0115}" => 'e', "\u{0116}" => 'E', "\u{0117}" => 'e',
            "\u{0118}" => 'E', "\u{0119}" => 'e', "\u{011A}" => 'E', "\u{011B}" => 'e',
            "\u{011C}" => 'G', "\u{011D}" => 'g', "\u{011E}" => 'G', "\u{011F}" => 'g',
            "\u{0120}" => 'G', "\u{0121}" => 'g', "\u{0128}" => 'I', "\u{0129}" => 'i',
            "\u{012A}" => 'I', "\u{012B}" => 'i',
            "\u{0130}" => 'I', "\u{0134}" => 'J', "\u{0135}" => 'j',
            "\u{0136}" => 'K', "\u{0137}" => 'k',
            "\u{0139}" => 'L', "\u{013A}" => 'l', "\u{013B}" => 'L', "\u{013C}" => 'l',
            "\u{013D}" => 'L', "\u{013E}" => 'l', "\u{013F}" => 'L', "\u{0140}" => 'l',
            "\u{0143}" => 'N', "\u{0144}" => 'n', "\u{0145}" => 'N', "\u{0146}" => 'n',
            "\u{0147}" => 'N', "\u{0148}" => 'n',
            "\u{014C}" => 'O', "\u{014D}" => 'o', "\u{014E}" => 'O', "\u{014F}" => 'o',
            "\u{0150}" => 'O', "\u{0151}" => 'o',
            "\u{0154}" => 'R', "\u{0155}" => 'r', "\u{0156}" => 'R', "\u{0157}" => 'r',
            "\u{0158}" => 'R', "\u{0159}" => 'r', "\u{015A}" => 'S', "\u{015B}" => 's',
            "\u{015C}" => 'S', "\u{015D}" => 's', "\u{015E}" => 'S', "\u{015F}" => 's',
            "\u{0160}" => 'S', "\u{0161}" => 's', "\u{0162}" => 'T', "\u{0163}" => 't',
            "\u{0164}" => 'T', "\u{0165}" => 't', "\u{0168}" => 'U', "\u{0169}" => 'u',
            "\u{016A}" => 'U', "\u{016B}" => 'u', "\u{016C}" => 'U', "\u{016D}" => 'u',
            "\u{016E}" => 'U', "\u{016F}" => 'u', "\u{0170}" => 'U', "\u{0171}" => 'u',
            "\u{0172}" => 'U', "\u{0173}" => 'u', "\u{0176}" => 'Y', "\u{0177}" => 'y',
            "\u{0178}" => 'Y', "\u{0179}" => 'Z', "\u{017A}" => 'z',
            "\u{017B}" => 'Z', "\u{017C}" => 'z', "\u{017E}" => 'z',
        ];
    }

    private static function foldNonAsciiDigits(string $value): string
    {
        static $starts = [
            0x0660, 0x06F0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66,
            0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0E50, 0x0ED0, 0x0F20,
            0x1040, 0x17E0, 0x1810, 0x1946, 0xFF10,
        ];

        return preg_replace_callback(
            '/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}\x{0966}-\x{096F}\x{09E6}-\x{09EF}\x{0A66}-\x{0A6F}\x{0AE6}-\x{0AEF}\x{0B66}-\x{0B6F}\x{0BE7}-\x{0BEF}\x{0C66}-\x{0C6F}\x{0CE6}-\x{0CEF}\x{0D66}-\x{0D6F}\x{0E50}-\x{0E59}\x{0ED0}-\x{0ED9}\x{0F20}-\x{0F29}\x{1040}-\x{1049}\x{17E0}-\x{17E9}\x{1810}-\x{1819}\x{1946}-\x{194F}\x{FF10}-\x{FF19}]/u',
            static function (array $m) use ($starts): string {
                $cp = mb_ord($m[0], 'UTF-8');

                foreach ($starts as $start) {
                    if ($cp >= $start && $cp < $start + 10) {
                        return (string) ($cp - $start);
                    }
                }

                return $m[0];
            },
            $value
        ) ?? $value;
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
