<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Inquiry;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        // TODO100 #86 (wave-11): cegat tulis logo ke disk fake, bukan disk nyata dev.
        \Illuminate\Support\Facades\Storage::fake('public');
    }

    public function test_web_registration_on_full_batch_does_not_leave_orphan_row(): void
    {
        $batch = ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->firstOrFail();
        $batch->forceFill(['seats' => 0])->save();

        $this->actingAs(\App\Models\User::factory()->create(['email' => 'penuh@example.com']))
            ->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Calon Penuh',
            'email' => 'penuh@example.com',
            'phone' => '081234567891',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertSessionHasErrors('batchIndex');

        $this->assertSame(0, Registration::query()->count());
        $this->assertSame(0, (int) $batch->fresh()->seats);
    }

    public function test_admin_cancelling_and_reactivating_registration_syncs_batch_seats(): void
    {
        $admin = User::factory()->admin()->create();
        $batch = ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->firstOrFail();
        $batch->forceFill(['seats' => 1])->save();

        $this->actingAs(\App\Models\User::factory()->create(['email' => 'kursi@example.com']))
            ->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Kursi',
            'email' => 'kursi@example.com',
            'phone' => '081234567892',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertRedirect();

        $registration = Registration::query()->firstOrFail();
        $this->assertSame(0, (int) $batch->fresh()->seats);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => 'cancelled',
                'admin_note' => 'Dibatalkan uji',
            ])
            ->assertRedirect();

        $this->assertSame('cancelled', $registration->fresh()->status);
        $this->assertSame(1, (int) $batch->fresh()->seats);

        // Habiskan kursi secara eksternal agar reaktivasi ditolak dan status tetap cancelled.
        $batch->forceFill(['seats' => 0])->save();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => 'confirmed',
                'admin_note' => 'Coba aktifkan lagi',
            ])
            ->assertSessionHasErrors('batchIndex');

        $this->assertSame('cancelled', $registration->fresh()->status);
        $this->assertSame(0, (int) $batch->fresh()->seats);

        // Bila kursi tersedia, reaktivasi kembali mengurangi kuota.
        $batch->forceFill(['seats' => 2])->save();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => 'confirmed',
                'admin_note' => 'Kursi tersedia',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('confirmed', $registration->fresh()->status);
        $this->assertSame(1, (int) $batch->fresh()->seats);
    }

    public function test_admin_csv_export_neutralizes_formula_injection(): void
    {
        $admin = User::factory()->admin()->create();

        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-7777',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => '14-15 Nov 2026',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => '=CMD|"/C calc"!A0',
            'email' => 'formula@example.com',
            'phone' => '+6281234567890',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => 'pending',
            'admin_note' => '  @SUM(1+1)',
        ]);

        $body = $this->actingAs($admin)
            ->get('/admin/pendaftaran/ekspor')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'=CMD|", $body);
        $this->assertStringContainsString("'+6281234567890", $body);
        $this->assertStringContainsString("'  @SUM(1+1)", $body);
    }

    public function test_home_matches_og_sections_and_local_assessor_images(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        foreach (['id="tentang"', 'id="layanan"', 'id="katalog"', 'id="verifikasi"', 'id="mitra"', 'id="asesor"', 'id="kontak"', 'class="theme-fab"', 'Lihat Silabus', 'Sertifikasi BNSP', '/images/aistudio/yulianawati_84dee95d.jpeg'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }

        $this->assertStringNotContainsString('/assets/aistudio/', $html);
        $this->assertFileExists(public_path('images/aistudio/yulianawati_84dee95d.jpeg'));
    }

    public function test_katalog_supports_bnsp_scheme_filter(): void
    {
        $html = $this->get('/katalog?cat=bnsp')->assertOk()->getContent();

        $this->assertStringContainsString('Business Intelligence Analyst', $html);
        $this->assertStringNotContainsString('Pelatihan Mandiri · Non-BNSP', $html);
    }

    public function test_certificate_modal_and_webp_renderer_are_wired(): void
    {
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="verifyModal"', $home);
        $this->assertStringContainsString('data-open-verify=""', $home);
        $this->assertStringContainsString('/js/cert-renderer.js', $home);
        // Beranda tidak boleh memuat ID sertifikat asli sebagai contoh.
        $this->assertStringNotContainsString('data-open-verify="DMI-BNSP-2026-BI-0042-7QX9K2MA"', $home);

        $verif = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('id="verifikasi-webp-panel"', $verif);
        $this->assertStringContainsString('SERTIFIKAT KOMPETENSI', $verif);
        $this->assertStringContainsString('Direktur Utama', $verif);
    }

    public function test_get_daftar_redirects_to_catalog_instead_of_405(): void
    {
        // Sebelumnya GET /daftar -> 405 mentah ("Oops! An Error Occurred"),
        // padahal URL itu wajar diketik/di-bookmark pengunjung.
        $this->get('/daftar')->assertRedirect('/katalog');
    }

    public function test_verify_samples_render_only_when_configured(): void
    {
        $demoA = 'DMI-BNSP-2026-BI-0042-7QX9K2MA';
        $demoB = 'DMI-BNSP-2026-DS-0108-3NPM8TVW';

        // Default produksi: daftar kosong, jadi tidak ada ID nyata yang
        // dipublikasikan sebagai titik awal enumerasi.
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-open-verify=""', $home);
        $this->assertStringNotContainsString('data-open-verify="'.$demoA.'"', $home);
        $this->assertStringNotContainsString('Coba contoh', $home);

        // Setelah dikonfigurasi, tombol contoh muncul di modal beranda dan di
        // halaman /verifikasi (dulu keduanya bisa menampilkan ID format lama
        // yang sudah tidak ada di basis data).
        config(['dmi.verify_samples' => [$demoA, $demoB]]);
        $this->app->forgetInstance('dmi.resolved_config');

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Coba contoh', $home);
        $this->assertStringContainsString('data-open-verify="'.$demoA.'"', $home);
        $this->assertStringContainsString('data-open-verify="'.$demoB.'"', $home);

        $verif = $this->get('/verifikasi')->assertOk()->getContent();
        $this->assertStringContainsString('Coba contoh', $verif);
        $this->assertStringContainsString('cert='.$demoA, $verif);
        $this->assertStringContainsString('cert='.$demoB, $verif);
    }

    public function test_member_can_register_login_and_manage_own_registrations_on_web(): void
    {
        $batch = ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->firstOrFail();
        $batch->forceFill(['seats' => 3])->save();

        // Daftar akun peserta baru lewat web -> respons seragam ke /masuk
        // (tanpa auto-login, agar email terdaftar & baru tidak bisa dibedakan).
        $this->post('/daftar-akun', [
            'name' => 'Peserta Baru',
            'email' => 'peserta.web@gmail.com',
            'password' => 'SandiPeserta!123',
            'password_confirmation' => 'SandiPeserta!123',
        ])->assertRedirect('/masuk');

        $this->assertGuest();

        // Login lewat /masuk.

        $this->post('/masuk', [
            'email' => 'peserta.web@gmail.com',
            'password' => 'SandiPeserta!123',
        ])->assertRedirect('/akun');

        // Peserta bukan admin: rute /admin tidak boleh membocorkan keberadaannya.
        $this->get('/admin')->assertNotFound();

        // Daftar program saat login -> tertaut ke user_uid dan tampil di /akun.
        $this->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Baru',
            'email' => 'peserta.web@gmail.com',
            'phone' => '081234567899',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertRedirect();

        $registration = Registration::query()->firstOrFail();
        $this->assertSame(2, (int) $batch->fresh()->seats);

        $portalHtml = $this->get('/akun')->assertOk()->getContent();
        $this->assertStringContainsString($registration->reg_code, $portalHtml);
        $this->assertStringContainsString('Batalkan pendaftaran', $portalHtml);

        // Akun lain tidak boleh membatalkan pendaftaran milik peserta ini.
        $other = User::factory()->create();
        // 404 seragam: 403 vs 404 membocorkan keberadaan regCode.
        $this->actingAs($other)
            ->patch('/akun/pendaftaran/'.$registration->reg_code.'/batal')
            ->assertNotFound();

        // Pemilik membatalkan -> status cancelled & kursi kembali ke 3.
        $member = User::query()->where('email', 'peserta.web@gmail.com')->firstOrFail();
        $this->actingAs($member)
            ->patch('/akun/pendaftaran/'.$registration->reg_code.'/batal')
            ->assertRedirect();

        $this->assertSame('cancelled', $registration->fresh()->status);
        $this->assertSame(3, (int) $batch->fresh()->seats);
    }

    public function test_admin_still_redirects_to_admin_panel_on_web_login(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'admin.login@example.com',
            'password' => 'AdminPass!123',
        ]);

        $this->post('/masuk', [
            'email' => $admin->email,
            'password' => 'AdminPass!123',
        ])->assertRedirect('/admin');
    }

    public function test_admin_panel_shows_pending_badges_and_prefills_certificate_from_registration(): void
    {
        $admin = User::factory()->admin()->create();

        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-9001',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => 'Batch 18 (10-14 Nov 2026)',
            'batch_place' => 'Bekasi',
            'full_name' => 'Rizky Pratama',
            'email' => 'rizky@example.com',
            'phone' => '081211122233',
            'affiliation' => 'Umum',
            'total_price' => 3000000,
            'status' => 'pending',
        ]);

        Inquiry::create([
            'id' => 'inq_testbadge01',
            'full_name' => 'Siti Aminah',
            'email' => 'siti@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Mohon info jadwal terdekat.',
            'status' => 'new',
        ]);

        $dashHtml = $this->actingAs($admin)->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('admin-nav__count', $dashHtml);
        $this->assertStringContainsString('Rizky Pratama', $dashHtml);

        $regHtml = $this->actingAs($admin)->get('/admin/pendaftaran')->assertOk()->getContent();
        $this->assertStringContainsString('Terbitkan Sertifikat', $regHtml);

        $certHtml = $this->actingAs($admin)
            ->get('/admin/sertifikat?holder=Rizky+Pratama&scheme=Business+Intelligence+Analyst&unitGroup=J.62DMI00')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('value="Rizky Pratama"', $certHtml);
        $this->assertStringContainsString('Pratinjau Cap SHA-256', $certHtml);
    }

    public function test_admin_can_grant_and_revoke_admin_allowlist_on_inquiries_page(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'root.admin@example.com']);
        $member = User::factory()->create(['email' => 'staf.baru@example.com']);

        $this->actingAs($admin)
            ->post('/admin/akses', [
                'email' => 'staf.baru@example.com',
                'label' => 'Staf Admisi TUK',
                'current_password' => 'password',
            ])
            ->assertRedirect();

        $this->assertSame('admin', $member->fresh()->role);
        $this->assertTrue(Admin::query()->where('email', 'staf.baru@example.com')->exists());

        // Tidak boleh mencabut diri sendiri.
        $this->actingAs($admin)
            ->delete('/admin/akses/'.$admin->uid, ['current_password' => 'password'])
            ->assertSessionHasErrors('admin');

        // Mencabut staf baru -> kembali ke role member.
        $this->actingAs($admin)
            ->delete('/admin/akses/'.$member->uid, [
                'current_password' => 'password',
            ])
            ->assertRedirect();

        $this->assertSame('member', $member->fresh()->role);
        $this->assertFalse(Admin::query()->where('email', 'staf.baru@example.com')->exists());
    }

    public function test_admin_can_only_delete_program_without_registrations(): void
    {
        $admin = User::factory()->admin()->create();

        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-9002',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => 'Batch 18',
            'batch_place' => 'Bekasi',
            'full_name' => 'Test Lock',
            'email' => 'lock@example.com',
            'phone' => '081233344455',
            'affiliation' => 'Umum',
            'total_price' => 3000000,
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->delete('/admin/program/bi-analyst')
            ->assertSessionHasErrors('program');
        $this->assertNotNull(Program::query()->find('bi-analyst'));

        Program::create([
            'id' => 'custom-temp-prog',
            'reg_code' => 'CT',
            'title' => 'Custom Temp Program',
            'scheme' => 'mandiri',
            'scheme_label' => 'Pelatihan Mandiri',
            'scheme_code' => 'SKKNI',
            'cat' => 'data',
            'cat_label' => 'Data & BI',
            'price' => 1000000,
            'fee_uji' => 0,
            'fee_latih' => 1000000,
            'jp' => 24,
            'unit_group' => '',
            'audience' => 'Umum',
            'outcome' => 'Selesai',
            'delivery' => 'Online',
            'requirements_json' => [],
            'units_json' => [],
            'curriculum_json' => [],
            'active' => false,
        ]);

        $this->actingAs($admin)
            ->delete('/admin/program/custom-temp-prog')
            ->assertRedirect();
        $this->assertNull(Program::query()->find('custom-temp-prog'));
    }

    public function test_admin_can_manage_partners_and_sync_to_public_home(): void
    {
        $admin = User::factory()->admin()->create();

        $adminHtml = $this->actingAs($admin)->get('/admin/mitra')->assertOk()->getContent();
        $this->assertStringContainsString('Kelola Mitra Institusi (14)', $adminHtml);
        $this->assertStringContainsString('SMK Jayawisata 2', $adminHtml);

        $this->actingAs($admin)
            ->post('/admin/mitra', [
                'name' => 'SMK Telkom Bekasi',
                'kind' => 'Mitra Industri / Beasiswa',
            ])
            ->assertRedirect();

        $homeHtml = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('15 institusi', $homeHtml);
        $this->assertStringContainsString('SMK Telkom Bekasi', $homeHtml);
        $this->assertStringContainsString('data-monogram="SMKTEL"', $homeHtml);

        $partner = \App\Models\Partner::query()->where('short_code', 'SMKTEL')->firstOrFail();
        $this->actingAs($admin)
            ->delete('/admin/mitra/'.$partner->id)
            ->assertRedirect();

        $this->assertNull(\App\Models\Partner::query()->find($partner->id));
    }

    public function test_partner_logo_svg_rejects_entity_encoded_javascript(): void
    {
        $admin = User::factory()->admin()->create();

        $evil = '<svg xmlns="http://www.w3.org/2000/svg">'
            .'<a href="java&#115;cript:alert(1)"><text>go</text></a></svg>';

        $this->actingAs($admin)
            ->post('/admin/mitra', [
                'name' => 'Mitra SVG Jahat',
                'logoFile' => \Illuminate\Http\UploadedFile::fake()->createWithContent('evil.svg', $evil),
            ])
            ->assertSessionHasErrors(['logoFile']);

        $this->assertNull(\App\Models\Partner::query()->where('name', 'Mitra SVG Jahat')->first());

        // SVG sah (gradien dengan referensi internal) harus tetap diterima —
        // sanitizer tidak boleh terlalu ketat sampai merusak logo normal.
        $good = '<svg xmlns="http://www.w3.org/2000/svg"><defs><linearGradient id="g">'
            .'<stop offset="0"/></linearGradient></defs><rect fill="url(#g)"/></svg>';

        $this->actingAs($admin)
            ->post('/admin/mitra', [
                'name' => 'Mitra SVG Aman',
                'logoFile' => \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.svg', $good),
            ])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(\App\Models\Partner::query()->where('name', 'Mitra SVG Aman')->first());
    }

    public function test_contact_symmetry_and_radial_theme_transition_are_wired(): void
    {
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('contact-form-panel', $home);
        $this->assertStringContainsString('contact-stack__card', $home);
        $this->assertStringContainsString('field--grow', $home);
        // Wave-10: transisi tema kini di public/js/theme.js.
        $this->assertStringContainsString('startViewTransition', (string) file_get_contents(public_path('js/theme.js')));

        $css = file_get_contents(public_path('css/dmi.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('theme-radial-reveal', $css);
        $this->assertStringContainsString('grid-template-rows: repeat(3, minmax(0, 1fr))', $css);
    }

    public function test_contact_form_uses_kirim_label_and_flashes_whatsapp_ping_url(): void
    {
        $kontakHtml = $this->get('/kontak')->assertOk()->getContent();
        $this->assertStringContainsString('<span>Kirim</span>', $kontakHtml);
        $this->assertStringNotContainsString('atau langsung ke WhatsApp', $kontakHtml);

        $contactToken = app(\App\Support\ContactFormToken::class)->issue(now()->subSeconds(5)->getTimestamp());

        $response = $this->from('/kontak')->post('/kontak', [
            '_contact_token' => $contactToken,
            'name' => 'Andi Wijaya',
            'email' => 'andi@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Mohon informasi jadwal uji kompetensi bulan depan.',
        ]);

        $response->assertRedirect(route('kontak').'#formulir-admisi');
        $response->assertSessionHas('wa_ping_auto', true);

        $waUrl = (string) session('wa_ping_url');
        $this->assertStringStartsWith('https://wa.me/6285161781194?text=', $waUrl);
        $this->assertStringContainsString('PESAN%20ADMISI%20WEBSITE', $waUrl);

        $afterHtml = $this->get('/kontak')->assertOk()->getContent();
        $this->assertStringContainsString('Lanjut Kirim Ping ke WhatsApp Admisi', $afterHtml);
        $this->assertStringContainsString('data-wa-auto-ping', $afterHtml);
    }

    public function test_registration_flashes_whatsapp_ping_receipt(): void
    {
        $response = $this->actingAs(\App\Models\User::factory()->create(['email' => 'rina@example.com']))
            ->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Rina Sartika',
            'email' => 'rina@example.com',
            'phone' => '081298765432',
            'affiliation' => 'Umum',
            'consent' => '1',
        ]);

        $response->assertRedirect(route('program', ['program' => 'bi-analyst']));
        $waUrl = (string) session('wa_ping_url');
        $this->assertStringStartsWith('https://wa.me/6285161781194?text=', $waUrl);
        $this->assertStringContainsString('PING%20PENDAFTARAN%20BARU', $waUrl);

        $afterHtml = $this->get('/katalog/bi-analyst')->assertOk()->getContent();
        $this->assertStringContainsString('Kirim Ping Pendaftaran ke WhatsApp Admisi', $afterHtml);
        $this->assertStringContainsString('data-wa-auto-ping', $afterHtml);
    }

    public function test_verify_samples_only_advertise_existing_certificates(): void
    {
        $existing = \App\Models\Certificate::query()->value('cert_id');

        config(['dmi.verify_samples' => [$existing, 'DMI-BNSP-2026-ZZ-9999-DEADBEEF']]);
        $this->app->forgetInstance('dmi.resolved_config');

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-open-verify="'.$existing.'"', $home);
        $this->assertStringNotContainsString('DEADBEEF', $home, 'ID contoh yang tidak ada masih diiklankan.');

        $verif = $this->get('/verifikasi')->assertOk()->getContent();
        $this->assertStringContainsString('cert='.$existing, $verif);
        $this->assertStringNotContainsString('DEADBEEF', $verif);
    }

    public function test_web_cancel_route_only_accepts_patch(): void
    {
        // Tanpa _method=PATCH route tidak cocok: POST/GET harus 405 dan tidak
        // boleh mengubah status apa pun (tidak ada jalur batal "tanpa CSRF").
        $this->post('/akun/pendaftaran/DMI-REG-202612-AD-0001/batal')->assertStatus(405);
        $this->get('/akun/pendaftaran/DMI-REG-202612-AD-0001/batal')->assertStatus(405);
    }
}
