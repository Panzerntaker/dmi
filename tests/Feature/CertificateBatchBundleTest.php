<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use ZipArchive;

class CertificateBatchBundleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_issuing_certificate_links_batch_registration_and_template_snapshot(): void
    {
        $admin = User::factory()->admin()->create();
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->firstOrFail();

        $registration = Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-7001',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Rizky Hidayat',
            'email' => 'rizky@example.com',
            'phone' => '081233344455',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PAID,
            'admin_note' => '',
        ]);

        // Pre-fill dari Peserta Enrolled meneruskan regCode + batchLabel + batchId otomatis.
        $prefillHtml = $this->actingAs($admin)
            ->get('/admin/sertifikat?regCode='.$registration->reg_code)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('DMI-REG-202612-BI-7001', $prefillHtml);
        $this->assertStringContainsString('Rizky Hidayat', $prefillHtml);

        $this->actingAs($admin)->post('/admin/sertifikat', [
            'certId' => 'DMI-BNSP-2026-BI-7001',
            'holder' => 'Rizky Hidayat',
            'scheme' => 'Business Intelligence Analyst',
            'unitGroup' => 'J.620100',
            'issued' => '2026-12-05',
            'assessor' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
            'regBnsp' => 'MET.000.004921 2022',
            'batchId' => $batch->id,
            'registrationCode' => $registration->reg_code,
        ])->assertRedirect();

        $cert = Certificate::query()->findOrFail('DMI-BNSP-2026-BI-7001');
        $originalLabel = $batch->label;
        $this->assertSame($batch->id, $cert->batch_id);
        $this->assertSame($originalLabel, $cert->batch_label);
        $this->assertSame('DMI-REG-202612-BI-7001', $cert->registration_code);
        $this->assertSame(Certificate::CURRENT_TEMPLATE_VERSION, $cert->template_version);

        // Jika batch di-rename di masa depan, snapshot batch_label pada arsip sertifikat tetap utuh.
        $batch->label = 'Batch 99 · Jadwal Baru';
        $batch->save();
        $cert->refresh();
        $this->assertSame($originalLabel, $cert->batch_label);

        // Sertifikat lama tanpa batch/template menampilkan "—" pada UI publik & admin.
        $legacyHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('Gelombang / Batch', $legacyHtml);
        $this->assertStringContainsString('Versi Template', $legacyHtml);
        $this->assertStringContainsString('—', $legacyHtml);

        // API publik menyertakan batchLabel/templateVersion tapi menyembunyikan registrationCode & batchId.
        $this->post('/keluar');
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/certificates/DMI-BNSP-2026-BI-7001')
            ->assertOk()
            ->assertJsonPath('batchLabel', $originalLabel)
            ->assertJsonPath('templateVersion', Certificate::CURRENT_TEMPLATE_VERSION)
            ->assertJsonMissingPath('registrationCode')
            ->assertJsonMissingPath('batchId');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/certificates/DMI-BNSP-2026-BI-7001')
            ->assertOk()
            ->assertJsonPath('registrationCode', 'DMI-REG-202612-BI-7001')
            ->assertJsonPath('batchId', $batch->id);

        // API POST juga mendukung tautan batchId + registrationCode opsional.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/certificates', [
                'certId' => 'DMI-BNSP-2026-BI-7002',
                'holder' => 'Dina Marlina',
                'scheme' => 'Business Intelligence Analyst',
                'unitGroup' => 'J.620100',
                'issued' => '2026-12-05',
                'assessor' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
                'regBnsp' => 'MET.000.004921 2022',
                'batchId' => $batch->id,
                'registrationCode' => $registration->reg_code,
            ])
            ->assertCreated()
            ->assertJsonPath('batchId', $batch->id)
            ->assertJsonPath('batchLabel', 'Batch 99 · Jadwal Baru')
            ->assertJsonPath('registrationCode', 'DMI-REG-202612-BI-7001')
            ->assertJsonPath('templateVersion', Certificate::CURRENT_TEMPLATE_VERSION);

        // Halaman Peserta Enrolled menandai Sertifikat Terbit & membawa regCode pada tautan terbitkan.
        $enrolledHtml = $this->actingAs($admin)->get('/admin/enrolled?phase=all')->assertOk()->getContent();
        $this->assertStringContainsString('regCode=DMI-REG-202612-BI-7001', $enrolledHtml);
        $this->assertStringContainsString('Sertifikat Terbit', $enrolledHtml);
    }

    public function test_admin_can_filter_certificates_and_export_private_zip_bundle_with_audit_log(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();
        $batch = ProgramBatch::query()->where('program_id', 'data-science')->firstOrFail();

        Certificate::create([
            'cert_id' => 'DMI-BNSP-2026-DS-8801',
            'holder' => '=FORMULA_TEST',
            'scheme' => 'Data Science Specialist',
            'unit_group' => 'J.620200',
            'issued' => '2026-12-05',
            'issued_label' => '5 Desember 2026',
            'valid_label' => '5 Desember 2029',
            'assessor' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
            'reg_bnsp' => 'MET.000.004921 2022',
            'tuk' => Certificate::DEFAULT_TUK,
            'lsp' => Certificate::DEFAULT_LSP,
            'batch_id' => $batch->id,
            'batch_label' => $batch->label,
            'registration_code' => 'DMI-REG-202612-DS-8801',
            'template_version' => Certificate::CURRENT_TEMPLATE_VERSION,
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => $admin->uid,
        ]);

        // Filter per batch hanya menampilkan sertifikat pada batch terkait.
        $filteredHtml = $this->actingAs($admin)
            ->get('/admin/sertifikat?batch=batch:'.$batch->id)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('DMI-BNSP-2026-DS-8801', $filteredHtml);
        $this->assertStringNotContainsString('DMI-BNSP-2026-BI-0042-7QX9K2MA', $filteredHtml);

        // Non-admin tidak dapat mengunduh bundle privat.
        $member = User::factory()->create();
        $this->actingAs($member)
            ->get('/admin/sertifikat/ekspor-bundle?batch=batch:'.$batch->id)
            ->assertNotFound();

        $response = $this->actingAs($admin)
            ->get('/admin/sertifikat/ekspor-bundle?batch=batch:'.$batch->id);
        $response->assertOk();
        $this->assertStringContainsString('application/zip', (string) $response->headers->get('Content-Type'));

        $zipPath = $response->baseResponse->getFile()->getPathname();
        $this->assertStringContainsString(
            str_replace(['/', '\\'], DIRECTORY_SEPARATOR, storage_path('app/private/exports')),
            str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $zipPath)
        );
        $this->assertStringNotContainsString(
            str_replace(['/', '\\'], DIRECTORY_SEPARATOR, public_path()),
            str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $zipPath)
        );

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);

        $manifestJson = (string) $zip->getFromName('manifest.json');
        $csvBody = (string) $zip->getFromName('data.csv');
        $readme = (string) $zip->getFromName('README.txt');
        $zip->close();
        File::delete($zipPath);

        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $manifest['count']);
        $this->assertSame('DMI-BNSP-2026-DS-8801', $manifest['certificates'][0]['certId']);
        $this->assertSame($batch->label, $manifest['certificates'][0]['batchLabel']);
        $this->assertSame('DMI-REG-202612-DS-8801', $manifest['certificates'][0]['registrationCode']);
        $this->assertSame(Certificate::CURRENT_TEMPLATE_VERSION, $manifest['certificates'][0]['templateVersion']);

        $expectedDigest = app(VerificationSecurityService::class)->certificateDigestHex(
            Certificate::query()->findOrFail('DMI-BNSP-2026-DS-8801')
        );
        $this->assertSame($expectedDigest, $manifest['certificates'][0]['digest']);
        $this->assertStringContainsString('HMAC-SHA256', (string) ($manifest['canonicalDigestFormula'] ?? ''));
        $this->assertStringContainsString('v2|CERT_ID_UPPER|HOLDER|SCHEME|UNIT_GROUP|ISSUED_YYYY_MM_DD|VALID_LABEL|REG_BNSP|STATUS', (string) ($manifest['canonicalDigestFormula'] ?? ''));

        // CSV memiliki BOM UTF-8 dan sanitasi formula injection.
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvBody);
        $this->assertStringContainsString("'=FORMULA_TEST", $csvBody);
        $this->assertStringContainsString('HMAC-SHA256', $readme);
        $this->assertStringContainsString('v2|CERT_ID(HURUF BESAR)|HOLDER|SCHEME|UNIT_GROUP|ISSUED_YYYY_MM_DD|VALID_LABEL|REG_BNSP|STATUS', $readme);
        $this->assertStringNotContainsString('CERT_ID|HOLDER|SCHEME|UNIT_GROUP|ISSUED_YYYY_MM_DD|REG_BNSP', $readme);

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'certificate.exported'
                && ($context['count'] ?? null) === 1
                && ($context['uid'] ?? null) === $admin->uid);
    }

    public function test_registration_export_emits_audit_log(): void
    {
        Log::spy();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get('/admin/pendaftaran/ekspor')
            ->assertOk();

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'registration.exported'
                && ($context['uid'] ?? null) === $admin->uid);
    }
}
