<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TODO100 #23/#80 + OPFOR121 — capacity eksplisit di bawah kursi terpakai
 * harus ditolak 422, bukan dibulatkan diam-diam jadi nilai lain (200).
 */
class OrchCapacityBelowHeldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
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
            'feeUji' => 0,
            'feeLatih' => 0,
            'jp' => (int) $program->jp,
            'unitGroup' => $program->unit_group,
            'audience' => $program->audience,
            'outcome' => $program->outcome,
            'delivery' => $program->delivery,
            'req' => [],
            'units' => [],
            'curriculum' => [],
            'batches' => $batches,
            'active' => (bool) $program->active,
        ];
    }

    public function test_explicit_capacity_below_held_is_rejected_not_floored(): void
    {
        $admin = User::factory()->admin()->create();
        $program = Program::query()->findOrFail('bi-analyst');
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('id')->firstOrFail();
        $batch->forceFill(['seats' => 7, 'capacity' => 10])->save();

        for ($i = 0; $i < 3; $i++) {
            Registration::create([
                'reg_code' => 'DMI-REG-CAP-ABOVE-'.$i,
                'user_uid' => '',
                'program_id' => 'bi-analyst',
                'program_title' => $program->title,
                'scheme' => $program->scheme,
                'batch_label' => $batch->label,
                'batch_place' => $batch->place,
                'full_name' => 'Peserta Hold '.$i,
                'email' => 'cap-held-'.$i.'@example.com',
                'phone' => '08120000111'.$i,
                'affiliation' => 'Umum',
                'total_price' => 0,
                'status' => Registration::STATUS_PAID,
            ]);
        }

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $this->payload($program, [[
                'id' => $batch->id,
                'label' => $batch->label,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => 0,
                'capacity' => 1,
            ]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['batches.0.capacity']);

        $fresh = ProgramBatch::query()->findOrFail($batch->id);
        $this->assertSame(7, (int) $fresh->seats);
        $this->assertSame(10, (int) $fresh->capacity);
    }
}
