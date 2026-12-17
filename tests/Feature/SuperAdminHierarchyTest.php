<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * S-01/S-02: hierarki Super Admin yang nyata + step-up current_password.
 *
 * Kontrak Admin::isSuperAdmin(?User): true hanya bila grantsAdmin() lolos dan
 * baris allowlist ber-flag is_super_admin, uid super-admin-bootstrap, uid di
 * config dmi.super_admin_uids, atau fallback saat belum ada Super Admin
 * eksplisit sama sekali.
 */
class SuperAdminHierarchyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ADMIN_EMAIL', 'ADMIN_NAME', 'ADMIN_PASSWORD', 'ADMIN_FORCE_UPDATE', 'ADMIN_LABEL'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function makeAdmin(string $email, bool $super = false): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => 'password']);
        Admin::create([
            'uid' => $user->uid,
            'email' => $email,
            'label' => $super ? 'Super Admin Utama' : 'Admin Biasa',
            'added_by' => 'test',
            'is_super_admin' => $super,
        ]);
        $user->forceFill(['role' => User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    public function test_fallback_treats_allowlisted_admin_as_super_only_when_no_explicit_super_exists(): void
    {
        $legacy = User::factory()->admin()->create();

        $this->assertTrue(
            Admin::isSuperAdmin($legacy),
            'Tanpa Super Admin eksplisit, admin allowlisted harus punya akses Super Admin (test/instalasi lama).'
        );

        // role admin tanpa baris allowlist tidak pernah Super Admin.
        $roleOnly = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->assertFalse(Admin::isSuperAdmin($roleOnly));

        // Begitu ada flag eksplisit, fallback mati untuk admin tanpa flag.
        $flagged = User::factory()->admin()->create();
        Admin::query()->where('uid', $flagged->uid)->update(['is_super_admin' => true]);

        $this->assertTrue(Admin::isSuperAdmin($flagged));
        $this->assertFalse(Admin::isSuperAdmin($legacy));
    }

    public function test_config_uid_and_bootstrap_uid_are_super_admins(): void
    {
        $configured = User::factory()->admin()->create(['uid' => 'usr_config_super']);
        config(['dmi.super_admin_uids' => ['usr_config_super']]);

        $this->assertTrue(Admin::isSuperAdmin($configured));

        $plain = User::factory()->admin()->create();
        $this->assertFalse(Admin::isSuperAdmin($plain));

        // Bootstrap uid (varian kapital) tetap dikenali sebagai Super Admin.
        $bootstrap = User::factory()->admin()->create(['uid' => 'SUPER-ADMIN-BOOTSTRAP']);
        $this->assertTrue(Admin::isSuperAdmin($bootstrap));
    }

    public function test_seeder_marks_primary_admin_as_super_admin(): void
    {
        $_ENV['ADMIN_EMAIL'] = 'super.seeder@example.com';
        $_ENV['ADMIN_NAME'] = 'Super Admin Seeder';
        $_ENV['ADMIN_PASSWORD'] = 'SandiSeeder123';
        $_ENV['ADMIN_FORCE_UPDATE'] = 'false';
        unset($_ENV['ADMIN_LABEL']);

        (new AdminSeeder)->run();

        $user = User::query()->where('email', 'super.seeder@example.com')->firstOrFail();
        $row = Admin::query()->where('uid', $user->uid)->firstOrFail();

        $this->assertTrue((bool) $row->is_super_admin);
        $this->assertTrue(Admin::isSuperAdmin($user));
    }

    public function test_super_admin_can_grant_and_revoke_admin_via_web(): void
    {
        $super = $this->makeAdmin('super.web@example.com', true);
        $target = User::factory()->create(['email' => 'calon.admin@example.com']);

        $this->actingAs($super)
            ->post('/admin/akses', [
                'email' => 'calon.admin@example.com',
                'label' => 'Admin Baru',
                'current_password' => 'password',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(User::ROLE_ADMIN, $target->fresh()->role);
        $this->assertDatabaseHas('admins', ['uid' => $target->uid, 'is_super_admin' => false]);

        $this->actingAs($super)
            ->delete('/admin/akses/'.$target->uid, ['current_password' => 'password'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('admins', ['uid' => $target->uid]);
        $this->assertSame(User::ROLE_MEMBER, $target->fresh()->role);
    }

    public function test_super_admin_can_grant_and_revoke_admin_via_api_without_current_password(): void
    {
        $super = $this->makeAdmin('super.api@example.com', true);
        $target = User::factory()->create(['email' => 'calon.api@example.com']);

        $this->actingAs($super, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => $target->uid,
                'email' => 'calon.api@example.com',
                'label' => 'Admin API',
            ])
            ->assertCreated();

        $this->assertSame(User::ROLE_ADMIN, $target->fresh()->role);

        $this->actingAs($super, 'sanctum')
            ->deleteJson('/api/admins/'.$target->uid)
            ->assertNoContent();

        $this->assertDatabaseMissing('admins', ['uid' => $target->uid]);
    }

    public function test_orphan_bootstrap_flag_does_not_suppress_fallback_for_real_admins(): void
    {
        $real = $this->makeAdmin('admin.real@example.com', false);

        // Baris yatim dengan flag true + uid bootstrap, tanpa user yang cocok.
        Admin::create([
            'uid' => 'super-admin-bootstrap',
            'email' => 'orphan@example.com',
            'label' => 'Orphan',
            'added_by' => 'test',
            'is_super_admin' => true,
        ]);

        $this->assertFalse(
            Admin::hasExplicitSuperAdmin(),
            'Baris yatim tidak boleh dihitung sebagai Super Admin eksplisit.'
        );
        $this->assertTrue(
            Admin::isSuperAdmin($real),
            'Admin nyata harus tetap mendapat fallback saat hanya ada Super Admin yatim.'
        );
    }

    public function test_explicit_super_admin_cannot_be_revoked_via_web_or_api(): void
    {
        $superA = $this->makeAdmin('super.a@example.com', true);
        $superB = $this->makeAdmin('super.b@example.com', true);

        $this->actingAs($superA)
            ->delete('/admin/akses/'.$superB->uid, ['current_password' => 'password'])
            ->assertSessionHasErrors('admin');

        $this->assertDatabaseHas('admins', ['uid' => $superB->uid, 'is_super_admin' => true]);
        $this->assertSame(User::ROLE_ADMIN, $superB->fresh()->role);

        $this->actingAs($superA, 'sanctum')
            ->deleteJson('/api/admins/'.$superB->uid)
            ->assertStatus(422)
            ->assertJsonValidationErrors('uid');

        $this->assertDatabaseHas('admins', ['uid' => $superB->uid, 'is_super_admin' => true]);
    }

    public function test_non_super_admin_cannot_manage_allowlist(): void
    {
        $super = $this->makeAdmin('super.owner@example.com', true);
        $nonSuper = $this->makeAdmin('admin.biasa@example.com', false);
        $otherAdmin = $this->makeAdmin('admin.lain@example.com', false);
        $member = User::factory()->create(['email' => 'bukan.admin@example.com']);

        // Masih boleh melihat halaman yang sudah ada.
        $this->actingAs($nonSuper)->get('/admin/pesan')->assertOk();

        // Web: tambah admin ditolak.
        $this->actingAs($nonSuper)
            ->post('/admin/akses', [
                'email' => 'bukan.admin@example.com',
                'label' => 'Backdoor',
                'current_password' => 'password',
            ])
            ->assertSessionHasErrors('admin');
        $this->assertDatabaseMissing('admins', ['uid' => $member->uid]);
        $this->assertSame(User::ROLE_MEMBER, $member->fresh()->role);

        // Web: cabut admin lain ditolak.
        $this->actingAs($nonSuper)
            ->delete('/admin/akses/'.$otherAdmin->uid, ['current_password' => 'password'])
            ->assertSessionHasErrors('admin');
        $this->assertDatabaseHas('admins', ['uid' => $otherAdmin->uid]);

        // API: tambah/cabut admin ditolak 422.
        $this->actingAs($nonSuper, 'sanctum')
            ->postJson('/api/admins', [
                'uid' => $member->uid,
                'email' => $member->email,
                'label' => 'Backdoor API',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('uid');
        $this->assertDatabaseMissing('admins', ['uid' => $member->uid]);

        $this->actingAs($nonSuper, 'sanctum')
            ->deleteJson('/api/admins/'.$otherAdmin->uid)
            ->assertStatus(422)
            ->assertJsonValidationErrors('uid');
        $this->assertDatabaseHas('admins', ['uid' => $otherAdmin->uid]);

        // Super Admin tetap bisa.
        $this->actingAs($super)
            ->post('/admin/akses', [
                'email' => 'bukan.admin@example.com',
                'label' => 'Admin Sah',
                'current_password' => 'password',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('admins', ['uid' => $member->uid]);
    }

    public function test_web_sensitive_actions_require_current_password(): void
    {
        $super = $this->makeAdmin('super.stepup@example.com', true);
        $target = User::factory()->create(['email' => 'target.stepup@example.com']);
        $victimAdmin = $this->makeAdmin('victim.stepup@example.com', false);

        // storeAdmin tanpa / dengan current_password salah.
        $this->actingAs($super)
            ->post('/admin/akses', [
                'email' => 'target.stepup@example.com',
                'label' => 'Tanpa Password',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('admins', ['uid' => $target->uid]);

        $this->actingAs($super)
            ->post('/admin/akses', [
                'email' => 'target.stepup@example.com',
                'label' => 'Password Salah',
                'current_password' => 'bukan-sandinya',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('admins', ['uid' => $target->uid]);

        // destroyAdmin tanpa current_password.
        $this->actingAs($super)
            ->delete('/admin/akses/'.$victimAdmin->uid)
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('admins', ['uid' => $victimAdmin->uid]);

        // setTemporaryPassword tanpa current_password: sandi tidak berubah.
        $this->actingAs($super)
            ->post('/admin/akses/sandi', [
                'email' => $target->email,
                'password' => 'SandiBaruKuat123',
                'password_confirmation' => 'SandiBaruKuat123',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('password', $target->fresh()->password));
    }

    public function test_non_super_admin_cannot_reset_super_admin_or_other_admin_password(): void
    {
        $super = $this->makeAdmin('super.target@example.com', true);
        $nonSuper = $this->makeAdmin('admin.penyerang@example.com', false);
        $otherAdmin = $this->makeAdmin('admin.teman@example.com', false);
        $member = User::factory()->create(['email' => 'peserta.biasa@example.com']);

        // Target Super Admin ditolak.
        $this->actingAs($nonSuper)
            ->post('/admin/akses/sandi', [
                'email' => $super->email,
                'current_password' => 'password',
                'password' => 'SandiBaruKuat123',
                'password_confirmation' => 'SandiBaruKuat123',
            ])
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $super->fresh()->password));

        // Target admin lain (non-super) juga ditolak.
        $this->actingAs($nonSuper)
            ->post('/admin/akses/sandi', [
                'email' => $otherAdmin->email,
                'current_password' => 'password',
                'password' => 'SandiBaruKuat123',
                'password_confirmation' => 'SandiBaruKuat123',
            ])
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $otherAdmin->fresh()->password));

        // Target peserta biasa tetap boleh.
        $this->actingAs($nonSuper)
            ->post('/admin/akses/sandi', [
                'email' => $member->email,
                'current_password' => 'password',
                'password' => 'SandiBaruKuat123',
                'password_confirmation' => 'SandiBaruKuat123',
            ])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('SandiBaruKuat123', $member->fresh()->password));

        // Super Admin boleh menyetel sandi admin lain.
        $this->actingAs($super)
            ->post('/admin/akses/sandi', [
                'email' => $otherAdmin->email,
                'current_password' => 'password',
                'password' => 'SandiBaruKuat456',
                'password_confirmation' => 'SandiBaruKuat456',
            ])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('SandiBaruKuat456', $otherAdmin->fresh()->password));
    }

    public function test_temporary_password_marks_must_change_password(): void
    {
        if (! Schema::hasColumn('users', 'must_change_password')) {
            $this->markTestSkipped('Kolom users.must_change_password belum ada (migrasi subagent 3).');
        }

        $super = $this->makeAdmin('super.flag@example.com', true);
        $target = User::factory()->create([
            'email' => 'target.flag@example.com',
            'password' => 'SandiLama12345',
        ]);

        $this->actingAs($super)
            ->post('/admin/akses/sandi', [
                'email' => 'target.flag@example.com',
                'current_password' => 'password',
                'password' => 'SandiBaruKuat123',
                'password_confirmation' => 'SandiBaruKuat123',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) $target->fresh()->must_change_password);
    }
}
