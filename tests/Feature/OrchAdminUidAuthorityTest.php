<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ORCH-0652 / batch A — otoritas admin HARUS uid-authoritative.
 *
 * Ditulis sebagai pembanding independen terhadap AdminAuthorityTest (milik sesi
 * 72693084). Fokus di sini adalah jalur yang paling mudah dipakai penyerang:
 * akun yang punya role `admin` DAN email yang kebetulan sama dengan baris
 * `admins`, tetapi uid-nya berbeda. Di HEAD 75d7ec7 gerbang memakai
 * `where('email', ...)->orWhere('uid', ...)`, jadi akun itu lolos.
 *
 * Ekspektasi: FAIL di 75d7ec7, PASS setelah fix 72693084 (adfb64c+).
 */
class OrchAdminUidAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private function squatterWithAdminEmailAndForeignUid(): array
    {
        $realAdmin = User::factory()->admin()->create();

        // Baris allowlist milik admin sah, emailnya "dipakai bersama".
        Admin::query()->where('uid', $realAdmin->uid)->update(['email' => 'shared@example.com']);

        $squatter = User::factory()->create([
            'uid' => 'usr_penyusup_uid_beda',
            'email' => 'shared@example.com',
            'role' => User::ROLE_ADMIN,
        ]);

        return [$realAdmin, $squatter];
    }

    public function test_api_gate_rejects_email_match_with_a_different_uid(): void
    {
        [, $squatter] = $this->squatterWithAdminEmailAndForeignUid();

        $this->actingAs($squatter, 'sanctum')
            ->getJson('/api/admins')
            ->assertNotFound();
    }

    public function test_web_gate_rejects_email_match_with_a_different_uid(): void
    {
        [, $squatter] = $this->squatterWithAdminEmailAndForeignUid();

        $this->actingAs($squatter)
            ->get('/admin')
            ->assertNotFound();
    }

    public function test_real_admin_still_passes_both_gates(): void
    {
        [$realAdmin] = $this->squatterWithAdminEmailAndForeignUid();

        $this->actingAs($realAdmin, 'sanctum')
            ->getJson('/api/admins')
            ->assertOk();

        $this->actingAs($realAdmin)
            ->get('/admin')
            ->assertOk();
    }

    /**
     * Jalur tulis peran: registrasi tidak boleh mempromosikan akun hanya karena
     * emailnya ada di tabel `admins`. uid dibuat server, jadi baris allowlist
     * yang belum punya pemilik tidak boleh "diklaim" lewat email.
     *
     * Catatan: ini juga menutup jalur laten ke konsumen `isAdmin()` yang tidak
     * memeriksa allowlist (masking sertifikat, includeInactive, adminNote).
     */
    public function test_registration_with_allowlisted_email_does_not_grant_admin_role(): void
    {
        Admin::query()->create([
            'uid' => 'usr_belum_ada_pemiliknya',
            'email' => 'calon.admin@example.com',
            'label' => 'Allowlist tanpa akun',
            'added_by' => 'test',
        ]);

        $this->postJson('/api/auth/register', [
            'name' => 'Penyusup Allowlist',
            'email' => 'calon.admin@example.com',
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ])->assertCreated();

        $user = User::query()->where('email', 'calon.admin@example.com')->firstOrFail();

        $this->assertSame(
            User::ROLE_MEMBER,
            $user->role,
            'Email di tabel admins tidak boleh menaikkan role akun baru.'
        );
    }
}
