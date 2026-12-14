<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave40UiSwarmFixTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_legal_pages_use_scoped_wrapper_and_stack_without_inline_panel_style(): void
    {
        foreach (['/privasi', '/ketentuan'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('legal-content', $html, $path);
            $this->assertStringContainsString('legal-stack', $html, $path);
            $this->assertStringNotContainsString('style="margin-bottom:20px"', $html, $path);
            $this->assertStringContainsString('Dokumen Resmi', $html, $path);
        }
    }

    public function test_inline_technical_tokens_do_not_use_mono_uppercase_class(): void
    {
        $privasi = $this->get('/privasi')->assertOk()->getContent();
        $ketentuan = $this->get('/ketentuan')->assertOk()->getContent();

        foreach (['@gmail.com', 'XSRF-TOKEN', 'localStorage'] as $token) {
            $this->assertStringContainsString('<code class="inline-code">'.$token.'</code>', $privasi, $token);
            $this->assertStringNotContainsString('<span class="mono">'.$token.'</span>', $privasi, $token);
        }

        $this->assertStringContainsString('<code class="inline-code">BNSP-LSP-2121-ID</code>', $ketentuan);
        $this->assertStringContainsString('<code class="inline-code">@gmail.com</code>', $ketentuan);
        $this->assertStringNotContainsString('<span class="mono">BNSP-LSP-2121-ID</span>', $ketentuan);
    }

    public function test_stylesheet_defines_scoped_legal_rules_and_preserve_case_token(): void
    {
        $css = file_get_contents(public_path('css/dmi.css'));

        $this->assertStringContainsString('.inline-code {', $css);
        $this->assertStringContainsString('text-transform: none;', $css);
        $this->assertStringContainsString('.legal-stack { display: grid; gap: 20px; }', $css);
        $this->assertStringContainsString('.legal-content .panel > h3 { margin-bottom: 12px; }', $css);
        $this->assertStringContainsString('.legal-content .detail-list li:last-child { border-bottom: 0; }', $css);
        $this->assertStringContainsString('.legal-content .detail-list + p { margin-top: 14px; }', $css);
        $this->assertStringContainsString('.legal-content .panel a {', $css);
        $this->assertStringContainsString('.legal-note {', $css);
        $this->assertStringContainsString('.footer__legal a:focus-visible', $css);
    }

    public function test_deploy_sh_has_no_backtick_inside_double_quoted_ssh_payload(): void
    {
        $sh = file_get_contents(base_path('deploy/deploy.sh'));
        $this->assertStringNotContainsString('`optimize:clear`', $sh);
        $this->assertStringContainsString('Dulu hanya optimize:clear, sehingga config /', $sh);
    }

    public function test_consent_notes_use_legal_note_class(): void
    {
        // Modal consent katalog hanya ter-render untuk user login (@auth);
        // guest hanya melihat CTA buat-akun / gabung program.
        $user = \App\Models\User::factory()->create(['email' => 'w40ui-note@gmail.com']);
        $katalog = $this->actingAs($user)->get('/katalog')->assertOk()->getContent();
        $this->assertStringContainsString('class="legal-note"', $katalog);
        auth()->logout();

        $masuk = $this->get('/masuk')->assertOk()->getContent();
        $this->assertStringContainsString('class="legal-note"', $masuk);

        $kontak = $this->get('/kontak')->assertOk()->getContent();
        $this->assertStringContainsString('class="legal-note"', $kontak);
    }
}
