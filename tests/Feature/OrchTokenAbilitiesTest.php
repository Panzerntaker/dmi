<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OPFOR120-01 (TODO100 #8) — kemampuan (abilities) token Sanctum kini ditegakkan
 * di rute API admin.
 *
 * Sebelumnya `createToken(...)` tanpa argumen menerbitkan `['*']` dan tidak ada
 * satu pun pemeriksaan `tokenCan` di aplikasi: token dengan abilities kosong
 * atau `programs:read` milik akun admin diterima penuh di semua rute admin
 * (TERBUKTI di scratch HTTP, `120-opfor-auth4`). Bearer = akses penuh.
 *
 * Kontrak sesudah fix (middleware EnsureTokenAbility di grup admin):
 * - token `[]` / tanpa `admin` dan tanpa `*` -> 403 di rute admin.
 * - token `['*']` (penerbitan login saat ini) dan `['admin']` -> lolos.
 * - token member `['*']` tetap 404 lewat EnsureAdmin (bukan 403 abilities):
 *   pemeriksaan role jalan lebih dulu.
 */
class OrchTokenAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    private function bearerFor(User $user, array $abilities): string
    {
        return $user->createToken('uji-abilities', $abilities)->plainTextToken;
    }

    public function test_empty_abilities_token_is_rejected_from_admin_routes(): void
    {
        $admin = User::factory()->admin()->create();
        $token = $this->bearerFor($admin, []);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/admins')
            ->assertForbidden();
    }

    public function test_scoped_read_token_is_rejected_from_admin_write_routes(): void
    {
        $admin = User::factory()->admin()->create();
        $token = $this->bearerFor($admin, ['programs:read']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/programs', [])
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/registrations')
            ->assertForbidden();
    }

    public function test_wildcard_and_admin_abilities_pass(): void
    {
        $admin = User::factory()->admin()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->bearerFor($admin, ['*']))
            ->getJson('/api/admins')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$this->bearerFor($admin, ['admin']))
            ->getJson('/api/admins')
            ->assertOk();
    }

    public function test_member_wildcard_token_still_404_not_403(): void
    {
        $member = User::factory()->create();
        $token = $this->bearerFor($member, ['*']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/admins')
            ->assertNotFound();
    }

    public function test_member_routes_unaffected_by_missing_admin_ability(): void
    {
        $member = User::factory()->create();
        $token = $this->bearerFor($member, []);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/me')
            ->assertOk();
    }
}
