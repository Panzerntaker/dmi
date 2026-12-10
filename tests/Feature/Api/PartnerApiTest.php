<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_partners_index_is_public_and_returns_camel_case_contract(): void
    {
        $response = $this->getJson('/api/partners');

        $response->assertOk()->assertJsonCount(14);
        $response->assertJsonFragment([
            'shortCode' => 'JW2',
            'name' => 'SMK Jayawisata 2',
            'logoUrl' => '/images/partners/jw2.webp',
        ]);
    }

    // Abilities eksplisit `['*']`: sejak OPFOR120-01 rute admin API menegakkan
    // tokenCan('admin'), dan `Sanctum::actingAs()` tanpa abilities memasang
    // mock yang `can()`-nya selalu false (403). `['*']` = token login produksi.
    public function test_admin_can_add_and_delete_partner_and_member_is_forbidden(): void
    {
        $member = User::factory()->create();
        Sanctum::actingAs($member, ['*']);

        $this->postJson('/api/partners', [
            'name' => 'SMK Telkom Bekasi',
        ])->assertNotFound();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin, ['*']);

        $created = $this->postJson('/api/partners', [
            'name' => 'SMK Telkom Bekasi',
            'kind' => 'Mitra Industri / Beasiswa',
        ])->assertCreated()->json();

        $this->assertSame('SMKTEL', $created['shortCode']);
        $this->assertSame('15', $created['no']);

        $this->getJson('/api/partners')->assertOk()->assertJsonCount(15);

        $this->deleteJson('/api/partners/'.$created['id'])->assertNoContent();
        $this->getJson('/api/partners')->assertOk()->assertJsonCount(14);
    }

    public function test_partner_logo_url_rejects_javascript_scheme(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/partners', [
            'name' => 'XSS Partner',
            'logoUrl' => 'javascript:alert(1)',
        ])->assertUnprocessable()->assertJsonValidationErrors('logoUrl');
    }
}
