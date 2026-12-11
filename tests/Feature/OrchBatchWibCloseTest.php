<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * TODO100 #36/#63 (wave-11): batch berakhir harus ditutup pada akhir hari
 * WIB, bukan UTC. Jendela bug: 00:00–06:59 WIB sehari setelah endDate —
 * classifyBatchPhase (WIB) sudah 'past' tetapi isFinished() (UTC) masih
 * false, sehingga batch telat tutup 7 jam dan masih bisa didaftari.
 */
class OrchBatchWibCloseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_batch_is_finished_after_wib_end_of_day_before_utc_end_of_day(): void
    {
        // Batch berakhir 2026-11-15 (kolom ISO).
        $batch = ProgramBatch::query()->create([
            'program_id' => 'bi-analyst',
            'label' => '14-15 Nov 2026 - Uji WIB A',
            'place' => 'Bekasi',
            'mode' => 'offline',
            'start_date' => '2026-11-14',
            'end_date' => '2026-11-15',
            'seats' => 5,
            'capacity' => 5,
            'sort_order' => 99,
        ]);

        // 2026-11-15 19:00 UTC == 2026-11-16 02:00 WIB: hari WIB sudah lewat,
        // hari UTC belum. Batch HARUS dinyatakan selesai.
        Carbon::setTestNow(Carbon::parse('2026-11-15 19:00:00', 'UTC'));
        try {
            $this->assertTrue(
                $batch->isFinished(),
                'Batch berakhir 15 Nov harus selesai pada 16 Nov 02:00 WIB (akhir hari WIB), bukan menunggu akhir hari UTC.'
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_batch_not_finished_during_its_last_wib_day(): void
    {
        $batch = ProgramBatch::query()->create([
            'program_id' => 'bi-analyst',
            'label' => '14-15 Nov 2026 - Uji WIB B',
            'place' => 'Bekasi',
            'mode' => 'offline',
            'start_date' => '2026-11-14',
            'end_date' => '2026-11-15',
            'seats' => 5,
            'capacity' => 5,
            'sort_order' => 98,
        ]);

        // 2026-11-15 10:00 WIB == 03:00 UTC: masih hari terakhir batch.
        Carbon::setTestNow(Carbon::parse('2026-11-15 03:00:00', 'UTC'));
        try {
            $this->assertFalse($batch->isFinished());
        } finally {
            Carbon::setTestNow();
        }
    }
}
