<?php

namespace Tests\Feature;

use App\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave40LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_privasi_page_renders_core_points(): void
    {
        $res = $this->get('/privasi');
        $res->assertOk();
        $res->assertSee('Kebijakan Privasi', false);
        $res->assertSee(config('dmi.contact.email'), false);
        $res->assertSee(config('dmi.contact.whatsapp_label'), false);
        $res->assertSee('nama tampilan Anda', false);
        $res->assertSee('ingat-saya', false);
        $res->assertSee('penyimpanan lokal peramban', false);
        $res->assertSee('Undang-Undang No. 27 Tahun 2022', false);
        $res->assertSee('memakai tracker iklan atau analitik pihak ketiga', false);
        $res->assertDontSee('lorem', false);
    }

    public function test_ketentuan_page_renders_core_points(): void
    {
        $res = $this->get('/ketentuan');
        $res->assertOk();
        $res->assertSee('Syarat &amp; Ketentuan', false);
        $res->assertSee('BNSP-LSP-2121-ID', false);
        $res->assertSee('menahan kursi', false);
        $res->assertSee('Turnstile bila terkonfigurasi', false);
        $res->assertSee('Undang-Undang No. 27 Tahun 2022', false);
        $res->assertSee('UU PDP', false);
        $res->assertDontSee('lorem', false);

        foreach (['/privasi', '/ketentuan'] as $legalPath) {
            $html = $this->get($legalPath)->assertOk()->getContent();
            // .detail-list li di-render grid 2 kolom (::before panah + <span> isi);
            // <li> telanjang di blok ini mematahkan grid. Scope ke blok .detail-list
            // saja — <li> footer/layout di luar kontrak ini.
            preg_match_all('/<ul class="detail-list">(.*?)<\/ul>/s', $html, $blocks);
            $this->assertNotEmpty($blocks[1], "blok .detail-list tidak ditemukan di {$legalPath}");
            foreach ($blocks[1] as $block) {
                $this->assertDoesNotMatchRegularExpression('/<li>(?!<span>)/', $block, "Setiap <li> .detail-list di {$legalPath} wajib terbungkus <span>");
            }
        }
    }

    public function test_footer_bottom_links_present_on_public_pages(): void
    {
        $program = Program::query()->firstOrFail();
        $urls = [
            '/', '/katalog', '/masuk', '/verifikasi', '/kontak',
            '/katalog/'.$program->id, '/privasi', '/ketentuan',
        ];
        foreach ($urls as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $pos = strpos($html, 'footer__bottom');
            $this->assertNotFalse($pos, "footer__bottom hilang di {$url}");
            $tail = substr($html, $pos);
            $this->assertStringContainsString(route('privasi', absolute: false), $tail, "link privasi footer hilang di {$url}");
            $this->assertStringContainsString(route('ketentuan', absolute: false), $tail, "link ketentuan footer hilang di {$url}");
        }
    }

    public function test_consent_labels_link_legal_pages_with_noopener(): void
    {
        $program = Program::query()->firstOrFail();
        $user = \App\Models\User::factory()->create(['email' => 'w40consent@gmail.com']);

        // Form pendaftaran (termasuk label consent) hanya dirender untuk user
        // terautentikasi (@auth); guest hanya melihat CTA daftar akun.
        $html = $this->actingAs($user)->get('/katalog/'.$program->id)->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('privasi').'" target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('href="'.route('ketentuan').'" target="_blank" rel="noopener noreferrer"', $html);

        $html = $this->actingAs($user)->get('/katalog')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('privasi').'" target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('href="'.route('ketentuan').'" target="_blank" rel="noopener noreferrer"', $html);

        auth()->logout();

        $html = $this->get('/masuk')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('privasi').'"', $html);
        $this->assertStringContainsString('href="'.route('ketentuan').'"', $html);

        $html = $this->get('/kontak')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('privasi').'" target="_blank" rel="noopener noreferrer"', $html);
    }

    public function test_legal_pages_are_get_only(): void
    {
        foreach (['/privasi', '/ketentuan'] as $path) {
            $this->call('POST', $path)->assertStatus(405);
        }
    }

    public function test_legal_pages_force_no_store(): void
    {
        // Layout memuat nama depan user login di header, jadi HTML legal
        // bervariasi per sesi dan tidak boleh tersimpan di cache bersama.
        foreach (['/privasi', '/ketentuan'] as $path) {
            $this->get($path)->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_consent_label_does_not_wrap_legal_links(): void
    {
        // W40-BE-02: konten interaktif di dalam <label> ambigu untuk klik
        // dan screen reader — link legal wajib di luar elemen label consent.
        $user = \App\Models\User::factory()->create(['email' => 'w40label@gmail.com']);
        $html = $this->actingAs($user)->get('/katalog')->assertOk()->getContent();

        preg_match_all('/<label class="check">(.*?)<\/label>/s', $html, $labels);
        $this->assertNotEmpty($labels[1], 'label consent tidak ditemukan di katalog auth');
        foreach ($labels[1] as $labelHtml) {
            $this->assertStringNotContainsString('route', $labelHtml);
            $this->assertStringNotContainsString(route('privasi'), $labelHtml);
            $this->assertStringNotContainsString(route('ketentuan'), $labelHtml);
        }
    }
}
