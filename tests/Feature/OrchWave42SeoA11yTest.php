<?php

namespace Tests\Feature;

use App\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave42SeoA11yTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_sitemap_lists_only_public_active_urls(): void
    {
        $inactive = Program::query()->where('id', 'bi-analyst')->firstOrFail()
            ->replicate();
        $inactive->forceFill([
            'id' => 'arsip-nonaktif',
            'reg_code' => 'W42INACT',
            'title' => 'Program Arsip',
            'active' => false,
        ])->save();

        $response = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        $xml = (string) $response->getContent();
        $appUrl = rtrim((string) config('app.url'), '/');

        foreach (['/', '/katalog', '/kontak', '/privasi', '/ketentuan'] as $path) {
            $this->assertStringContainsString('<loc>'.$appUrl.$path.'</loc>', $xml, "sitemap hilang {$path}");
        }
        $this->assertStringContainsString('<loc>'.$appUrl.'/katalog/bi-analyst</loc>', $xml);
        $this->assertStringNotContainsString('/katalog/arsip-nonaktif', $xml);
        $this->assertStringNotContainsString('/verifikasi', $xml);
        $this->assertStringNotContainsString('/masuk', $xml);
        $this->assertStringNotContainsString('/admin/', $xml);
        $this->post('/sitemap.xml')->assertStatus(405);
    }

    public function test_robots_txt_advertises_absolute_sitemap(): void
    {
        $response = $this->get('/robots.txt')->assertOk();
        $appUrl = rtrim((string) config('app.url'), '/');
        $this->assertStringContainsString('Sitemap: '.$appUrl.'/sitemap.xml', (string) $response->getContent());
    }

    public function test_public_pages_have_canonical_og_and_jsonld_and_auth_suppressed(): void
    {
        $appUrl = rtrim((string) config('app.url'), '/');
        $katalog = $this->get('/katalog?q=xyz&cat=data')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$appUrl.'/katalog">', $katalog);
        $this->assertStringContainsString('property="og:title"', $katalog);

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('property="og:image"', $home);
        $this->assertStringContainsString('name="twitter:card"', $home);
        $this->assertMatchesRegularExpression('/<script type="application\/ld\+json" nonce="[^"]+">/', $home);
        $this->assertStringContainsString('"Organization"', $home);

        $program = $this->get('/katalog/bi-analyst')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$appUrl.'/katalog/bi-analyst">', $program);
        $this->assertStringContainsString('"Course"', $program);
        $this->assertStringNotContainsString('"offers"', $program);

        $login = $this->get('/masuk')->assertOk()->getContent();
        $this->assertStringContainsString('noindex', $login);
        $this->assertStringNotContainsString('rel="canonical"', $login);
        $this->assertStringNotContainsString('property="og:title"', $login);
    }

    public function test_dialog_partials_render_outside_main_and_fonts_not_duplicated(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $mainClose = strpos($html, '</main>');
        $this->assertNotFalse($mainClose);
        $this->assertGreaterThan($mainClose, strpos($html, 'id="syllabusDrawer"'));
        $this->assertGreaterThan($mainClose, strpos($html, 'id="verifyModal"'));
        $cssUrl = 'https://fonts.googleapis.com/css2?';
        $this->assertSame(1, substr_count($html, $cssUrl));
    }

    public function test_css_contrast_focus_and_font_contracts(): void
    {
        $css = (string) file_get_contents(public_path('css/dmi.css'));
        $this->assertStringContainsString('--ink-muted: #556173;', $css);
        $this->assertStringContainsString('--accent-ink: #a83c0d;', $css);
        $this->assertStringContainsString('--accent-ink: #f5935a;', $css);
        $this->assertStringNotContainsString('outline: none', $css);
        $this->assertStringContainsString(':focus-visible', $css);
        $this->assertStringContainsString('box-shadow: 0 0 0 4px var(--accent-ink)', $css);
        $this->assertStringContainsString('pengecualian proporsional', $css);
        $this->assertSame(0, preg_match('/font-size:\s*(9\.5|10|10\.5|11|11\.5)px/', $this->cssOutsideCert($css)));
    }

    public function test_csp_connect_src_allows_turnstile_handshake(): void
    {
        $csp = (string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("connect-src 'self' https://challenges.cloudflare.com;", $csp);
    }

    public function test_js_ticket_comments_removed_behaviour_words_kept(): void
    {
        foreach (['site.js', 'theme.js', 'reg-pow-boot.js', 'admin-certificates.js'] as $file) {
            $js = (string) file_get_contents(public_path('js/'.$file));
            $this->assertStringNotContainsString('TODO100', $js, $file);
            $this->assertStringNotContainsString('wave-17', $js, $file);
            $this->assertStringNotContainsString('wave-18', $js, $file);
            $this->assertStringNotContainsString('W38 L-01b', $js, $file);
        }
        $siteJs = (string) file_get_contents(public_path('js/site.js'));
        $this->assertStringContainsString('Focus trap', $siteJs);
        $this->assertStringContainsString('inert', $siteJs);
        $this->assertStringNotContainsString('font-size:10px', $siteJs);
        $this->assertStringNotContainsString('font-size:10.5px', $siteJs);
        $this->assertStringNotContainsString('font-size:11.5px', $siteJs);
        // Dialog stack: helper tidak lagi terkurung blok katalog, Escape hanya
        // menutup dialog teratas (lightbox di /verifikasi + tumpukan verify>lightbox).
        $this->assertStringContainsString('var dialogStack = []', $siteJs);
        $this->assertStringContainsString("if (idx !== dialogStack.length - 1 && !opts.belowTop) return;", $siteJs);
        $this->assertStringContainsString('var top = dialogStack[dialogStack.length - 1];', $siteJs);
        $marker = strpos($siteJs, 'var dialogStack = []');
        $catalogGuard = strpos($siteJs, "if (programsDataEl && drawerBackdrop && regBackdrop) {");
        $this->assertNotFalse($marker);
        $this->assertNotFalse($catalogGuard);
        $this->assertLessThan($catalogGuard, $marker, 'helper dialog harus sebelum guard katalog');
        $this->assertStringNotContainsString('dialogPrev', $siteJs);
        $this->assertSame(2, substr_count($siteJs, "document.addEventListener('keydown'"), 'hanya handler dialog terpusat + mobile nav');
    }

    private function cssOutsideCert(string $css): string
    {
        $start = strpos($css, '.cert {');
        $end = strpos($css, '.verify-form {');

        return $start === false || $end === false || $end <= $start
            ? $css
            : substr($css, 0, $start).substr($css, $end);
    }
}
