<?php

namespace App\Support;

/**
 * Apakah tautan reset kata sandi benar-benar bisa dipakai pengguna.
 *
 * Dua syarat, keduanya harus benar:
 *
 *   1. `mail.delivery_configured` — mailer bukan `log`/`array`. Bila hanya
 *      `log`, email tidak pernah berangkat, dan karena `LOG_LEVEL=warning`
 *      sementara `LogTransport` menulis di level `debug`, isinya pun tidak
 *      tercatat. Token yang dibuat hanya menjadi baris mati di
 *      `password_reset_tokens`.
 *
 *   2. Host tautan reset dapat dijangkau publik. `auth.resets.url` dibangun
 *      dari `APP_URL`; bila isinya IP internal (`http://100.79.26.53`) tautan
 *      hanya terbuka di jaringan yang sama. Host TIDAK PERNAH diambil dari
 *      header `Host` permintaan — header itu dikendalikan klien, sehingga
 *      penyerang bisa membuat tautan reset menunjuk domainnya sendiri.
 *
 * Nilainya konstan per instalasi, bukan per alamat email. Itu penting: kalau
 * flag ini berbeda untuk email terdaftar dan email asing, ia berubah menjadi
 * oracle keberadaan akun — persis yang ditutup oleh TIMING-ENUM-FORGOT.
 */
final class PasswordResetAvailability
{
    public function isAvailable(): bool
    {
        return $this->mailCanDeliver() && $this->resetUrlIsPublic();
    }

    public function mailCanDeliver(): bool
    {
        return (bool) config('mail.delivery_configured', false);
    }

    /**
     * Host pada `auth.resets.url` harus nama domain, bukan alamat IP privat,
     * loopback, atau `localhost`.
     */
    public function resetUrlIsPublic(): bool
    {
        $url = (string) config('auth.resets.url', '');
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return false;
        }

        $host = strtolower(trim($host));

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // Semua IP ditolak: IP publik pun tidak stabil sebagai identitas
            // layanan, dan yang kita hadapi sekarang memang IP privat.
            return false;
        }

        return true;
    }

    /**
     * Alasan dalam satu kalimat untuk ditampilkan di UI admin/pengguna.
     */
    public function reason(): string
    {
        if (! $this->mailCanDeliver()) {
            return 'Pengiriman email belum diaktifkan pada server ini.';
        }

        if (! $this->resetUrlIsPublic()) {
            return 'Alamat situs (APP_URL) belum memakai domain publik, jadi tautan reset tidak dapat dibuka pengguna.';
        }

        return '';
    }
}
