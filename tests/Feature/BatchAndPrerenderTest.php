<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Partner;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use App\Services\BatchScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BatchAndPrerenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        // TODO100 #86 (wave-11): disk fake untuk upload logo.
        \Illuminate\Support\Facades\Storage::fake('public');
    }

    public function test_site_layouts_include_speculation_rules_and_fallback_prefetch(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        // CSP nonce wajib ada pada script inline (tanpa 'unsafe-inline').
        $this->assertMatchesRegularExpression('/<script type="speculationrules" nonce="[^"]+">/', $html);
        $this->assertStringContainsString('"prerender"', $html);
        $this->assertStringContainsString('"eagerness": "moderate"', $html);
        $this->assertStringContainsString('"/admin*"', $html);
        $this->assertStringContainsString('"/keluar*"', $html);
        // Wave-10: fallback prefetch JS diekstrak ke public/js/site.js.
        $this->assertStringContainsString("HTMLScriptElement.supports('speculationrules')", (string) file_get_contents(public_path('js/site.js')));

        $catalogHtml = $this->get('/katalog')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<script type="speculationrules" nonce="[^"]+">/', $catalogHtml);
    }

    public function test_public_catalog_cache_flushes_on_seat_claim(): void
    {
        Cache::flush();

        $this->get('/')->assertOk();
        $this->assertTrue(Cache::has(Program::CACHE_PROGRAMS_KEY));
        $this->assertTrue(Cache::has(Program::CACHE_CATEGORIES_KEY));

        // Klaim kursi lewat POST /daftar wajib menghapus cache katalog agar sisa kuota segar.
        $this->actingAs(\App\Models\User::factory()->create(['email' => 'cacheflush@example.com']))
            ->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Cache Flush Tester',
            'email' => 'cacheflush@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertRedirect();

        $this->assertFalse(Cache::has(Program::CACHE_PROGRAMS_KEY));
    }

    /**
     * Halaman publik TIDAK boleh memuat ID sertifikat asli.
     *
     * Dulu /verifikasi menampilkan tiga ID terbaru dari registry sebagai tombol
     * contoh — artinya setiap pengunjung menerima tiga ID valid gratis, plus
     * info siapa yang baru disertifikasi. Sekarang daftar contoh kosong secara
     * default dan hanya bisa diisi eksplisit lewat VERIFY_SAMPLES.
     */
    public function test_public_verification_page_does_not_leak_real_certificate_ids(): void
    {
        $seeded = Certificate::query()->pluck('cert_id')->all();
        $this->assertNotEmpty($seeded, 'Seed sertifikat tidak ada; tes ini butuh data nyata.');

        $html = $this->get('/verifikasi')->assertOk()->getContent();

        foreach ($seeded as $realId) {
            $this->assertStringNotContainsString(
                $realId,
                $html,
                "ID sertifikat asli {$realId} dipublikasikan di halaman verifikasi."
            );
        }

        // Tombol contoh muncul hanya bila daftar diisi eksplisit DENGAN ID yang
        // benar-benar ada (ID karangan disaring agar tidak menampilkan 404).
        $seededId = \App\Models\Certificate::query()->value('cert_id');
        config(['dmi.verify_samples' => [$seededId]]);
        $withSamples = $this->get('/verifikasi')->assertOk()->getContent();
        $this->assertStringContainsString('sample-ids', $withSamples);
    }

    public function test_batch_schedule_service_parses_ranges_phases_and_groups(): void
    {
        /** @var BatchScheduleService $svc */
        $svc = app(BatchScheduleService::class);

        $split = $svc->splitBatchLabel('Batch 1 · 14-15 Nov 2026');
        $this->assertSame('Batch 1', $split['batchName']);
        $this->assertSame('14-15 Nov 2026', $split['dateRange']);

        $this->assertSame(
            ['startDate' => '2026-11-14', 'endDate' => '2026-11-15'],
            $svc->parseBatchLabelDates('Batch 1 · 14-15 Nov 2026')
        );
        $this->assertSame(
            ['startDate' => '2026-11-28', 'endDate' => '2026-12-02'],
            $svc->parseBatchLabelDates('28 Nov - 2 Des 2026')
        );
        $this->assertSame(
            ['startDate' => '2026-12-30', 'endDate' => '2027-01-02'],
            $svc->parseBatchLabelDates('Batch 3 · 30 Des - 2 Jan 2027')
        );
        $this->assertSame(
            ['startDate' => '2026-08-17', 'endDate' => '2026-08-17'],
            $svc->parseBatchLabelDates('17 Agustus 2026')
        );

        $this->assertSame('ongoing', $svc->classifyBatchPhase(['startDate' => '2026-11-28', 'endDate' => '2026-11-30'], '2026-11-29'));
        $this->assertSame('upcoming', $svc->classifyBatchPhase(['startDate' => '2026-12-05', 'endDate' => '2026-12-06'], '2026-11-29'));
        $this->assertSame('past', $svc->classifyBatchPhase(['startDate' => '2026-11-01', 'endDate' => '2026-11-10'], '2026-11-29'));
    }

    public function test_admin_queue_detects_overdue_and_reschedules_with_atomic_seat_swap(): void
    {
        $admin = User::factory()->admin()->create();
        ProgramBatch::query()->where('program_id', 'bi-analyst')->delete();

        $oldBatch = ProgramBatch::create([
            'program_id' => 'bi-analyst',
            'label' => 'Batch 1 · 10-11 Nov 2020',
            'start_date' => '2020-11-10',
            'end_date' => '2020-11-11',
            'mode' => 'Tatap Muka',
            'place' => 'Lab TUK Bantargebang',
            'seats' => 5,
            'sort_order' => 0,
        ]);

        $nextBatch = ProgramBatch::create([
            'program_id' => 'bi-analyst',
            'label' => 'Batch 2 · 14-15 Des 2099',
            'start_date' => '2099-12-14',
            'end_date' => '2099-12-15',
            'mode' => 'Tatap Muka',
            'place' => 'Lab TUK Bekasi Barat',
            'seats' => 3,
            'sort_order' => 1,
        ]);

        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-0101',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $oldBatch->label,
            'batch_place' => $oldBatch->place,
            'batch_start_date' => $oldBatch->start_date,
            'batch_end_date' => $oldBatch->end_date,
            'full_name' => 'Peserta Overdue',
            'email' => 'overdue@example.com',
            'phone' => '081212121212',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
            'admin_note' => 'Menunggu transfer',
        ]);

        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-0102',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $nextBatch->label,
            'batch_place' => $nextBatch->place,
            'batch_start_date' => $nextBatch->start_date,
            'batch_end_date' => $nextBatch->end_date,
            'full_name' => 'Peserta Sudah Lunas',
            'email' => 'lunas@example.com',
            'phone' => '081313131313',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PAID,
            'admin_note' => '',
        ]);

        $queueHtml = $this->actingAs($admin)->get('/admin/pendaftaran')->assertOk()->getContent();
        $this->assertStringContainsString('overdue-intake-banner', $queueHtml);
        $this->assertStringContainsString('DMI-REG-202611-BI-0101', $queueHtml);
        $this->assertStringContainsString('reschedule-btn-DMI-REG-202611-BI-0101', $queueHtml);
        // Peserta paid tidak muncul di Antrean Pendaftaran.
        $this->assertStringNotContainsString('admin-reg-row-DMI-REG-202611-BI-0102', $queueHtml);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/DMI-REG-202611-BI-0101/reschedule')
            ->assertRedirect();

        $moved = Registration::query()->findOrFail('DMI-REG-202611-BI-0101');
        $this->assertSame($nextBatch->label, $moved->batch_label);
        $this->assertSame($nextBatch->place, $moved->batch_place);
        $this->assertSame('2099-12-14', $moved->batch_start_date);
        $this->assertSame('2099-12-15', $moved->batch_end_date);
        $this->assertStringContainsString('Reschedule dari Batch 1 · 10-11 Nov 2020 ke Batch 2 · 14-15 Des 2099', $moved->admin_note);
        $this->assertSame(6, (int) $oldBatch->fresh()->seats);
        $this->assertSame(2, (int) $nextBatch->fresh()->seats);
    }

    public function test_admin_enrolled_groups_batches_exports_csv_and_returns_to_queue(): void
    {
        $admin = User::factory()->admin()->create();
        $today = now('Asia/Jakarta')->toDateString();

        Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-0201',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => 'Batch Live · 14-15 Des 2099',
            'batch_place' => 'Lab TUK Utama',
            'batch_start_date' => $today,
            'batch_end_date' => $today,
            'full_name' => 'Hans Enrolled',
            'email' => 'hans.enrolled@example.com',
            'phone' => '081414141414',
            'affiliation' => 'Perusahaan',
            'total_price' => 575000,
            'status' => Registration::STATUS_PAID,
            'admin_note' => 'Siap uji',
        ]);

        Certificate::create([
            'cert_id' => 'DMI-BNSP-2026-BI-0888',
            'holder' => 'Hans Enrolled',
            'scheme' => 'Business Intelligence Analyst',
            'unit_group' => 'J.620100',
            'issued' => '2026-11-28',
            'issued_label' => '28 November 2026',
            'valid_label' => '28 November 2029',
            'assessor' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
            'reg_bnsp' => 'MET.000.004921 2022',
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => 'test',
        ]);

        $html = $this->actingAs($admin)->get('/admin/enrolled')->assertOk()->getContent();
        $this->assertStringContainsString('enrolled-batch-card-bi-analyst-ongoing', $html);
        $this->assertStringContainsString('Sedang Berlangsung', $html);
        $this->assertStringContainsString('Sertifikat Terbit', $html);
        $this->assertStringContainsString('Terbitkan Ulang', $html);

        $pastHtml = $this->actingAs($admin)->get('/admin/enrolled?phase=past')->assertOk()->getContent();
        $this->assertStringNotContainsString('DMI-REG-202611-BI-0201', $pastHtml);

        $csv = $this->actingAs($admin)
            ->get('/admin/pendaftaran/ekspor?scope=enrolled&batchKey='.urlencode('bi-analyst__batch live · 14-15 des 2099'))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Hans Enrolled', $csv);

        // Kembalikan ke antrean -> status confirmed, hilang dari /admin/enrolled.
        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/DMI-REG-202611-BI-0201', [
                'status' => Registration::STATUS_CONFIRMED,
                'admin_note' => 'Konfirmasi ulang',
            ])
            ->assertRedirect();

        $afterHtml = $this->actingAs($admin)->get('/admin/enrolled')->assertOk()->getContent();
        $this->assertStringNotContainsString('DMI-REG-202611-BI-0201', $afterHtml);
    }

    public function test_admin_can_upload_and_cleanup_partner_logo_and_rejects_unsafe_svg(): void
    {
        $admin = User::factory()->admin()->create();
        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aW1sAAAAASUVORK5CYII=');
        $file = UploadedFile::fake()->createWithContent('logo-telkom.png', $pngBinary);

        $this->actingAs($admin)
            ->post('/admin/mitra', [
                'name' => 'SMK Uji Logo',
                'shortCode' => 'UJILOGO',
                'kind' => 'Kolaborasi Uji Kompetensi',
                'logoFile' => $file,
            ])
            ->assertRedirect();

        $partner = Partner::query()->where('short_code', 'UJILOGO')->firstOrFail();
        $this->assertNotNull($partner->logo_url);
        $this->assertStringStartsWith('/storage/partners/', $partner->logo_url);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists('partners/'.basename($partner->logo_url));

        // Tolak SVG yang mengandung script XSS.
        $evilSvgDataUrl = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->actingAs($admin)
            ->post('/admin/mitra', [
                'name' => 'SMK Unsafe SVG',
                'logoUrl' => $evilSvgDataUrl,
            ])
            ->assertSessionHasErrors('logoUrl');

        // Hapus mitra harus ikut menghapus file fisik dari storage/app/public/partners/.
        $this->actingAs($admin)
            ->delete('/admin/mitra/'.$partner->id)
            ->assertRedirect();

        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing('partners/'.basename($partner->logo_url));
    }
}
