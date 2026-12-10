<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use App\Services\BatchScheduleService;
use Tests\TestCase;

/**
 * TODO100 #65/#70 — pengaman semantik BatchScheduleService sebelum memoisasi.
 *
 * `isFinished()` per batch (blade katalog + payload modal) dan klasifikasi
 * fase memanggil resolve/parse berulang; parse label adalah regex murni atas
 * string yang sama. Memoisasi di `parseBatchLabelDates` tidak boleh mengubah
 * hasil satu pun: kolom ISO menang atas label, label tanpa tanggal = null,
 * rentang lintas bulan memakai tahun awal = tahun akhir - 1 bila startMonth
 * > endMonth.
 */
class OrchBatchScheduleMemoTest extends TestCase
{
    public function test_iso_columns_win_over_label(): void
    {
        $batch = new ProgramBatch([
            'label' => '14-15 Nov 2026',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-03',
        ]);

        $this->assertSame(
            ['startDate' => '2026-11-01', 'endDate' => '2026-11-03'],
            app(BatchScheduleService::class)->resolveBatchDates($batch)
        );
    }

    public function test_label_range_parses(): void
    {
        $svc = app(BatchScheduleService::class);

        $this->assertSame(
            ['startDate' => '2026-11-14', 'endDate' => '2026-11-15'],
            $svc->parseBatchLabelDates('14-15 Nov 2026')
        );
        $this->assertSame(
            ['startDate' => '2026-11-14', 'endDate' => '2026-11-15'],
            $svc->parseBatchLabelDates('Batch 3 · 14-15 Nov 2026')
        );
    }

    public function test_cross_month_range_uses_previous_year_for_start(): void
    {
        $svc = app(BatchScheduleService::class);

        $this->assertSame(
            ['startDate' => '2025-12-29', 'endDate' => '2026-01-02'],
            $svc->parseBatchLabelDates('29 Desember - 2 Januari 2026')
        );
    }

    public function test_unparseable_label_is_null(): void
    {
        $svc = app(BatchScheduleService::class);

        $this->assertNull($svc->parseBatchLabelDates('Jadwal Menyusul'));
        $this->assertNull($svc->parseBatchLabelDates(''));
    }

    public function test_memoized_result_is_stable_across_calls_and_instances(): void
    {
        $a = app(BatchScheduleService::class)->parseBatchLabelDates('1-2 Maret 2026');
        $b = app(BatchScheduleService::class)->parseBatchLabelDates('1-2 Maret 2026');

        $this->assertSame(['startDate' => '2026-03-01', 'endDate' => '2026-03-02'], $a);
        $this->assertSame($a, $b);
    }

    public function test_is_finished_follows_resolved_end_date(): void
    {
        $past = new ProgramBatch(['label' => '1-2 Jan 2020']);
        $future = new ProgramBatch(['label' => '1-2 Jan 2099']);
        $unknown = new ProgramBatch(['label' => 'Jadwal Menyusul']);

        $this->assertTrue($past->isFinished());
        $this->assertFalse($future->isFinished());
        $this->assertFalse($unknown->isFinished());
    }
}
