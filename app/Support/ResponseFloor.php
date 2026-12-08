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
