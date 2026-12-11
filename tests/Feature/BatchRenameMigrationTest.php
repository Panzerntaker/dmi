<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * NEW-01 / W3A9-WEBPANEL-RENAME-ORPHAN: mengganti label batch harus ikut
 * memindahkan `registrations.batch_label`.
 *
 * Akuntansi kursi mencari batch lewat (program_id, label). Label lama yang
 * ditinggalkan membuat `SeatQuotaService::releaseSeats()` tidak menemukan batch
 * lalu RETURN SENYAP: pembatalan tidak mengembalikan kursi, dan kuota menyusut
 * permanen tanpa error apa pun.
 */
class BatchRenameMigrationTest extends TestCase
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

    private function batch(string $programId = 'bi-analyst'): ProgramBatch
    {
        return ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->firstOrFail();
    }

    private function registration(ProgramBatch $batch, int $seatsTaken = 1): Registration
    {
        // wave-14 Lane7: MAX(a,b) skalar hanya SQLite; MariaDB/MySQL = GREATEST.
        $fn = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';
        ProgramBatch::query()->whereKey($batch->getKey())
            ->update(['seats' => \Illuminate\Support\Facades\DB::raw("{$fn}(seats - {$seatsTaken}, 0)")]);

        return Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-RENAME01',
            'user_uid' => '',
            'program_id' => $batch->program_id,
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Rename',
            'email' => 'rename@example.com',
            'phone' => '081200000077',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
        ]);
    }

    private function apiPayload(Program $program, array $batches): array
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

    public function test_api_rename_by_id_moves_registrations_to_the_new_label(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->batch();
        $registration = $this->registration($batch);

        $newLabel = 'Batch Ganti Nama 2027';

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->apiPayload($program, [[
                'id' => $batch->id,
                'label' => $newLabel,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => (int) $batch->seats,
            ]]))
            ->assertOk();

        $this->assertSame($newLabel, $registration->fresh()->batch_label, 'Registrasi tetap menunjuk label lama (yatim).');
    }

    public function test_renamed_batch_still_releases_seats_on_cancel(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->batch();
        $registration = $this->registration($batch);

        $newLabel = 'Batch Setelah Rename';

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->apiPayload($program, [[
                'id' => $batch->id,
                'label' => $newLabel,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => (int) $batch->seats,
            ]]))
            ->assertOk();

        $seatsBefore = (int) ProgramBatch::query()->whereKey($batch->id)->value('seats');

        // Pembatalan lewat jalur admin (baris ini milik tamu, bukan akun).
        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$registration->reg_code, ['status' => Registration::STATUS_CANCELLED])
            ->assertOk();

        $seatsAfter = (int) ProgramBatch::query()->whereKey($batch->id)->value('seats');
        $this->assertSame($seatsBefore + 1, $seatsAfter, 'Kursi tidak kembali setelah rename (releaseSeats no-op).');
    }

    public function test_web_panel_rename_moves_registrations_and_rejects_collision(): void
    {
        $admin = $this->admin();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = $this->batch();
        $registration = $this->registration($batch);

        $newLabel = 'Batch Panel Rename';

        $this->actingAs($admin)
            ->patch('/admin/program/bi-analyst', [
                'full' => '1',
                'title' => $program->title,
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
                'batch_label' => $newLabel,
                'batch_place' => $batch->place,
                'batch_seats' => (int) $batch->seats,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($newLabel, $registration->fresh()->batch_label);

        // Label yang sudah dipakai batch lain harus ditolak, bukan membuat dua
        // batch berlabel sama (pencarian `first()` jadi arbitrer).
        $other = ProgramBatch::query()->where('program_id', 'bi-analyst')
            ->whereKeyNot($batch->id)->orderBy('sort_order')->firstOrFail();

        $this->actingAs($admin)
            ->patch('/admin/program/bi-analyst', [
                'full' => '1',
                'title' => $program->title,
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
                'batch_label' => $other->label,
                'batch_place' => $batch->place,
                'batch_seats' => (int) $batch->seats,
            ])
            ->assertSessionHasErrors('batch_label');

        $this->assertSame($newLabel, $batch->fresh()->label);
    }
}
