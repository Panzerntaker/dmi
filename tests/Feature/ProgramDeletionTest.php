<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Penghapusan program harus menolak bila masih ada data yang menggantung.
 *
 * `registrations.program_id` tidak ber-FK, jadi DELETE dahulu meninggalkan
 * baris yatim. `certificates.batch_id` nullOnDelete, jadi batch yang dihapus
 * memutus rantai verifikasi sertifikat. Jalur API dan web harus menolak pada
 * kondisi yang sama (App\Services\ProgramDeletionGuard).
 */
class ProgramDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function makeRegistration(string $status, string $programId = 'bi-analyst'): Registration
    {
        $batch = ProgramBatch::query()->where('program_id', $programId)->first();

        return Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-'.strtoupper(substr(md5($status.'-'.$programId), 0, 8)),
            'user_uid' => '',
            'program_id' => $programId,
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $batch?->label ?? '12-13 Des 2026',
            'batch_place' => 'Online',
            'full_name' => 'Pendaftar Uji',
            'email' => strtolower($status).'.hapus@example.com',
            'phone' => '081200000001',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => $status,
        ]);
    }

    private function makeCertificateForProgram(string $programId): Certificate
    {
        $batch = ProgramBatch::query()->where('program_id', $programId)->firstOrFail();

        return Certificate::create([
            'cert_id' => 'DMI-BNSP-2026-BI-9999-TESTCERT',
            'holder' => 'Pemegang Uji',
            'scheme' => 'Business Intelligence Analyst',
            'unit_group' => 'J.620100',
            'issued' => '2026-11-01',
            'issued_label' => '1 November 2026',
            'valid_label' => '1 November 2029',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'MET.000.004921 2022',
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => 'seed-test',
            'batch_id' => $batch->id,
            'batch_label' => $batch->label,
        ]);
    }

    public function test_api_rejects_delete_when_holding_registration_exists(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (Registration::HOLDING_STATUSES as $status) {
            $registration = $this->makeRegistration($status);

            $this->actingAs($admin, 'sanctum')
                ->deleteJson('/api/programs/bi-analyst')
                ->assertStatus(409)
                ->assertJsonPath('message', 'Program tidak dapat dihapus karena masih memiliki data terkait. Nonaktifkan saja atau pindahkan datanya lebih dulu.');

            $this->assertNotNull(Program::query()->find('bi-analyst'), 'Program terhapus walau ada pendaftaran '.$status);
            $this->assertNotNull(ProgramBatch::query()->where('program_id', 'bi-analyst')->first());

            $registration->forceFill(['status' => Registration::STATUS_EXPIRED])->save();
        }
    }

    public function test_api_rejects_delete_when_certificate_points_into_program_batches(): void
    {
        $admin = User::factory()->admin()->create();
        $this->makeCertificateForProgram('bi-analyst');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(409);

        $this->assertNotNull(Program::query()->find('bi-analyst'));
        $this->assertNotNull(
            Certificate::query()->find('DMI-BNSP-2026-BI-9999-TESTCERT')?->batch_id,
            'Sertifikat kehilangan batch walau program ditolak untuk dihapus.'
        );
    }

    public function test_api_deletes_program_when_only_non_holding_rows_remain(): void
    {
        // TODO100 #37 (OPFOR121): kontrak lama mengizinkan hapus walau ada
        // registrasi expired/cancelled, meninggalkan baris yatim
        // (registrations.program_id tanpa FK). Kontrak baru: SEMUA status
        // memblokir; hanya program tanpa registrasi & sertifikat yang boleh
        // terhapus. Diuji lengkap di OrchProgramDeleteNonTerminalTest.
        $admin = User::factory()->admin()->create();
        $this->makeRegistration(Registration::STATUS_CANCELLED);
        $this->makeRegistration(Registration::STATUS_EXPIRED);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(409);

        $this->assertNotNull(Program::query()->find('bi-analyst'));
        $this->assertSame(2, Registration::query()->where('program_id', 'bi-analyst')->count());
    }

    public function test_web_rejects_delete_under_same_conditions(): void
    {
        $admin = User::factory()->admin()->create();
        $this->makeRegistration(Registration::STATUS_PENDING);

        $this->actingAs($admin)
            ->delete('/admin/program/bi-analyst')
            ->assertSessionHasErrors('program');

        $this->assertNotNull(Program::query()->find('bi-analyst'));
    }

    public function test_web_and_api_agree_on_a_program_with_certificate(): void
    {
        $admin = User::factory()->admin()->create();
        $this->makeCertificateForProgram('data-science');

        $this->actingAs($admin)
            ->delete('/admin/program/data-science')
            ->assertSessionHasErrors('program');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/data-science')
            ->assertStatus(409);
    }

    public function test_identity_and_permission_guards_still_apply(): void
    {
        // Tamu: 401 (bukan 409) — penjaga otorisasi berjalan lebih dulu.
        $this->deleteJson('/api/programs/bi-analyst')->assertStatus(401);

        // Member: 404, namespace admin tidak dipetakan.
        $member = User::factory()->create();
        $this->actingAs($member, 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(404);

        $this->assertNotNull(Program::query()->find('bi-analyst'));
    }
}
