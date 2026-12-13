<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ORCH-0652 — residual role-only admin (HEAD 8e8856f).
 *
 * User dengan `role=admin` TANPA baris `admins` ber-uid sama bukan admin sah
 * (otoritas uid-authoritative). Tetapi konsumen `isAdmin()` masih memakai role
 * saja, sehingga:
 *   (a) RegistrationResource ikut mengirim `adminNote` (memo internal),
 *   (b) GET /api/programs?includeInactive=1 menampilkan program nonaktif.
 *
 * Tes ini harus MERAH sekarang dan hijau setelah backend memakai
 * Admin::grantsAdmin()/allowlist di kedua tempat.
 */
class OrchRoleOnlyAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function roleOnlyAdmin(string $email = 'role.admin@gmail.com'): User
    {
        // role admin, tetapi TIDAK ada baris admins untuk uid ini.
        return User::factory()->create([
            'email' => $email,
            'role' => User::ROLE_ADMIN,
        ]);
    }

    private function ownRegistration(User $user): Registration
    {
        $token = $user->createToken('uji')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', [
                'programId' => 'bi-analyst',
                'batchIndex' => 0,
                'name' => 'Peserta Role',
                'email' => $user->email,
                'phone' => '081234567890',
                'affiliation' => 'Umum',
                'consent' => '1',
            ])->assertCreated();

        $registration = Registration::query()->where('user_uid', $user->uid)->firstOrFail();
        $registration->forceFill(['admin_note' => 'MEMO-INTERNAL-RAHASIA'])->save();

        return $registration;
    }

    /**
     * (a) adminNote tidak boleh muncul untuk role-only admin.
     */
    public function test_role_only_admin_does_not_receive_admin_note(): void
    {
        $user = $this->roleOnlyAdmin();
        $this->ownRegistration($user);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/registrations/me')
            ->assertOk();

        $json = $response->json();
        $this->assertArrayNotHasKey('adminNote', $json[0] ?? [], 'adminNote bocor ke role-only admin.');
        $this->assertStringNotContainsString('MEMO-INTERNAL-RAHASIA', $response->getContent());
    }

    /**
     * (b) includeInactive tidak boleh berlaku untuk role-only admin.
     */
    public function test_role_only_admin_cannot_list_inactive_programs(): void
    {
        $user = $this->roleOnlyAdmin('role.inactive@gmail.com');

        Program::query()->whereKey('bi-analyst')->update(['active' => false]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/programs?includeInactive=1')
            ->assertOk();

        $ids = collect($response->json())->pluck('id')->all();
        $this->assertNotContains('bi-analyst', $ids, 'Program nonaktif tampil untuk role-only admin.');
    }

    /**
     * Guard: admin yang benar-benar terdaftar (uid di allowlist) tetap berhak.
     */
    public function test_listed_admin_still_receives_admin_note_and_inactive_programs(): void
    {
        $admin = User::factory()->admin()->create();
        $registration = $this->ownRegistration($admin);

        $me = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/registrations/me')
            ->assertOk();

        $this->assertSame('MEMO-INTERNAL-RAHASIA', $me->json('data.0.adminNote'));

        Program::query()->whereKey('bi-analyst')->update(['active' => false]);

        $programs = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/programs?includeInactive=1')
            ->assertOk();

        $this->assertContains('bi-analyst', collect($programs->json())->pluck('id')->all());
    }
}
