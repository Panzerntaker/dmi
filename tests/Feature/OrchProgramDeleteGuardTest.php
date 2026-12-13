<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ORCH-0652 / batch B — DELETE program harus menolak (409) bila masih ada
 * registrasi yang memegang kursi atau sertifikat pada batch program itu.
 *
 * `registrations.program_id` tidak punya FK, `program_batches` cascadeOnDelete,
 * dan `certificates.batch_id` nullOnDelete — tanpa guard, hapus program
 * meninggalkan registrasi yatim dan memutus tautan batch sertifikat tanpa
 * peringatan.
 *
 * Ekspektasi: FAIL di 75d7ec7 (destroy langsung 204), PASS setelah fix 7269.
 */
class OrchProgramDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function firstBatch(string $programId = 'bi-analyst'): ProgramBatch
    {
        return ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->firstOrFail();
    }

    private function holdingRegistration(string $programId = 'bi-analyst'): Registration
    {
        $batch = $this->firstBatch($programId);

        $this->actingAs(\App\Models\User::factory()->create(['email' => 'kursi.tertahan@example.com']), 'sanctum')
            ->postJson('/api/registrations', [
            'programId' => $programId,
            'batchIndex' => 0,
            'name' => 'Peserta Memegang Kursi',
            'email' => 'kursi.tertahan@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertCreated();

        $registration = Registration::query()->where('program_id', $programId)->firstOrFail();
        $this->assertSame('pending', $registration->status);

        return $registration;
    }

    public function test_delete_is_refused_while_a_registration_holds_a_seat(): void
    {
        $registration = $this->holdingRegistration();

        $this->actingAs($this->admin(), 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(409);

        $this->assertDatabaseHas('programs', ['id' => 'bi-analyst']);
        $this->assertDatabaseHas('registrations', [
            'reg_code' => $registration->reg_code,
            'status' => 'pending',
        ]);
    }

    public function test_delete_is_refused_while_a_certificate_points_at_the_batch(): void
    {
        $batch = $this->firstBatch();

        Certificate::query()->create([
            'cert_id' => 'DMI-BNSP-2026-BI-9001-GUARD1',
            'holder' => 'Pemegang Sertifikat',
            'scheme' => 'Business Intelligence Analyst',
            'unit_group' => 'J.620100',
            'issued' => now()->toDateString(),
            'issued_label' => 'Hari ini',
            'valid_label' => 'Tiga tahun',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'MET.000.000001 2026',
            'tuk' => 'PT Dharma Masagi Indonesia',
            'lsp' => 'LSP Media Informatika (BNSP-LSP-2121-ID)',
            'batch_id' => $batch->id,
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => 'seed-dmi',
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(409);

        $this->assertDatabaseHas('programs', ['id' => 'bi-analyst']);
        $this->assertDatabaseHas('certificates', [
            'cert_id' => 'DMI-BNSP-2026-BI-9001-GUARD1',
            'batch_id' => $batch->id,
        ]);
    }

    public function test_delete_of_a_program_without_registrations_or_certificates_still_works(): void
    {
        $program = Program::query()->create([
            'id' => 'program-baru',
            'reg_code' => 'PB',
            'title' => 'Program Baru',
            'scheme' => 'mandiri',
            'scheme_label' => 'Mandiri',
            'scheme_code' => 'MD',
            'cat' => 'bisnis',
            'cat_label' => 'Bisnis',
            'price' => 100000,
            'fee_uji' => 0,
            'fee_latih' => 0,
            'jp' => 8,
            'unit_group' => '',
            'audience' => 'Umum',
            'outcome' => 'Lulus',
            'delivery' => 'Tatap muka',
            'requirements_json' => [],
            'units_json' => [],
            'curriculum_json' => [],
            'active' => true,
        ]);

        ProgramBatch::query()->create([
            'program_id' => $program->id,
            'label' => 'Batch Satu',
            'start_date' => now()->addDays(14)->toDateString(),
            'end_date' => now()->addDays(16)->toDateString(),
            'mode' => 'Tatap muka',
            'place' => 'Kantor',
            'seats' => 5,
            'capacity' => 5,
            'sort_order' => 0,
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->deleteJson('/api/programs/'.$program->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('programs', ['id' => $program->id]);
        $this->assertSame(0, DB::table('program_batches')->where('program_id', $program->id)->count());
    }

    public function test_web_admin_delete_keeps_a_program_with_a_holding_registration(): void
    {
        $this->holdingRegistration();

        $this->actingAs($this->admin())
            ->delete('/admin/program/bi-analyst')
            ->assertRedirect();

        $this->assertDatabaseHas('programs', ['id' => 'bi-analyst']);
        $this->assertDatabaseCount('registrations', 1);
    }
}
