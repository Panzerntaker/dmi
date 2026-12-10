<?php

namespace Tests\Feature;

use App\Services\PartnerLogoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** TODO100/OPFOR124-01/02 — presentation-attr CSS-escape + <style> split-text. */
class OrchSvgSplitEscapeTest extends TestCase
{
    use RefreshDatabase;

    private PartnerLogoStorageService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(PartnerLogoStorageService::class);
    }

    private function assertRejected(string $svg, string $label): void
    {
        $dataUrl = 'data:image/svg+xml;base64,'.base64_encode($svg);
        try {
            $url = $this->service->resolveLogoUrl(null, ['logoUrl' => $dataUrl, 'name' => 'uji-124']);
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
            return;
        }
        if (is_string($url)) {
            $path = storage_path('app/public/partners/'.basename($url));
            if (File::exists($path)) File::delete($path);
        }
        $this->fail("{$label} diterima, harusnya ditolak.");
    }

    private function assertAccepted(string $svg, string $label): void
    {
        $url = $this->service->resolveLogoUrl(null, [
            'logoUrl' => 'data:image/svg+xml;base64,'.base64_encode($svg),
            'name' => 'uji-124',
        ]);
        $this->assertIsString($url, "{$label} harus diterima.");
        $path = storage_path('app/public/partners/'.basename((string) $url));
        if (File::exists($path)) File::delete($path);
    }

    public function test_presentation_attribute_escaped_url_is_rejected(): void
    {
        $bs = chr(92);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            .'<rect width="10" height="10" fill="u'.$bs.'72l(http://127.0.0.1:8799/fill-esc)"/></svg>';
        $this->assertRejected($svg, 'fill escaped url');
    }

    public function test_style_split_by_comment_is_rejected(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            .'<style>@imp<!--x-->ort "http://127.0.0.1:8799/split1";</style>'
            .'<rect width="10" height="10"/></svg>';
        $this->assertRejected($svg, 'style comment split import');
    }

    public function test_style_split_by_cdata_is_rejected(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            .'<style>rect{fill:url(<![CDATA[http://127.0.0.1:8799/cdata-url]]>)}</style>'
            .'<rect width="10" height="10"/></svg>';
        $this->assertRejected($svg, 'style CDATA split url');
    }

    public function test_internal_fragment_url_still_accepted(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            .'<defs><path id="shape" d="M0 0h10v10z"/></defs>'
            .'<rect width="10" height="10" fill="url(#shape)"/></svg>';
        $this->assertAccepted($svg, 'internal url(#shape)');
    }
}
