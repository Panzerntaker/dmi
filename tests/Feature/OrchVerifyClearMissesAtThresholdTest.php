<?php

namespace Tests\Feature;

use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * REGRESI 102-03 — cabang `<= threshold` pada clearMisses() adalah forget penuh.
 *
 * Di HEAD 647b056, clearMisses() (VerificationSecurityService:327-339):
 *   current <= threshold  -> Cache::forget  (miss = 0, gerbang turun total)
 *   current >  threshold  -> put(current - threshold)
 * Jalur HTTP sekuensial normal berhenti tepat di miss = threshold (request
 * berikutnya sudah 429), jadi cabang decrement praktis tak pernah hidup dan
 * cabang forget-lah yang dominan: 1 solve + burst = 10/10 lookup gratis
 * (OPFOR102-03, p2.log B1: [200x10], miss=0 req=false).
 *
 * Invarian pasca-fix yang dikunci di sini (longgar terhadap varian fix):
 * sesudah arm tepat di threshold lalu clearMisses (= 1 solve), gerbang
 * TIDAK boleh turun penuh — miss tersisa >= threshold-1 (decrement
 * sebesar threshold dari tepat-threshold memberi 0... karena itu fix yang
 * benar untuk kasus ini adalah "set ke threshold-1" / "solve membeli
 * tepat 1 lookup, gerbang langsung naik lagi"), dan SATU miss baru
 * setelah solve langsung me-re-arm gerbang. Yang dilarang hanya kembalinya
 * fan-out lama: solve membuka gerbang untuk lookup berikutnya tanpa token.
 * Pasca-fix yang disarankan laporan 102: miss = threshold-1 sesudah solve
 * (atau decrement atomik min. 1 dengan lantai threshold-1 bila miss>=threshold).
 *
 * File lama OrchVerifyClearMissesRearmTest menguji cabang > threshold
 * (sudah decrement di HEAD); file ini khusus cabang == threshold yang lolos.
 *
 * Ekspektasi: FAIL di HEAD 647b056, PASS pasca-fix 102-03.
 */
class OrchVerifyClearMissesAtThresholdTest extends TestCase
{
    use RefreshDatabase;

    private VerificationSecurityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->service = app(VerificationSecurityService::class);
    }

    private function armExactlyAtThreshold(string $ip): int
    {
        $threshold = $this->service->missThreshold();
        for ($i = 0; $i < $threshold; $i++) {
            $this->service->recordLookup($ip);
        }

        return $threshold;
    }

    public function test_clear_misses_at_exact_threshold_does_not_open_gate_fully(): void
    {
        $ip = '203.0.113.21';
        $threshold = $this->armExactlyAtThreshold($ip);
        $this->assertSame($threshold, $this->service->missCount($ip));
        $this->assertTrue($this->service->requiresChallenge($ip));

        $this->service->clearMisses($ip);

        $this->assertGreaterThanOrEqual(
            $threshold - 1,
            $this->service->missCount($ip),
            'clearMisses pada miss == threshold tidak boleh mengosongkan counter (102-03): 1 solve membeli tepat 1 lookup berikutnya.'
        );
    }

    public function test_one_miss_after_solve_at_threshold_rearms_gate(): void
    {
        $ip = '203.0.113.22';
        $this->armExactlyAtThreshold($ip);

        $this->service->clearMisses($ip);
        $this->service->recordLookup($ip);

        $this->assertTrue(
            $this->service->requiresChallenge($ip),
            'Satu miss setelah solve pada miss == threshold harus langsung me-re-arm gerbang (102-03).'
        );
    }

    /**
     * Guard: solve pada counter di bawah threshold tetap boleh meloloskan
     * pemakai sah — invariant hanya melarang reset-penuh dari keadaan
     * ter-arm. (missCount sesudah clear boleh 0..threshold-1 di sini.)
     */
    public function test_clear_misses_below_threshold_still_clears(): void
    {
        $ip = '203.0.113.23';
        $this->service->recordLookup($ip);

        $this->service->clearMisses($ip);

        $this->assertSame(0, $this->service->missCount($ip));
        $this->assertFalse($this->service->requiresChallenge($ip));
    }
}
