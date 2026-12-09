<?php

namespace Tests\Feature\Api;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_lists_allowlist(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admins')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.uid', $admin->uid)
            ->assertJsonStructure([['uid', 'email', 'label', 'addedBy', 'createdAt']]);
    }

    public function test_admin_adds_admin_and_added_by_is_ignored_from_body(): void
    {
        $admin = User::factory()->admin()->create();

        // Akun target harus SUDAH ADA dan dicocokkan lewat uid: promosi hanya
        // uid-authoritative (F-04). Menambah admin untuk uid yang belum punya
        // akun ditolak 422, lihat test_admin_uid_that_does_not_exist_is_rejected.
        $target = User::factory()->create(['email' => 'admin2@example.com']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => $target->uid,
                'email' => 'Admin2@Example.com',
                'label' => 'Admin Kedua',
                'addedBy' => 'palsu@example.com',
            ])
            ->assertCreated()
            ->assertJsonPath('email', 'admin2@example.com')
            ->assertJsonPath('addedBy', $admin->email);
    }

    public function test_admin_uid_that_does_not_exist_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => 'usr_tidak_ada',
                'email' => 'hantu@example.com',
                'label' => 'Hantu',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('uid');

        $this->assertDatabaseMissing('admins', ['uid' => 'usr_tidak_ada']);
    }

    public function test_uid_and_email_must_belong_to_the_same_account(): void
    {
        $admin = User::factory()->admin()->create();
        $uidOwner = User::factory()->create(['email' => 'pemilik.uid@example.com']);
        User::factory()->create(['email' => 'pemilik.email@example.com']);

        // uid milik akun A, email milik akun B: dulu akun B ikut dipromosikan
        // lewat orWhere('email', ...). Sekarang hanya uid yang menentukan.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => $uidOwner->uid,
                'email' => 'pemilik.email@example.com',
                'label' => 'Silang',
            ])
            ->assertCreated();

        $this->assertSame(User::ROLE_ADMIN, $uidOwner->fresh()->role);
        $this->assertSame(
            User::ROLE_MEMBER,
            User::query()->where('email', 'pemilik.email@example.com')->first()->role,
            'Akun pemilik email ikut dipromosikan tanpa baris allowlist.'
        );
    }

    public function test_adding_admin_promotes_existing_account(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create(['email' => 'calon@example.com', 'role' => User::ROLE_MEMBER]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => $target->uid,
                'email' => 'calon@example.com',
                'label' => 'Promosi',
            ])
            ->assertCreated();

        $this->assertSame(User::ROLE_ADMIN, $target->fresh()->role);
    }

    public function test_duplicate_admin_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => $admin->uid,
                'email' => $admin->email,
                'label' => 'Duplikat',
            ])
            ->assertStatus(422);
    }

    public function test_admin_cannot_revoke_own_access(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admins/{$admin->uid}")
            ->assertStatus(422);

        $this->assertDatabaseHas('admins', ['uid' => $admin->uid]);
    }

    public function test_revoking_admin_demotes_user_and_drops_tokens(): void
    {
        $owner = User::factory()->admin()->create();
        $second = User::factory()->admin()->create();
        $second->createToken('test');

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/admins/{$second->uid}")
            ->assertNoContent();

        $this->assertDatabaseMissing('admins', ['uid' => $second->uid]);
        $this->assertSame(User::ROLE_MEMBER, $second->fresh()->role);
        $this->assertSame(0, $second->tokens()->count());
    }

    public function test_member_cannot_manage_admins(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')->getJson('/api/admins')->assertStatus(404);
        $this->actingAs($member, 'sanctum')
            ->postJson('/api/admins', ['uid' => 'x', 'email' => 'x@example.com'])
            ->assertStatus(404);
    }

    public function test_revoked_admin_loses_access_immediately(): void
    {
        $zombie = User::factory()->admin()->create();
        Admin::query()->where('uid', $zombie->uid)->delete();

        $this->actingAs($zombie, 'sanctum')->getJson('/api/admins')->assertStatus(404);
    }

    public function test_guest_cannot_read_allowlist(): void
    {
        $this->getJson('/api/admins')->assertStatus(401);
    }
}
