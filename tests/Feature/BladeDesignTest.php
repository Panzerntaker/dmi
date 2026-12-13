<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kontrak tampilan Blade: memastikan elemen desain OG (warna, hero 2 kolom,
 * dark mode, sertifikat, admin CRUD/ekspor) tetap ada dan tidak regresi.
 */
class BladeDesignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    // ------------------------------------------------------------- palet CSS

    public function test_stylesheet_carries_og_palette_and_radii(): void
    {
        $css = (string) file_get_contents(public_path('css/dmi.css'));

        // Palet OG utama (light + dark).
        foreach (['#f5f0e6', '#0e1f38', '#e05a1e', '#b84310', '#f5935a', '#fdfbf7', '#dfd5c3', '#0a1628', '#11223d', '#f27435', '#f4efe6'] as $hex) {
            $this->assertStringContainsString($hex, strtolower($css), "Warna {$hex} hilang dari stylesheet.");
        }

        // Sudut membulat 10-16px dan shadow halus.
        $this->assertMatchesRegularExpression('/--radius-sm:\s*10px/', $css);
        $this->assertMatchesRegularExpression('/--radius-lg:\s*16px/', $css);
        $this->assertStringContainsString('--shadow-sm:', $css);
        $this->assertStringContainsString('--shadow:', $css);

        // Sticky navbar glass-morphism.
        $this->assertMatchesRegularExpression('/\.site-header\s*\{[^}]*position:\s*sticky/s', $css);
        $this->assertStringContainsString('backdrop-filter', $css);

        // Latar architectural grid hero.
        $this->assertMatchesRegularExpression('/background-size:\s*40px 40px/', $css);

        // Dark mode.
        $this->assertStringContainsString('html.dark', $css);
    }

    // ------------------------------------------------------------------ hero

    public function test_home_renders_two_column_hero_with_identity_card(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('hero__left', $html);
        $this->assertStringContainsString('stat-strip', $html);
        $this->assertStringContainsString('identity-card', $html);
        $this->assertStringContainsString('Identitas Lembaga', $html);
        $this->assertStringContainsString('Terdaftar BNSP', $html);

        // Eyebrow & CTA memakai kelas aksen OG.
        $this->assertStringContainsString('hero__eyebrow', $html);
        $this->assertStringContainsString('btn--accent', $html);

        // 4 metrik stat strip (hitung hanya di dalam blok .stat-strip).
        preg_match('/<dl class="stat-strip">(.*?)<\/dl>/s', $html, $m);
        $this->assertNotEmpty($m, 'Blok .stat-strip tidak ditemukan.');
        $this->assertSame(4, substr_count($m[1], '<dt>'), 'Stat strip hero harus berisi 4 metrik.');
    }

    public function test_home_renders_theme_toggle_and_antifouc_script(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('data-theme-toggle', $html);
        // Wave-10 (M-2/M-3): logika tema diekstrak ke public/js/theme.js dan
        // dimuat sinkron di <head> (anti-FOUC) — string dmi_theme kini hidup
        // di file itu, bukan lagi inline di HTML.
        $headEnd = strpos($html, '</head>');
        $scriptPos = strpos($html, '/js/theme.js');
        $this->assertNotFalse($scriptPos);
        $this->assertLessThan($headEnd, $scriptPos, 'Script tema anti-FOUC harus di <head>.');
        $themeJs = (string) file_get_contents(public_path('js/theme.js'));
        $this->assertStringContainsString("localStorage.getItem('dmi_theme')", $themeJs);
        $this->assertStringContainsString("localStorage.setItem('dmi_theme'", $themeJs);
    }

    public function test_icons_are_size_locked(): void
    {
        $css = (string) file_get_contents(public_path('css/dmi.css'));

        $this->assertMatchesRegularExpression('/\.icon\s*\{[^}]*width:\s*18px/s', $css);
        $this->assertMatchesRegularExpression('/\.icon\s*\{[^}]*height:\s*18px/s', $css);
        $this->assertMatchesRegularExpression('/\.icon--sm\s*\{[^}]*width:\s*16px/s', $css);
        $this->assertMatchesRegularExpression('/\.icon--lg\s*\{[^}]*width:\s*20px/s', $css);
        $this->assertMatchesRegularExpression('/\.icon\s*\{[^}]*flex:\s*none/s', $css);
    }

    public function test_partner_logos_have_monogram_fallback(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        // Setiap logo mitra memiliki data-monogram + handler onerror.
        $this->assertGreaterThanOrEqual(14, substr_count($html, 'data-monogram='));
        $this->assertStringContainsString('data-monogram-fallback', $html);
        // Setiap kartu mitra memiliki fallback monogram singkatan & URL logo lokal optimal.
        $this->assertStringContainsString('data-monogram="BGN"', $html, 'Monogram fallback Badan Gizi Nasional tidak muncul.');
        $this->assertStringContainsString('/images/partners/bgn.webp', $html);
        $this->assertStringContainsString('/images/partners/jw2.webp', $html);
    }

    public function test_assessor_cards_expose_copy_actions(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        // Email staf di-encode base64 agar tidak bisa dipanen dari HTML.
        $this->assertStringContainsString('data-copy-b64=', $html);
        $this->assertStringContainsString('data-copy-label', $html);
        // Wave-10: handler clipboard diekstrak ke public/js/site.js.
        $this->assertStringContainsString('navigator.clipboard.writeText', (string) file_get_contents(public_path('js/site.js')));
        // Instagram & kirim email tetap tersedia.
        $this->assertStringContainsString('mailto:', $html);
        $this->assertStringContainsString('instagram.com', $html);
    }

    // ------------------------------------------------------------ verifikasi

    public function test_verification_page_lists_clickable_sample_ids_when_configured(): void
    {
        // Default produksi: daftar contoh KOSONG — mempublikasikan ID nyata
        // memberi penyerang titik awal yang valid.
        $plain = $this->get('/verifikasi')->assertOk()->getContent();
        $this->assertStringNotContainsString('class="sample-id"', $plain);

        // Hanya ID yang benar-benar terdaftar yang boleh tampil sebagai contoh.
        $certIds = \App\Models\Certificate::query()->orderBy('cert_id')->pluck('cert_id')->all();
        config(['dmi.verify_samples' => [$certIds[0]]]);

        $html = $this->get('/verifikasi')->assertOk()->getContent();
        $this->assertStringContainsString('sample-ids', $html);
        $this->assertStringContainsString('class="sample-id"', $html);
        $this->assertStringContainsString($certIds[0], $html);
        // Sertifikat lain yang tidak dikonfigurasi tidak ikut diiklankan.
        $this->assertStringNotContainsString($certIds[1] ?? 'DMI-BNSP-2026-XX-0000-NONE', $html);
    }

    public function test_certificate_preview_has_frame_stamp_digest_and_print(): void
    {
        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();

        $this->assertStringContainsString('cert__seal', $html, 'Cap segel visual hilang.');
        $this->assertStringContainsString('cert__stamp', $html);
        $this->assertStringContainsString('cert__integrity', $html);
        $this->assertStringContainsString('cap integritas sha-256', $html);
        $this->assertStringContainsString('data-print-certificate', $html);

        // Cap integritas TIDAK menyertakan nama pemegang. Kalau disertakan,
        // penonton anonim bisa menebak nama lalu mencocokkan SHA-256 untuk
        // memastikan tebakan — masking "Hans P****" jadi tidak berguna.
        $certificate = Certificate::query()->whereKey('DMI-BNSP-2026-BI-0042-7QX9K2MA')->firstOrFail();

        // Cap v2: HMAC kunci server atas payload yang memuat nama, masa
        // berlaku, dan status. Halaman harus menampilkan nilai kanonik itu.
        $svc = app(\App\Services\VerificationSecurityService::class);
        $expected = $svc->certificateDigestHex($certificate);

        $compact = preg_replace('/\s+/', '', (string) preg_match('/<code>([^<]+)<\/code>/', $html, $m) ? $m[1] : '');

        $this->assertSame($expected, $compact, 'Cap di halaman harus sama dengan cap kanonik server.');
        $this->assertNotSame(
            strtoupper(hash('sha256', $svc->certificateDigestPayload($certificate))),
            $compact,
            'Cap harus HMAC, bukan SHA-256 terbuka.'
        );
    }

    public function test_certificate_frame_uses_double_navy_tangerine_border(): void
    {
        $css = (string) file_get_contents(public_path('css/dmi.css'));

        $this->assertMatchesRegularExpression('/\.cert\s*\{[^}]*border:\s*2px solid var\(--ink\)/s', $css);
        $this->assertMatchesRegularExpression('/\.cert\s*\{[^}]*inset 0 0 0 7px var\(--accent\)/s', $css);
    }

    // ----------------------------------------------------------------- admin

    public function test_admin_can_export_registrations_csv(): void
    {
        $admin = User::factory()->admin()->create();

        // Field form mengikuti RegistrationController@store (programId/batchIndex/consent).
        $this->actingAs(User::factory()->create(['email' => 'ekspor@example.com']))
            ->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Ekspor',
            'email' => 'ekspor@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertRedirect();

        $response = $this->actingAs($admin)->get('/admin/pendaftaran/ekspor');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body, 'CSV harus diawali BOM UTF-8 untuk Excel.');
        $this->assertStringContainsString('Kode Registrasi', $body);

        // Registrasi yang dibuat lewat form publik harus muncul di ekspor (filter diterapkan).
        $registration = Registration::query()->first();
        $this->assertNotNull($registration, 'Registrasi uji tidak tersimpan.');
        $this->assertStringContainsString($registration->reg_code, $body);
        $this->assertStringContainsString($registration->email, $body);
    }

    public function test_admin_program_create_edit_and_toggle(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/program', [
            'id' => 'crud-uji',
            'reg_code' => 'CU',
            'title' => 'Program CRUD Uji',
            'scheme' => 'mandiri',
            'cat' => 'bisnis',
            'price' => 300000,
            'fee_uji' => 0,
            'fee_latih' => 300000,
            'jp' => 8,
            'unit_group' => 'J.620100',
            'audience' => 'Umum',
            'outcome' => 'Mampu',
            'delivery' => 'Online',
            'active' => '1',
        ])->assertRedirect(route('admin.programs'));

        $this->assertDatabaseHas('programs', ['id' => 'crud-uji', 'price' => 300000]);

        // Edit cepat (harga & status).
        $this->actingAs($admin)->patch('/admin/program/crud-uji', [
            'price' => 325000,
            'fee_uji' => 125000,
            'fee_latih' => 200000,
            'active' => '1',
        ])->assertRedirect();

        $this->assertSame(325000, (int) Program::query()->whereKey('crud-uji')->value('price'));

        // Toggle -> nonaktif.
        $this->actingAs($admin)->patch('/admin/program/crud-uji/toggle')->assertRedirect();
        $this->assertFalse((bool) Program::query()->whereKey('crud-uji')->value('active'));

        // Toggle lagi -> aktif.
        $this->actingAs($admin)->patch('/admin/program/crud-uji/toggle')->assertRedirect();
        $this->assertTrue((bool) Program::query()->whereKey('crud-uji')->value('active'));
    }

    public function test_non_admin_cannot_export_or_toggle(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/admin/pendaftaran/ekspor')->assertNotFound();
        $this->actingAs($member)->patch('/admin/program/bi-analyst/toggle')->assertNotFound();
    }

    public function test_admin_pages_render_with_new_controls(): void
    {
        $admin = User::factory()->admin()->create();

        $programs = $this->actingAs($admin)->get('/admin/program')->assertOk()->getContent();
        $this->assertStringContainsString('Tambah Program Baru', $programs);
        $this->assertStringContainsString('/admin/program/bi-analyst/toggle', $programs);
        $this->assertStringContainsString('Nonaktifkan', $programs);
        $this->assertStringContainsString('program-editor', $programs);

        $registrations = $this->actingAs($admin)->get('/admin/pendaftaran')->assertOk()->getContent();
        $this->assertStringContainsString('Ekspor CSV', $registrations);
        $this->assertStringContainsString('/admin/pendaftaran/ekspor', $registrations);
    }

    public function test_registration_status_badges_render(): void
    {
        $admin = User::factory()->admin()->create();
        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-9999',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => '14-15 Nov 2026',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Badge Uji',
            'email' => 'badge@example.com',
            'phone' => '081200000000',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => 'pending',
            'admin_note' => '',
        ]);

        $html = $this->actingAs($admin)->get('/admin/pendaftaran')->assertOk()->getContent();

        $this->assertStringContainsString('badge badge--pending', $html);
    }

    public function test_tuk_code_is_removed_from_public_views_while_keeping_lsp_license(): void
    {
        foreach (['/', '/katalog', '/kontak', '/masuk', '/verifikasi', '/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('TUK-2121-067', $html, "Kode TUK masih muncul pada {$url}.");
            $this->assertStringNotContainsString('Kode TUK', $html, "Label Kode TUK masih muncul pada {$url}.");
        }

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('BNSP-LSP-2121-ID', $home);

        $renderer = (string) file_get_contents(public_path('js/cert-renderer.js'));
        $this->assertStringNotContainsString('Penanggung Jawab TUK-2121-067', $renderer);
        $this->assertStringNotContainsString("fillText('TUK-2121-067'", $renderer);
    }
}
