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
     * 1200 ms lama menanggung delay SMTP terukur 600 ms (probe OPFOR80-05)
     * ditambah margin hash+broker, tetapi pengukuran HTTP interleaved
     * OPFOR100-04 (SMTP sink delay 600) membuktikan known tetap ~+713-884 ms
     * di atas unknown: biaya settle SMTP sink di harness itu ~2300-2500 ms
     * total, melebihi lantai+1200=1600 ms. Anggaran dinaikkan ke 2300 ms
     * (target total 2700 ms) agar known terburuk terukur masih tertutup
     * pad kedua cabang; unknown tetap berhenti tepat di target. Bukan
     * pengganti queue worker untuk SMTP yang jauh lebih lambat — di FPM
     * kerja terminate tidak terlihat klien sama sekali.
     *
     * LANE AUTH 100-item (#1/#2/#3): broker forgot kini job antrean
     * `database` (token + SMTP di worker, bukan terminate), jadi anggaran
     * SMTP-visible di terminate = 0 untuk jalur forgot/register. Pad
     * terminate dipersempit ke 200 ms jaring pengaman saja: kedua cabang
     * tetap membayar total identik (floor + pad).
     */
    public const TERMINATE_PAD_BUDGET_MS = 200;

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
