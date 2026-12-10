<?php

namespace App\Support;

/**
 * Penyeimbang waktu respons untuk endpoint yang bisa dijadikan oracle.
 *
 * Pesan dan status sudah seragam, tetapi biaya kerja di dalam request berbeda:
 * "email terdaftar" membuat token (bcrypt + tulis DB) sebelum notifikasi
 * ditunda. Selisih beberapa puluh milidetik masih terukur lewat sampling.
 * Fungsi ini menahan respons sampai ambang waktu yang sama untuk kedua cabang,
 * sehingga variasi yang tersisa berasal dari jaringan, bukan dari keadaan akun.
 */
final class ResponseFloor
{
    /** Ambang default: di atas p95 kedua cabang pada pengukuran live. */
    public const DEFAULT_FLOOR_MS = 400;

    /**
     * Anggaran tambahan untuk fase terminate (setelah respons "terkirim").
     *
     * Di FPM, `send()` memanggil `fastcgi_finish_request()` sehingga kerja
     * terminate (mis. SMTP deferred) tidak terlihat klien. Di SAPI lain
     * (php -S / artisan serve) tidak ada finish-request: terminate masih di
     * dalam waktu yang dilihat klien, sehingga SMTP lambat menembus floor
     * in-controller (OPFOR80-05). Pad terminate ditambahkan SETELAH deferred
     * callbacks jalan, dengan target = lantai + anggaran SMTP terlihat,
     * agar klien di SAPI mana pun melihat total yang sama untuk kedua cabang.
     *
     * 1200 ms di atas lantai menanggung delay SMTP terukur 600 ms (probe
     * OPFOR80-05) ditambah margin hash+broker; bukan pengganti queue worker
     * untuk SMTP yang jauh lebih lambat.
     */
    public const TERMINATE_PAD_BUDGET_MS = 1200;

    /** Pad kedua di fase terminate: capai lantai + anggaran SMTP terlihat. */
    public static function padTerminate(float $startedAt, int $floorMs = self::DEFAULT_FLOOR_MS): void
    {
        self::pad($startedAt, $floorMs + self::TERMINATE_PAD_BUDGET_MS);
    }

    public static function pad(float $startedAt, int $floorMs = self::DEFAULT_FLOOR_MS): void
    {
        if ($floorMs <= 0) {
            return;
        }

        $remaining = ($floorMs / 1000) - (microtime(true) - $startedAt);

        if ($remaining > 0) {
            usleep((int) round($remaining * 1_000_000));
        }
    }
}
