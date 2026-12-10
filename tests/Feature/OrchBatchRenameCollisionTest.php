<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresi tabrakan label batch (W54-01/W54-02/W54-03).
 *
 * Dua batch berlabel sama membuat semua pencarian lewat (program_id,label)
 * — SeatQuotaService, BatchScheduleService — memilih baris arbitrer lewat
 * `first()`. Karena itu:
 *  - API `syncBatches()` menolak 422 bila label hasil rename (atau batch
 *    baru) bertabrakan dengan batch lain, DAN tidak ada mutasi parsial:
 *    label batch maupun `registrations.batch_label` tidak berubah.
 *  - Web admin update program 'full' menolak rename tabrakan DAN title
 *    program ikut tidak berubah (cek tabrakan sebelum save di dalam
 *    transaksi). Ini membedakan fix dari perilaku lama yang menyimpan
 *    title terlebih dahulu lalu melempar 422.
 *
 * Test rename-sukses dan penolakan tabrakan versi panel dasar sudah ada di
 * BatchRenameMigrationTest; file ini mengunci aspek yang belum ter-cover:
 * status 422 API + tidak berubahnya DB, dan rollback title di web.
 */
class OrchBatchRenameCollisionTest extends TestCase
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

    /** @return ProgramBatch[] */
    private function batches(): array
    {
        return ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->orderBy('sort_order')
            ->get()
            ->all();
    }

    private function registrationFor(ProgramBatch $batch, string $regCode): Registration
    {
        return Registration::create([
            'reg_code' => $regCode,
            'user_uid' => '',
            'program_id' => $batch->program_id,
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Tabrakan',
            'email' => 'tabrakan@example.com',
            'phone' => '081200000088',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
        ]);
    }

    private function apiPayload(Program $program, array $batches, string $title): array
    {
        return [
            'id' => $program->id,
            'regCode' => $program->reg_code,
            'title' => $title,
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

    private function batchRow(ProgramBatch $batch, ?string $label = null): array
    {
        return [
            'id' => $batch->id,
            'label' => $label ?? $batch->label,
            'mode' => $batch->mode,
            'place' => $batch->place,
            'seats' => (int) $batch->seats,
        ];
    }

    public function test_api_rename_to_another_batch_label_returns_422_and_leaves_db_unchanged(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        [$first, $second] = $this->batches();
        $registration = $this->registrationFor($first, 'DMI-REG-202612-BI-COLLAPI1');
        $titleBefore = $program->title;

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->apiPayload($program, [
                $this->batchRow($first, $second->label),
                $this->batchRow($second),
            ], 'Judul Tidak Boleh Tersimpan'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('batches.0.label');

        // Tidak ada mutasi parsial: label, pendaftaran, dan title utuh.
        $this->assertSame($first->label, $first->fresh()->label);
        $this->assertSame($second->label, $second->fresh()->label);
        $this->assertSame($first->label, $registration->fresh()->batch_label);
        $this->assertSame($titleBefore, $program->fresh()->title);
    }

    public function test_api_new_batch_with_duplicate_label_returns_422_and_leaves_db_unchanged(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        [$first, $second] = $this->batches();
        $registration = $this->registrationFor($first, 'DMI-REG-202612-BI-COLLAPI2');
        $countBefore = ProgramBatch::query()->where('program_id', 'bi-analyst')->count();

        // Batch pertama dipertahankan dengan label aslinya; baris kedua adalah
        // batch BARU (tanpa id, label baru) dan baris ketiga meniru labelnya.
        // Baris ketiga tanpa id akan di-resolve per label ke baris yang baru
        // dibuat pada iterasi pertama dari payload ini — bukan ke batch lama.
        // Tanpa cek keepIds di cabang create, unique index (program_id,label)
        // akan melempar SQLSTATE — bukan 422 yang bisa dibaca klien.
        $newLabel = 'Batch Baru Tabrakan 2027';

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->apiPayload($program, [
                $this->batchRow($first),
                $this->batchRow($second),
                [
                    'label' => $newLabel,
                    'mode' => 'offline',
                    'place' => 'Ruang Baru',
                    'seats' => 5,
                ],
                [
                    'label' => $newLabel,
                    'mode' => 'offline',
                    'place' => 'Ruang Duplikat',
                    'seats' => 5,
                ],
            ], $program->title))
            ->assertStatus(422);

        $this->assertSame($countBefore, ProgramBatch::query()->where('program_id', 'bi-analyst')->count());
        $this->assertSame($first->label, $registration->fresh()->batch_label);
        $this->assertNotNull($second->fresh(), 'Batch kedua ikut terhapus oleh payload yang gagal.');
    }

    public function test_web_rename_collision_rolls_back_program_title(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        [$first, $second] = $this->batches();
        $registration = $this->registrationFor($first, 'DMI-REG-202612-BI-COLLWEB1');

        $this->actingAs($admin)
            ->patch('/admin/program/bi-analyst', [
                'full' => '1',
                'title' => 'Judul Harus Ikut Rollback',
                'reg_code' => $program->reg_code,
                'scheme' => $program->scheme,
                'cat' => $program->cat,
                'price' => (int) $program->price,
                'fee_uji' => (int) $program->fee_uji,
                'fee_latih' => (int) $program->fee_latih,
                'jp' => (int) $program->jp,
                'unit_group' => (string) $program->unit_group,
                'audience' => (string) $program->audience,
                'outcome' => (string) $program->outcome,
                'delivery' => (string) $program->delivery,
                'active' => '1',
                'batch_label' => $second->label,
                'batch_place' => $first->place,
                'batch_seats' => (int) $first->seats,
            ])
            ->assertSessionHasErrors('batch_label');

        // Bukti tidak ada mutasi parsial: title lama bertahan, label batch
        // dan pendaftaran tidak bergeser.
        $this->assertSame($program->title, $program->fresh()->title);
        $this->assertSame($first->label, $first->fresh()->label);
        $this->assertSame($first->label, $registration->fresh()->batch_label);
    }
}
