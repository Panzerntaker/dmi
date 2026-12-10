<?php

namespace Tests\Feature;

use App\Services\PartnerLogoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * SECURITY-3 / OPFOR74-01 (rute 1-3) + OPFOR84-01 (rute 4-5) — lima payload
 * bypass sanitizer SVG lama harus DITOLAK jalur produksi
 * (PartnerLogoStorageService::resolveLogoUrl via data-URL).
 *
 * R1 `<svg:script>` ber-prefix (74 rute-1)
 * R2 `<x:foreignObject><h:script>` (74 rute-2)
 * R3 UTF-16LE+BOM dengan jebakan komentar CJK untuk gerbang `<svg` (74 rute-3)
 * R4 MathML `<math><mtext><svg:script>` (84 V08)
 * R5 `<svg:script><![CDATA[...]]></svg:script>` (84 V14)
 *
 * Badan JS sengaja bebas token literal src=/href=/on*=/javascript:/data:
 * (pembatas sepele di sanitizer lama, bukan mitigasi — 74-01).
 *
 * Ekspektasi di HEAD 6f98281: kelimanya lolos (FAIL). Pasca-fix sanitizer
 * (parser XML + allowlist / tolak BOM-nonUTF8): kelimanya ValidationException.
 * SVG bersih diterima dan <script> literal ditolak = guard (PASS sekarang).
 */
class OrchSvgSanitizerBypassRegressionTest extends TestCase
{
    use RefreshDatabase;

    private PartnerLogoStorageService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(PartnerLogoStorageService::class);
    }

    private function js(string $marker): string
    {
        return "document.documentElement.setAttribute('data-pwned','{$marker}')";
    }

    private function deleteStored(string $url): void
    {
        $path = storage_path('app/public/partners/'.basename($url));
        if (File::exists($path)) {
            File::delete($path);
        }
    }

    private function assertSvgRejected(string $binary, string $label): void
    {
        $dataUrl = 'data:image/svg+xml;base64,'.base64_encode($binary);

        try {
            $url = $this->service->resolveLogoUrl(null, [
                'logoUrl' => $dataUrl,
                'name' => 'uji-svg',
            ]);
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }

        if (is_string($url)) {
            $this->deleteStored($url);
        }

        $this->fail("Payload {$label} diterima sanitizer (seharusnya ditolak).");
    }

    private function assertSvgAccepted(string $binary, string $label): void
    {
        $url = $this->service->resolveLogoUrl(null, [
            'logoUrl' => 'data:image/svg+xml;base64,'.base64_encode($binary),
            'name' => 'uji-svg',
        ]);
        $this->assertIsString($url, "SVG bersih ({$label}) harus diterima.");
        $this->deleteStored($url);
    }

    // --- Regression: 5 rute bypass ----------------------------------------

    public function test_route1_namespaced_svg_script_is_rejected(): void
    {
        $payload = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:svg="http://www.w3.org/2000/svg">'
            .'<svg:script>'.$this->js('R1').'</svg:script></svg>';
        $this->assertSvgRejected($payload, 'R1 svg:script');
    }

    public function test_route2_namespaced_foreignobject_h_script_is_rejected(): void
    {
        $payload = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/1999/xhtml" xmlns:h="http://www.w3.org/1999/xhtml">'
            .'<x:foreignObject width="100" height="100"><h:script xmlns:h="http://www.w3.org/1999/xhtml">'
            .$this->js('R2').'</h:script></x:foreignObject></svg>';
        $this->assertSvgRejected($payload, 'R2 x:foreignObject+h:script');
    }

    public function test_route3_utf16le_bom_is_rejected(): void
    {
        // Trik 74 rute-3: U+733C U+6776 dalam UTF-16LE = byte 3C 73 76 67 = "<svg".
        $utf8 = '<!-- '."\u{733c}\u{6776}".' --><svg xmlns="http://www.w3.org/2000/svg">'
            .'<script>'.$this->js('R3').'</script></svg>';
        $utf16leBom = "\xFF\xFE".mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8');
        $this->assertSvgRejected($utf16leBom, 'R3 UTF-16LE+BOM');
    }

    public function test_route4_mathml_mtext_svg_script_is_rejected(): void
    {
        $payload = '<svg xmlns="http://www.w3.org/2000/svg">'
            .'<math xmlns="http://www.w3.org/1998/Math/MathML"><mtext>'
            .'<svg:script xmlns:svg="http://www.w3.org/2000/svg">'.$this->js('R4').'</svg:script>'
            .'</mtext></math></svg>';
        $this->assertSvgRejected($payload, 'R4 math/mtext svg:script (V08)');
    }

    public function test_route5_cdata_prefixed_script_is_rejected(): void
    {
        $payload = '<svg xmlns="http://www.w3.org/2000/svg">'
            .'<svg:script xmlns:svg="http://www.w3.org/2000/svg"><![CDATA['.$this->js('R5').']]></svg:script>'
            .'</svg>';
        $this->assertSvgRejected($payload, 'R5 CDATA svg:script (V14)');
    }

    // --- Guard (PASS di HEAD, harus tetap PASS pasca-fix) -----------------

    public function test_literal_script_is_rejected(): void
    {
        $payload = '<svg xmlns="http://www.w3.org/2000/svg"><script>'.$this->js('CTRL').'</script></svg>';
        $this->assertSvgRejected($payload, 'kontrol <script> literal');
    }

    public function test_clean_svg_is_accepted(): void
    {
        $payload = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            .'<rect width="10" height="10" fill="#ffffff"/></svg>';
        $this->assertSvgAccepted($payload, 'rect bersih');
    }

    public function test_external_xml_base_is_rejected(): void
    {
        // TODO100 #50 / OPFOR104-02: xml:base tidak boleh mengubah basis
        // resolusi fragmen internal.
        $payload = '<svg xmlns="http://www.w3.org/2000/svg" xml:base="https://127.0.0.1:8799/">'
            .'<defs><path id="shape" d="M0 0h10v10z"/></defs>'
            .'<use href="#shape"/></svg>';
        $this->assertSvgRejected($payload, 'xml:base eksternal');
    }
}
