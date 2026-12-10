<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** TODO100 #37 + OPFOR121 — program tidak boleh dihapus bila masih ada registrasi non-terminal (expired/cancelled menempel). */
class OrchProgramDeleteNonTerminalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function reg(string $code, string $status, string $email): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('id')->firstOrFail();
        Registration::create([
            'reg_code' => $code,
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Hapus',
            'email' => $email,
            'phone' => '081200002222',
            'affiliation' => 'Umum',
            'total_price' => 0,
            'status' => $status,
        ]);
    }

    public function test_api_delete_refused_with_only_expired_registration(): void
    {
        $admin = User::factory()->admin()->create();
        $this->reg('DMI-REG-EXP-DEL', Registration::STATUS_EXPIRED, 'expired.del@example.com');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(409);

        $this->assertDatabaseHas('programs', ['id' => 'bi-analyst']);
        $this->assertDatabaseHas('registrations', ['reg_code' => 'DMI-REG-EXP-DEL']);
    }

    public function test_api_delete_refused_with_only_cancelled_registration(): void
    {
        $admin = User::factory()->admin()->create();
        $this->reg('DMI-REG-CAN-DEL', Registration::STATUS_CANCELLED, 'cancelled.del@example.com');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/bi-analyst')
            ->assertStatus(409);

        $this->assertDatabaseHas('programs', ['id' => 'bi-analyst']);
    }

    public function test_empty_program_still_deletes(): void
    {
        $admin = User::factory()->admin()->create();
        $p = Program::query()->create([
            'id' => 'program-kosong-121', 'reg_code' => 'PK', 'title' => 'Kosong',
            'scheme' => 'mandiri', 'scheme_label' => 'Mandiri', 'scheme_code' => 'MD',
            'cat' => 'data', 'cat_label' => 'Data & BI', 'price' => 1, 'fee_uji' => 0,
            'fee_latih' => 1, 'jp' => 8, 'unit_group' => '', 'audience' => 'Umum',
            'outcome' => 'Bisa', 'delivery' => 'Online', 'requirements_json' => [],
            'units_json' => [], 'curriculum_json' => [], 'active' => true,
        ]);
        ProgramBatch::query()->create([
            'program_id' => $p->id, 'label' => 'Batch Kosong', 'mode' => 'Online',
            'place' => 'Kampus', 'seats' => 5, 'capacity' => 5, 'sort_order' => 0,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/'.$p->id)
            ->assertNoContent();
        $this->assertDatabaseMissing('programs', ['id' => $p->id]);
    }
}
