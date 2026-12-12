<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogAndCertCollationTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_CERT = 'DMI-BNSP-2026-BI-0042-7QX9K2MA';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_canonical_catalog_url_ok(): void
    {
        $this->get('/katalog/bi-analyst')->assertOk();
    }

    /** @return list<array{string, string}> */
    public static function catalogVariantProvider(): array
    {
        return [
            'zwsp-prefix' => ['/%E2%80%8Bbi-analyst', "\u{200B}bi-analyst"],
            'zwsp-dot' => ['/bi%2Eanalyst', 'bi.analyst'],
            'fullwidth' => ['/%EF%BD%82%EF%BD%89-analyst', "\u{FF42}\u{FF49}-analyst"],
            'uppercase' => ['/BI-ANALYST', 'BI-ANALYST'],
            'underscore' => ['/bi_analyst', 'bi_analyst'],
            'accent' => ['/bi-%C3%A9nalyst', "bi-\u{00E9}nalyst"],
        ];
    }

    #[DataProvider('catalogVariantProvider')]
    public function test_katalog_variant_404_and_no_trash_cache_key($path, $rawId): void
    {
        $this->get('/katalog'.$path)->assertNotFound();

        $this->assertFalse(
            Cache::has('dmi:public:program:'.$rawId.':v1'),
            "cache key sampah untuk varian {$rawId}"
        );
    }

    public function test_trailing_space_katalog_404(): void
    {
        $this->get('/katalog/bi-analyst%20')->assertNotFound();
        $this->assertFalse(Cache::has('dmi:public:program:bi-analyst :v1'));
    }

    public function test_verifikasi_canonical_found_and_lowercase_still_found(): void
    {
        $this->get('/verifikasi?cert='.self::VALID_CERT)
            ->assertOk()
            ->assertSee('Hans P****', false);

        $this->get('/verifikasi?cert='.strtolower(self::VALID_CERT))
            ->assertOk()
            ->assertSee('Hans P****', false);
    }

    /** @return list<array{string, string}> */
    public static function certVariantProvider(): array
    {
        return [
            'zwsp-middle' => ['DMI-BNSP-2026-BI-0042-'."\u{200B}".'7QX9K2MA'],
            'fullwidth' => ["\u{FF24}MI-BNSP-2026-BI-0042-7QX9K2MA"],
            'accent' => ['DMI-BNSP-2026-BI-0042-7QX9KMÁ'],
        ];
    }

    public function test_verifikasi_zwsp_prefix_trimmed_by_framework(): void
    {
        $this->get('/verifikasi?cert='.urlencode("\u{200B}".self::VALID_CERT))
            ->assertOk()
            ->assertSee('Hans P****', false);
    }

    #[DataProvider('certVariantProvider')]
    public function test_verifikasi_variant_not_found($variant): void
    {
        $this->get('/verifikasi?cert='.urlencode($variant))
            ->assertOk()
            ->assertSee('Sertifikat tidak ditemukan', false)
            ->assertDontSee('Hans P****', false);
    }

    public function test_verifikasi_trailing_space_after_trim_not_found(): void
    {
        $this->get('/verifikasi?cert='.urlencode(self::VALID_CERT.' '))
            ->assertOk()
            ->assertSee('Hans P****', false);
    }
}
