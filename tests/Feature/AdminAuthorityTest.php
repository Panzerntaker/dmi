<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Otoritas admin WAJIB uid-authoritative.
 *
 * Gerbang dulu memakai `where('email', $user->email)->orWhere('uid', $user->uid)`.
 * Akibatnya akun member yang mendaftar memakai email yang sudah terdaftar di
 * tabel `admins` (atau baris `admins` yang uid-nya milik akun lain) lolos
 * gerbang selama kolom `role`-nya `admin`. Email hanya informasi; uid yang
 * menentukan. Lihat App\Models\Admin::grantsAdmin().
 */
class AdminAuthorityTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_with_admin_email_but_different_uid_is_rejected(): void
    {
        // Baris allowlist milik admin sah: uid milik admin, email "shared".
        $realAdmin = User::factory()->admin()->create();
        Admin::query()->where('uid', $realAdmin->uid)->update(['email' => 'shared@example.com']);

        // Akun lain memakai email yang sama dengan baris allowlist itu
        // (users.email unik, jadi yang bentrok adalah email baris `admins`).
        // Role dipaksa admin untuk mensimulasikan jalur tulis role yang bocor.
        $squatter = User::factory()->create([
            'uid' => 'usr_penyerang_email_sama',
            'email' => 'shared@example.com',
            'role' => User::ROLE_ADMIN,
        ]);

        // Tidak ada baris `admins` dengan uid penyerang.
        $this->assertFalse(Admin::query()->where('uid', $squatter->uid)->exists());

        $this->actingAs($squatter, 'sanctum')
            ->getJson('/api/admins')
            ->assertNotFound();

        $this->actingAs($squatter)
            ->get('/admin')
            ->assertNotFound();

        // Admin sah tetap lolos.
        $this->actingAs($realAdmin, 'sanctum')
            ->getJson('/api/admins')
            ->assertOk();
    }

    public function test_admins_row_without_matching_user_role_is_rejected(): void
    {
        $user = User::factory()->create([
            'uid' => 'usr_terdaftar_tanpa_role',
            'role' => User::ROLE_MEMBER,
        ]);

        // Baris allowlist ada dan uid-nya cocok, tetapi users.role bukan admin.
        Admin::query()->create([
            'uid' => $user->uid,
            'email' => $user->email,
            'label' => 'Sisa allowlist',
            'added_by' => 'test',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admins')
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/admin')
            ->assertNotFound();
    }

    public function test_admin_email_match_alone_without_admins_row_is_rejected(): void
    {
        // role admin tetapi TIDAK ada baris admins sama sekali.
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admins')
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/admin')
            ->assertNotFound();
    }

    public function test_uid_that_is_blank_never_matches_a_blank_admins_row(): void
    {
        Admin::query()->create([
            'uid' => '',
            'email' => 'kosong@example.com',
            'label' => 'Baris rusak',
            'added_by' => 'test',
        ]);

        $user = User::factory()->create(['uid' => '', 'role' => User::ROLE_ADMIN]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admins')
            ->assertNotFound();
    }

    public function test_full_uid_match_and_admin_role_passes_both_gates(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admins')
            ->assertOk()
            ->assertJsonPath('0.uid', $admin->uid);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk();
    }

    public function test_email_is_recorded_but_never_authoritative(): void
    {
        // Baris allowlist dengan email berbeda dari email akun: uid cocok,
        // role admin -> tetap sah. Inilah yang membuktikan email tidak dipakai.
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

        Admin::query()->create([
            'uid' => $user->uid,
            'email' => 'email.lama@example.com',
            'label' => 'Email berubah',
            'added_by' => 'test',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admins')
            ->assertOk();

        $this->actingAs($user)
            ->get('/admin')
            ->assertOk();
    }
}
