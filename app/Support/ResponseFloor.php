<?php

namespace App\Support;

/**
 * Penyeimbang waktu respons untuk endpoint yang bisa dijadikan oracle.
 *
 * Pesan dan status sudah seragam, tetapi biaya kerja di dalam request berbeda
 * antar cabang (duplikat vs baru, terdaftar vs asing). Selisih beberapa puluh
 * milidetik masih terukur lewat sampling. Fungsi ini menahan respons sampai
 * ambang waktu yang sama untuk kedua cabang, sehingga variasi yang tersisa
 * berasal dari jaringan, bukan dari keadaan akun.
 */
final class ResponseFloor
{
    /** Ambang default: di atas p95 kedua cabang pada pengukuran live. */
    public const DEFAULT_FLOOR_MS = 400;

    /**
     * Anggaran tambahan untuk fase terminate (setelah respons "terkirim").
     *
     * Riwayat: pad terminate dulu menanggung SMTP deferred (1200 ms ->
     * 2300 ms, OPFOR80-05/100-04) sebelum broker forgot pindah ke job
     * antrean database.
     *
     * LANE AUTH 100-item (#1/#2/#3): broker forgot kini job antrean
     * `database` (token + SMTP di worker, bukan terminate), jadi anggaran
     * SMTP-visible di terminate = 0 untuk jalur forgot/register. Pad
     * terminate dipersempit ke 200 ms jaring pengaman saja: kedua cabang
     * tetap membayar total identik (floor + pad).
     */
    public const TERMINATE_PAD_BUDGET_MS = 200;

    /** Pad kedua di fase terminate: capai lantai + jaring pengaman 200 ms. */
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
