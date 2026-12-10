<?php

namespace Tests\Feature;

use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** TODO100 #43/#44 + OPFOR123 — PoW terikat certId; clearMisses tidak disarm di bawah ambang ter-arm. */
class OrchPowCertBindingTest extends TestCase
{
    use RefreshDatabase;

    private VerificationSecurityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.turnstile.secret_key' => '',
            'services.turnstile.site_key' => '',
            'services.turnstile.pow_bits' => 8,
        ]);
        $this->service = app(VerificationSecurityService::class);
    }

    private function solve(array $challenge): string
    {
        $bits = (int) $challenge['difficulty'];
        for ($nonce = 0; $nonce < 50_000_000; $nonce++) {
            $hex = dechex($nonce);
            $hash = hash('sha256', $challenge['challenge'].$hex);
            $bin = hex2bin($hash);
            $ok = true;
            $full = intdiv($bits, 8);
            for ($i = 0; $i < $full; $i++) {
                if (ord($bin[$i]) !== 0) { $ok = false; break; }
            }
            if ($ok && $bits % 8 > 0) {
                $mask = 0xFF << (8 - ($bits % 8)) & 0xFF;
                if ((ord($bin[$full]) & $mask) !== 0) { $ok = false; }
            }
            if ($ok) return $hex;
        }
        $this->fail('nonce not found');
    }

    private function request(array $input, string $ip = '203.0.113.77'): Request
    {
        $r = Request::create('GET', '/api/certificates/DMI-BNSP-2026-BI-0043-8QX9K2MA', $input);
        $r->server->set('REMOTE_ADDR', $ip);
        return $r;
    }

    public function test_pow_token_harvested_for_other_cert_is_rejected(): void
    {
        $challenge = $this->service->makeFallbackChallenge('203.0.113.77', 'DMI-BNSP-2026-BI-0042-AAAAAAAA');
        $answer = $this->solve($challenge);

        $spentOther = $this->service->verifyChallenge($this->request([
            '_challenge_token' => $challenge['token'],
            '_challenge_answer' => $answer,
            'cert_id' => 'DMI-BNSP-2026-BI-0043-8QX9K2MA',
        ]), 'DMI-BNSP-2026-BI-0043-8QX9K2MA');
        $this->assertFalse($spentOther, 'Token panen untuk cert A tidak boleh lolos untuk cert B.');
    }

    public function test_pow_token_for_same_cert_is_accepted(): void
    {
        $cert = 'DMI-BNSP-2026-BI-0043-8QX9K2MA';
        $challenge = $this->service->makeFallbackChallenge('203.0.113.77', $cert);
        $answer = $this->solve($challenge);

        $ok = $this->service->verifyChallenge($this->request([
            '_challenge_token' => $challenge['token'],
            '_challenge_answer' => $answer,
            'cert_id' => $cert,
        ]), $cert);
        $this->assertTrue($ok);
    }

    public function test_clear_misses_at_threshold_keeps_gate_armed_until_next_miss(): void
    {
        $ip = '203.0.113.88';
        $threshold = $this->service->missThreshold();
        for ($i = 0; $i < $threshold; $i++) $this->service->recordLookup($ip);
        $this->assertTrue($this->service->requiresChallenge($ip));

        $this->service->clearMisses($ip);

        // Kontrak OPFOR102-03: satu solve membeli tepat satu lookup yang
        // ditantang — counter turun tepat 1 (threshold-1), BUKAN nol penuh.
        $this->assertSame($threshold - 1, $this->service->missCount($ip));
        $this->assertFalse($this->service->requiresChallenge($ip));

        $this->service->recordLookup($ip);
        $this->assertTrue($this->service->requiresChallenge($ip), 'Satu miss baru harus me-re-arm gerbang.');
    }
}
