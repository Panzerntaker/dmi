<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\IdentifierService;
use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * OPFOR103-01: varian unicode ID format lama (fullwidth, small hyphen) harus
 * dikenali sebagai legacy — MySQL mem-fold-nya saat lookup, jadi deteksi
 * yang hanya ASCII membiarkan gerbang PoW/tantangan terlewati.
 */
class OrchLegacyCertUnicodeGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.turnstile.challenge_legacy_ids' => true]);
        Cache::flush();
    }

    public function test_ascii_legacy_id_is_detected(): void
    {
        $this->assertTrue(IdentifierService::isLegacyCertificateId('DMI-BNSP-2024-ID-0001'));
    }

    public function test_fullwidth_unicode_variant_is_detected_as_legacy(): void
    {
        // ＤＭＩ－ＢＮＳＰ－２０２４－ＩＤ－０００１ (fullwidth)
        $variant = 'ＤＭＩ－ＢＮＳＰ－２０２４－ＩＤ－０００１';
        $this->assertTrue(IdentifierService::isLegacyCertificateId($variant));
    }

    public function test_small_hyphen_variant_is_detected_as_legacy(): void
    {
        $variant = "DMI\u{FE63}BNSP-2024-ID-0001";
        $this->assertTrue(IdentifierService::isLegacyCertificateId($variant));
    }

    public function test_unicode_legacy_variant_requires_challenge(): void
    {
        $svc = app(VerificationSecurityService::class);
        $variant = 'ＤＭＩ－ＢＮＳＰ－２０２４－ＩＤ－０００１';
        $this->assertTrue($svc->requiresChallengeForId('203.0.113.7', $variant));
    }
}
