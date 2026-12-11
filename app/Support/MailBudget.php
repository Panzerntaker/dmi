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
        return 'mail-budget:'.now()->format('Y-m-d');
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
     * Bila pengiriman kemudian gagal, panggil refund().
     */
    public function reserve(): bool
    {
        $reservedKey = $this->key();

        return $this->withLock(function () use ($reservedKey): bool {
            $used = (int) Cache::get($reservedKey, 0);

            if ($used >= $this->limit()) {
                return false;
            }

            Cache::put($reservedKey, $used + 1, now()->addDay());
            // Simpan hari reservasi untuk refund yang menyeberang tengah malam.
            $this->_lastReserveKey = $reservedKey;

            return true;
        });
    }

    private ?string $_lastReserveKey = null;

    /**
     * Kembalikan satu jatah yang sudah direservasi tetapi emailnya gagal
     * terkirim (mis. broker melempar exception).
     */
    public function refund(): void
    {
        // wave-13: refund menyasar kunci hari RESERVASI, bukan hari refund —
        // reserve 23:59 + refund 00:01 tidak boleh mengurangi jatah hari baru.
        $key = $this->_lastReserveKey ?? $this->key();
        $this->_lastReserveKey = null;

        $this->withLock(function () use ($key): bool {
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
