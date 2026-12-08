<?php

namespace Tests\Feature\Api;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgramApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_programs_index_is_public_and_returns_camel_case_contract(): void
    {
        $response = $this->getJson('/api/programs')->assertOk();

        $this->assertCount(6, $response->json());

        $first = $response->json('0');
        $expectedKeys = [
            'id', 'regCode', 'title', 'scheme', 'schemeLabel', 'schemeCode', 'cat', 'catLabel',
            'price', 'feeUji', 'feeLatih', 'jp', 'unitGroup', 'audience', 'outcome', 'delivery',
            'req', 'units', 'curriculum', 'batches', 'active', 'createdAt', 'updatedAt',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $first, "Key {$key} hilang dari response /api/programs");
        }

        $this->assertArrayHasKey('label', $first['batches'][0]);
        $this->assertArrayHasKey('seats', $first['batches'][0]);
    }

    public function test_inactive_programs_are_hidden_from_public_listing(): void
    {
        Program::query()->whereKey('bi-analyst')->update(['active' => false]);

        $ids = collect($this->getJson('/api/programs')->assertOk()->json())->pluck('id');

        $this->assertFalse($ids->contains('bi-analyst'));
    }

    public function test_member_cannot_create_program(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/programs', $this->programPayload())
            ->assertStatus(404);

        $this->assertDatabaseMissing('programs', ['id' => 'program-baru']);
    }

    public function test_guest_cannot_delete_program(): void
    {
        $this->deleteJson('/api/programs/bi-analyst')->assertStatus(401);

        $this->assertDatabaseHas('programs', ['id' => 'bi-analyst']);
    }

    public function test_admin_can_crud_program_with_batches(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/programs', $this->programPayload())
            ->assertCreated()
            ->assertJsonPath('id', 'program-baru')
            ->assertJsonPath('batches.0.seats', 12)
            ->assertJsonPath('req.0', 'Syarat pertama');

        $this->assertDatabaseHas('programs', ['id' => 'program-baru', 'price' => 275000]);

        $payload = $this->programPayload();
        $payload['title'] = 'Program Diubah';
        $payload['batches'][0]['seats'] = 3;

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/program-baru', $payload)
            ->assertOk()
            ->assertJsonPath('title', 'Program Diubah')
            ->assertJsonPath('batches.0.seats', 3);

        $this->assertSame(1, ProgramBatch::query()->where('program_id', 'program-baru')->count());

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/programs/program-baru')
            ->assertNoContent();

        $this->assertDatabaseMissing('programs', ['id' => 'program-baru']);
        $this->assertSame(0, ProgramBatch::query()->where('program_id', 'program-baru')->count());
    }

    public function test_admin_role_without_allowlist_entry_is_rejected(): void
    {
        $impostor = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($impostor, 'sanctum')
            ->postJson('/api/programs', $this->programPayload())
            ->assertStatus(404);
    }

    public function test_program_update_requires_matching_id(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = $this->programPayload();
        $payload['id'] = 'id-lain';

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function programPayload(): array
    {
        return [
            'id' => 'program-baru',
            'regCode' => 'PB',
            'title' => 'Program Baru',
            'scheme' => 'mandiri',
            'schemeLabel' => 'Pelatihan Mandiri',
            'schemeCode' => 'SK-2026-01',
            'cat' => 'rpl',
            'catLabel' => 'RPL',
            'price' => 275000,
            'feeUji' => 0,
            'feeLatih' => 275000,
            'jp' => 12,
            'unitGroup' => 'J.620100',
            'audience' => 'Mahasiswa tingkat akhir',
            'outcome' => 'Peserta mampu membangun aplikasi web dasar.',
            'delivery' => 'Online live 2 sesi.',
            'req' => ['Syarat pertama', 'Syarat kedua'],
            'units' => [
                ['code' => 'J.620100.001.01', 'title' => 'Unit A', 'type' => 'Inti'],
            ],
            'curriculum' => [
                ['day' => 'Sesi 1', 'items' => ['Materi A']],
            ],
            'batches' => [
                ['label' => '1-2 Jan 2027', 'mode' => 'Online live', 'place' => 'Zoom', 'seats' => 12],
            ],
            'active' => true,
        ];
    }
}
