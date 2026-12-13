<?php

namespace Tests\Feature\Api;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CertificateApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_public_verification_returns_camel_case_certificate(): void
    {
        $this->getJson('/api/certificates/dmi-bnsp-2026-bi-0042-7QX9K2MA')
            ->assertOk()
            ->assertJsonPath('certId', 'DMI-BNSP-2026-BI-0042-7QX9K2MA')
            ->assertJsonPath('holder', 'Hans P****')
            ->assertJsonPath('holderMasked', true)
            ->assertJsonPath('issuedLabel', '12 Oktober 2026')
            ->assertJsonPath('validLabel', '12 Oktober 2029')
            ->assertJsonPath('status', 'active')
            ->assertJsonStructure([
                'certId', 'holder', 'holderMasked', 'scheme', 'unitGroup', 'issued', 'issuedLabel',
                'validLabel', 'assessor', 'regBnsp', 'tuk', 'lsp', 'status', 'digest',
            ])
            // Field internal tidak boleh terekspos ke publik.
            ->assertJsonMissingPath('issuedByUid')
            ->assertJsonMissingPath('createdAt');
    }

    public function test_unknown_certificate_returns_404_json(): void
    {
        $this->getJson('/api/certificates/DMI-BNSP-2026-ZZ-0001')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_admin_certificate_payload_keeps_internal_fields(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')
            ->assertOk()
            ->assertJsonStructure(['issuedByUid', 'createdAt', 'updatedAt']);
    }

    public function test_admin_lists_certificates(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/certificates')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_member_cannot_list_certificates(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')->getJson('/api/certificates')->assertStatus(404);
    }

    public function test_admin_issue_certificate_derives_labels_and_issuer_server_side(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/certificates', [
                'certId' => 'dmi-bnsp-2026-jw-9001',
                'holder' => 'Peserta Uji',
                'scheme' => 'Junior Web Programmer',
                'unitGroup' => 'J.620100',
                'issued' => '2026-11-20',
                'assessor' => 'Yulianawati',
                'regBnsp' => 'MET.000.004921 2022',
                // Klien mencoba memalsukan label & penerbit.
                'issuedLabel' => '1 Januari 1900',
                'validLabel' => '1 Januari 1900',
                'issuedByUid' => 'usr-palsu',
                'status' => 'revoked',
            ])
            ->assertCreated();

        $response->assertJsonPath('certId', 'DMI-BNSP-2026-JW-9001')
            ->assertJsonPath('issuedLabel', '20 November 2026')
            ->assertJsonPath('validLabel', '20 November 2029')
            ->assertJsonPath('issuedByUid', $admin->uid)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('tuk', Certificate::DEFAULT_TUK)
            ->assertJsonPath('lsp', Certificate::DEFAULT_LSP);
    }

    public function test_certificate_id_format_is_enforced(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/certificates', [
                'certId' => 'CERT-001',
                'holder' => 'Peserta Uji',
                'scheme' => 'Junior Web Programmer',
                'unitGroup' => 'J.620100',
                'issued' => '2026-11-20',
                'assessor' => 'Yulianawati',
                'regBnsp' => 'MET.000.004921 2022',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('certId');
    }

    public function test_admin_can_revoke_and_reactivate_certificate(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA', ['status' => 'revoked'])
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA', ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('status', 'active');
    }

    public function test_revocation_requires_admin(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')
            ->patchJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA', ['status' => 'revoked'])
            ->assertStatus(404);

        $this->assertSame(
            Certificate::STATUS_ACTIVE,
            Certificate::query()->whereKey('DMI-BNSP-2026-BI-0042-7QX9K2MA')->first()->status
        );
    }
}
