<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Anggaran email keluar harian.
 *
 * Plan Resend yang dipakai: 3.000/bulan dengan batas KERAS 100/hari. Batas itu
 * mudah habis tanpa disadari karena tiga jalur berbagi kuota yang sama:
 * lupa sandi, kirim ulang verifikasi, dan verifikasi saat mendaftar.
 *
 * Angka throttle yang ada TIDAK cukup menahan ini sendiri:
 *   - `throttle:auth` = 10/menit per IP + 5/menit per email;
 *   - broker reset punya throttle 60 detik per akun (`auth.throttle`).
 * Artinya SATU akun yang sudah terdaftar tetap bisa memicu ~1 email/menit
 * (`Password::sendResetLink` mengembalikan RESET_THROTTLED di antaranya, tetapi
 * setiap 60 detik email baru benar-benar dikirim) — 100 email habis dalam
 * kurang dari dua jam, dari satu alamat IP, tanpa perlu banyak akun.
 *
 * Karena itu ditambahkan penghitung global per hari. Bila anggaran habis,
 * pengiriman DILEWATI (bukan diulang, bukan failover ke log) dan pemanggil
 * menyatakan terus terang bahwa pengiriman sedang tidak tersedia.
 *
 * Penghitung disimpan di cache dengan kunci harian dan TTL 1 hari, memakai
 * `RateLimiter` (bukan cache mentah) supaya hitungannya tidak hilang saat
 * `cache:clear` berbeda perilaku antar driver.
 */
final class MailBudget
{
    /** Kunci RateLimiter untuk hari ini. */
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
        $value = RateLimiter::attempts($this->key());

        return (int) $value;
    }

    public function remaining(): int
    {
        return max(0, $this->limit() - $this->used());
    }

    /**
     * Masih ada jatah hari ini? Diperiksa SEBELUM mengirim supaya email tidak
     * terlanjur keluar saat anggaran sudah habis. Tidak memakan jatah —
     * pemakaian dicatat oleh consume() setelah pengiriman benar-benar terjadi.
     */
    public function hasCapacity(): bool
    {
        return $this->remaining() > 0;
    }

    /**
     * Pesan satu jatah. True bila email boleh dikirim.
     */
    public function consume(): bool
    {
        $key = $this->key();

        // Sisa kuota hari ini kurang dari anggaran -> tolak tanpa menambah hit.
        if (RateLimiter::tooManyAttempts($key, $this->limit())) {
            return false;
        }

        // decay 24 jam: penghitung mati sendiri walau kunci harian berubah.
        RateLimiter::hit($key, 86400);

        return true;
    }
}
