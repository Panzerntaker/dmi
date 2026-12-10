<?php

namespace Tests\Feature;

use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * SECURITY-3 / OPFOR83-02 — `clearMisses()` tidak boleh mengosongkan counter
 * miss per-IP secara penuh.
 *
 * Di HEAD 6f98281 clearMisses = Cache::forget(missKey) total
 * (VerificationSecurityService:312-315). Satu solve PoW yang berhasil lalu
 * MEMBUKA gerbang per-IP sepenuhnya: sibling konkuren yang mencapai cek
 * gerbang sesudah pemenang lolos tanpa token sama sekali (fan-out 83-02).
 *
 * Semantik pasca-fix yang dikunci di sini sengaja longgar terhadap varian
 * fix yang masuk akal (decrement sebesar threshold, set threshold-1, atau
 * decrement-1): yang dilarang hanya reset-ke-nol-penuh. Invarian bersama:
 * sesudah clearMisses pada counter yang jauh di atas threshold, counter
 * masih >= threshold-1, dan SATU miss tambahan langsung me-re-arm gerbang.
 *
 * Ekspektasi: dua test pertama FAIL di HEAD (counter 0), PASS pasca-fix.
 * Test global = guard (memang sudah tidak di-reset di HEAD).
 */
class OrchVerifyClearMissesRearmTest extends TestCase
{
    use RefreshDatabase;

    private VerificationSecurityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->service = app(VerificationSecurityService::class);
    }

    private function armBeyondThreshold(string $ip, int $extra = 5): int
    {
        $threshold = $this->service->missThreshold();
        for ($i = 0; $i < $threshold + $extra; $i++) {
            $this->service->recordLookup($ip);
        }

        return $threshold;
    }

    public function test_clear_misses_does_not_zero_the_per_ip_counter(): void
    {
        $ip = '203.0.113.10';
        $threshold = $this->armBeyondThreshold($ip);
        $this->assertGreaterThanOrEqual($threshold, $this->service->missCount($ip));

        $this->service->clearMisses($ip);

        $this->assertGreaterThanOrEqual(
            $threshold - 1,
            $this->service->missCount($ip),
            'clearMisses mengosongkan counter per-IP penuh; 1 solve harus membeli maks 1 lookup lolos (83-02).'
        );
    }

    public function test_one_miss_after_clear_misses_rearms_the_gate(): void
    {
        $ip = '203.0.113.11';
        $this->armBeyondThreshold($ip);

        $this->service->clearMisses($ip);
        $this->service->recordLookup($ip);

        $this->assertTrue(
            $this->service->requiresChallenge($ip),
            'Satu miss setelah clearMisses harus langsung me-re-arm gerbang PoW (83-02).'
        );
    }

    public function test_clear_misses_preserves_the_global_counter(): void
    {
        $ip = '203.0.113.12';
        $this->armBeyondThreshold($ip, 2);
        $globalBefore = $this->service->globalMissCount();
        $this->assertGreaterThan(0, $globalBefore);

        $this->service->clearMisses($ip);

        $this->assertSame($globalBefore, $this->service->globalMissCount());
    }
}
