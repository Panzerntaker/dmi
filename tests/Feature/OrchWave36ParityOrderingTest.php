<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Program;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrchWave36ParityOrderingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
        Admin::create(['uid' => $this->admin->uid, 'email' => $this->admin->email, 'label' => 'admin-w36']);
        Sanctum::actingAs($this->admin, ['*']);
    }

    private function programPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 'zz-w36-parity',
            'regCode' => 'ZZ',
            'title' => 'Program Uji W36',
            'scheme' => 'mandiri',
            'schemeLabel' => 'Kursus',
            'schemeCode' => 'ZZ-01',
            'cat' => 'data',
            'catLabel' => 'Data',
            'price' => 100000,
            'jp' => 16,
            'audience' => 'Umum',
            'outcome' => 'Terampil',
            'delivery' => 'Online',
            'req' => [],
            'units' => [],
            'curriculum' => [],
            'batches' => [],
        ], $overrides);
    }

    public function test_api_store_without_active_defaults_inactive_like_web(): void
    {
        $response = $this->putJson('/api/programs/zz-w36-parity', $this->programPayload());
        // PUT tanpa program lebih dulu -> 404; gunakan POST untuk jalur store.
        $this->postJson('/api/programs', $this->programPayload())->assertCreated();

        $this->assertFalse((bool) Program::query()->whereKey('zz-w36-parity')->firstOrFail()->active);
    }

    public function test_api_update_without_active_preserves_stored_value(): void
    {
        $program = Program::query()->whereKey('zz-w36-parity')->first()
            ?? Program::query()->firstOrFail();
        $program->forceFill(['active' => false])->save();

        $payload = $this->programPayload([
            'id' => $program->id,
            'regCode' => $program->reg_code ?? 'PJ',
            'title' => 'Judul Baru W36',
        ]);

        $this->putJson('/api/programs/'.$program->id, $payload)->assertOk();

        $this->assertFalse((bool) $program->fresh()->active, 'PUT tanpa active tidak boleh mengaktifkan program nonaktif');
    }

    public function test_paginated_lists_order_by_pk_tiebreaker(): void
    {
        $checks = [
            'app/Http/Controllers/Api/RegistrationController.php' => ["orderByDesc('created_at')", "orderByDesc('reg_code')"],
            'app/Http/Controllers/Api/CertificateController.php' => ["orderByDesc('created_at')", "orderByDesc('cert_id')"],
            'app/Http/Controllers/Api/InquiryController.php' => ["orderByDesc('created_at')", "orderByDesc('id')"],
            'app/Http/Controllers/Web/InquiryAdminController.php' => ["orderByDesc('created_at')", "orderByDesc('id')"],
            'app/Http/Controllers/Web/AuthController.php' => ["orderByDesc('created_at')", "orderByDesc('reg_code')"],
            'app/Http/Controllers/Web/CertificateAdminController.php' => ["orderByDesc('created_at')", "orderByDesc('cert_id')"],
        ];

        foreach ($checks as $file => $needles) {
            $source = file_get_contents(base_path($file));
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $source, $file.' harus mengandung '.$needle);
            }
        }
    }
}
