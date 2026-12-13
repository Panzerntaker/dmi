<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Anggaran email keluar harian.
 *
 * Plan provider (Brevo 300/hari, Resend 100/hari) adalah batas KERAS yang
 * dipakai bersama tiga jalur: lupa sandi, kirim-ulang verifikasi, dan
 * verifikasi saat mendaftar.
 *
 * Pola pemakaian yang benar:
 *
 *     if ($budget->reserve()) {          // atomik: cek + pesan satu jatah
 *         try { kirim(); }               // sukses
 *         catch { $budget->refund(); }   // gagal -> jatah dikembalikan
 *     }
 *
 * JANGAN kembali ke pola lama `consume()` sebelum broker: jatahnya terbakar
 * untuk email yang tidak pernah terkirim (alamat asing pun), sehingga penyerang
 * anonim bisa menghabiskan kuota harian dan pengguna sah kehilangan reset.
 *
 * RESERVASI ATOMIK (W3A9-MAILBUDGET-HASCAPACITY-RACE): pola
 * `hasCapacity() -> kirim -> consume()` tidak atomik. Terukur dengan cache file
 * dan limit 2, enam worker paralel: ENAM email terkirim sementara `used` hanya
 * 3 — batas harian provider bisa ditembus beberapa kali lipat. Karena itu
 * cek-dan-pesan dilakukan di dalam `Cache::lock`.
 */
final class MailBudget
{
    /** Nama kunci lock untuk serialisasi cek-dan-pesan. */
    private const LOCK_KEY = 'mail-budget-reserve';

    /** Batas tunggu lock, detik. Cukup untuk antrean normal; bukan untuk menahan request lama. */
    private const LOCK_WAIT_SECONDS = 3;

    public function key(): string
    {
        // Hari anggaran mengikuti WIB: jendela provider dan operasional
        // admisi lokal reset tengah malam, bukan 07:00 WIB ala UTC.
        return 'mail-budget:'.now('Asia/Jakarta')->format('Y-m-d');
    }

    /**
     * Buat token reservasi sekali pakai untuk kunci hari yang diberikan.
     * Token TIDAK di-cache global — hanya hidup di instance/proses yang
     * me-reserve, atau diserahkan eksplisit ke job worker dua jalur
     * (register/reset). refund() tanpa token = no-op (wave-19 F4).
     */
    public static function makeToken(string $dayKey): string
    {
        return $dayKey.'|'.bin2hex(random_bytes(16));
    }

    /** Kunci hari dari token, atau null bila bentuknya tak sah. */
    public static function tokenKey(?string $token): ?string
    {
        if ($token === null || $token === '') {
            return null;
        }
        $parts = explode('|', $token, 2);
        // W29-BE-06: bagian acak wajib 32-hex (bin2hex(random_bytes(16))).
        if (count($parts) !== 2
            || ! preg_match('/^mail-budget:\d{4}-\d{2}-\d{2}$/', $parts[0])
            || ! preg_match('/^[0-9a-f]{32}$/', $parts[1])) {
            return null;
        }

        return $parts[0];
    }

    public function limit(): int
    {
        return max(1, (int) config('dmi.mail_daily_budget', 90));
    }

    public function used(): int
    {
        return (int) Cache::get($this->key(), 0);
    }

    public function remaining(): int
    {
        return max(0, $this->limit() - $this->used());
    }

    /**
     * Pesan satu jatah secara ATOMIK. True bila email boleh dikirim.
     *
     * Bila pengiriman kemudian gagal, panggil refund(). Mengembalikan
     * token reservasi (juga tersimpan di instance untuk pemakaian
     * se-proses sinkron); token WAJIB diserahkan ke refund() di
     * proses lain (job worker). wave-19 F4: tanpa token tidak ada refund.
     *
     * @return string|null token reservasi, null saat kuota habis/lock timeout
     */
    public function reserve(): ?string
    {
        $reservedKey = $this->key();
        $token = null;

        $ok = $this->withLock(function () use ($reservedKey, &$token): bool {
            $used = (int) Cache::get($reservedKey, 0);

            if ($used >= $this->limit()) {
                return false;
            }

            Cache::put($reservedKey, $used + 1, now()->addDay());
            // Simpan hari reservasi untuk refund yang menyeberang tengah malam.
            $this->_lastReserveKey = $reservedKey;
            $token = self::makeToken($reservedKey);
            $this->_lastToken = $token;

            return true;
        });

        return $ok ? $token : null;
    }

    private ?string $_lastReserveKey = null;

    private ?string $_lastToken = null;

    /**
     * Kembalikan jatah dari reservasi yang BELUM dikembalikan.
     *
     * wave-19 F4: token adalah bukti reservasi. Mengambil token dari
     * argumen bila diberikan, selain itu token terakhir instance ini.
     * Tanpa token sah (atau token yang sudah dipakai) = no-op: refund
     * tidak pernah boleh menggerus jatah yang direservasi jalur lain,
     * lintas instance, atau dua kali untuk reservasi yang sama.
     * Kunci sasaran = hari pada token (bukan hari refund).
     *
     * @param  string|null  $token  token dari reserve() proses asal
     */
    public function refund(?string $token = null): void
    {
        $token ??= $this->_lastToken;
        $this->_lastToken = null;
        $key = self::tokenKey($token);
        if ($key === null) {
            return;
        }
        $this->_lastReserveKey = null;

        // W29-BE-06: token sekali pakai lintas proses — refund kedua no-op.
        $redeemedKey = 'mail-budget:redeemed:'.hash('sha256', (string) $token);
        $this->withLock(function () use ($key, $redeemedKey): bool {
            if (! Cache::add($redeemedKey, 1, now()->addDay())) {
                return true;
            }
            $used = (int) Cache::get($key, 0);

            if ($used > 0) {
                Cache::put($key, $used - 1, now()->addDay());
            }

            return true;
        });
    }

    /**
     * Jalankan operasi di bawah lock. Store tanpa dukungan lock (mis. null)
     * tetap jalan tanpa serialisasi — lebih baik daripada menolak semua email.
     *
     * @param  callable(): bool  $operation
     */
    private function withLock(callable $operation): bool
    {
        $store = Cache::getStore();

        if (! $store instanceof \Illuminate\Contracts\Cache\LockProvider) {
            return $operation();
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_WAIT_SECONDS + 2);

        try {
            return $lock->block(self::LOCK_WAIT_SECONDS, $operation) ?? false;
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            // Tidak bisa mengunci: perlakukan sebagai "jatah tidak tersedia".
            // Fail-closed, karena overshoot kuota provider lebih merugikan.
            return false;
        }
    }
}
