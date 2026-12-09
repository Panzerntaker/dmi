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
 * F-01/H1: PUT /api/programs/{id} TIDAK boleh menghapus-lalu-membuat-ulang batch.
 *
 * Delete-all memutus `certificates.batch_id` (FK nullOnDelete), membuat
 * `registrations.batch_label` menunjuk batch yang tidak ada, dan mengosongkan
 * `capacity` sehingga penjaga over-release di SeatQuotaService mati.
 */
class ProgramBatchSyncTest extends TestCase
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

    private function payload(Program $program, array $batches): array
    {
        return [
            'id' => $program->id,
            'regCode' => $program->reg_code,
            'title' => $program->title,
            'scheme' => $program->scheme,
            'schemeLabel' => $program->scheme_label,
            'schemeCode' => $program->scheme_code,
            'cat' => $program->cat,
            'catLabel' => $program->cat_label,
            'price' => (int) $program->price,
            'feeUji' => (int) $program->fee_uji,
            'feeLatih' => (int) $program->fee_latih,
            'jp' => (int) $program->jp,
            'unitGroup' => (string) $program->unit_group,
            'audience' => (string) $program->audience,
            'outcome' => (string) $program->outcome,
            'delivery' => (string) $program->delivery,
            'active' => (bool) $program->active,
            'batches' => $batches,
        ];
    }

    private function firstBatch(string $programId = 'bi-analyst'): ProgramBatch
    {
        return ProgramBatch::query()->where('program_id', $programId)->orderBy('sort_order')->firstOrFail();
    }

    public function test_update_keeps_batch_id_so_certificate_keeps_its_link(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->firstBatch();

        $certificate = Certificate::create([
            'cert_id' => 'DMI-BNSP-2026-BI-7777-SYNCTEST',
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

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, [[
                'id' => $batch->id,
                'label' => $batch->label,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => 4,
            ]]))
            ->assertOk();

        $this->assertSame(
            $batch->id,
            ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->value('id'),
            'Batch dibuat ulang: id berubah sehingga sertifikat kehilangan tautannya.'
        );
        $this->assertSame($batch->id, $certificate->fresh()->batch_id);
    }

    public function test_update_without_id_matches_by_label_and_keeps_the_row(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->firstBatch();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, [[
                'label' => $batch->label,
                'mode' => $batch->mode,
                'place' => 'Ruang Baru',
                'seats' => 2,
            ]]))
            ->assertOk();

        $fresh = $this->firstBatch();
        $this->assertSame($batch->id, $fresh->id);
        $this->assertSame('Ruang Baru', $fresh->place);
        $this->assertSame(2, $fresh->seats);
    }

    public function test_capacity_is_filled_so_over_release_is_guarded(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->firstBatch();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, [[
                'id' => $batch->id,
                'label' => $batch->label,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => 5,
            ]]))
            ->assertOk();

        $fresh = $this->firstBatch();
        $this->assertGreaterThan(0, $fresh->capacity, 'capacity tetap 0: penjaga over-release mati.');
        $this->assertGreaterThanOrEqual($fresh->seats, $fresh->capacity);
    }

    public function test_capacity_never_drops_below_seats_held_by_active_registrations(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->firstBatch();

        Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-HOLDONLY',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Aktif',
            'email' => 'aktif.sync@example.com',
            'phone' => '081200000010',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_CONFIRMED,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, [[
                'id' => $batch->id,
                'label' => $batch->label,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => 0,
                'capacity' => 1,
            ]]))
            ->assertOk();

        $fresh = $this->firstBatch();
        $this->assertGreaterThanOrEqual(1, $fresh->capacity, 'capacity lebih kecil dari kursi yang dipegang pendaftar aktif.');
    }

    public function test_deleting_a_batch_that_still_holds_seats_is_refused(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->firstBatch();

        Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-BATCHKEEP',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Kursi',
            'email' => 'kursi.keep@example.com',
            'phone' => '081200000011',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
        ]);

        // Payload tanpa batch itu = permintaan menghapusnya.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, []))
            ->assertStatus(422)
            ->assertJsonValidationErrors('batches');

        $this->assertNotNull(ProgramBatch::query()->find($batch->id), 'Batch terhapus padahal masih memegang kursi.');
    }

    public function test_deleting_a_batch_referenced_by_a_certificate_is_refused(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->firstBatch();

        $certificate = Certificate::create([
            'cert_id' => 'DMI-BNSP-2026-BI-8888-KEEPIT',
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

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, []))
            ->assertStatus(422);

        $this->assertNotNull($certificate->fresh()->batch_id, 'Sertifikat kehilangan batch_id.');
    }

    public function test_removing_an_empty_batch_still_works(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $keep = $this->firstBatch();
        $extra = ProgramBatch::create([
            'program_id' => 'bi-analyst',
            'label' => 'Batch Kosong 2027',
            'mode' => 'offline',
            'place' => 'Lab TUK',
            'seats' => 3,
            'capacity' => 3,
            'sort_order' => 5,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, [[
                'id' => $keep->id,
                'label' => $keep->label,
                'mode' => $keep->mode,
                'place' => $keep->place,
                'seats' => (int) $keep->seats,
            ]]))
            ->assertOk();

        $this->assertNull(ProgramBatch::query()->find($extra->id));
        $this->assertNotNull(ProgramBatch::query()->find($keep->id));
    }

    public function test_partial_update_without_batches_keeps_every_batch(): void
    {
        $admin = $this->admin();
        $before = ProgramBatch::query()->where('program_id', 'bi-analyst')->count();

        $payload = $this->payload(Program::query()->findOrFail('bi-analyst'), []);
        unset($payload['batches']);
        $payload['title'] = 'Business Intelligence Analyst (diubah)';

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $payload)
            ->assertOk();

        $this->assertSame($before, ProgramBatch::query()->where('program_id', 'bi-analyst')->count());
    }
}
