<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REGRESI 101-04 — baris allowlist yatim `super-admin-bootstrap` bisa
 * dicabut lewat API DELETE (204) padahal web menolaknya.
 *
 * Web destroyAdmin() punya guard literal: uid === 'super-admin-bootstrap'
 * ditolak dengan session error, baris tetap. Api/AdminController::destroy()
 * hanya punya self-guard (uid pemanggil), tanpa guard literal — jadi
 * DELETE /api/admins/super-admin-bootstrap -> 204, baris hilang.
 * Kunci regresi: baris yatim yang lahir lewat panel web (email tak dikenal
 * + uid manual) TIDAK boleh bisa lenyap lewat jalur API mana pun; web dan
 * API harus sepakat soal uid bootstrap.
 *
 * Urutan diuji persis seperti PoC 101 Q3: yatim dibuat via web, DELETE web
 * ditolak (baris tetap — guard ini memang sudah benar, dipertahankan
 * sebagai kontrol internal), lalu DELETE API adalah titik regresinya.
 *
 * Ekspektasi: FAIL di HEAD 647b056 (API 204 + baris hilang), PASS pasca-fix
 * (API menolak uid bootstrap sama seperti web; status penolakan mana pun
 * 403/422 yang masuk akal, baris WAJIB tetap).
 */
class OrchBootstrapAdminApiDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_delete_cannot_remove_bootstrap_orphan_allowlist_row(): void
    {
        $admin = User::factory()->admin()->create();

        // wave-13: jalur web membuat yatim (email tak dikenal + uid manual)
        // ditutup — setup kini langsung membuat baris yatim seperti keadaan
        // prod nyata. Assertion regresi API tidak berubah.
        Admin::query()->create([
            'uid' => 'super-admin-bootstrap',
            'email' => 'yatim-bootstrap@example.com',
            'label' => 'Yatim Uji',
            'added_by' => 'setup-test',
        ]);
        $this->assertTrue(
            Admin::query()->where('uid', 'super-admin-bootstrap')->exists(),
            'Setup gagal: baris yatim tidak lahir lewat panel web.'
        );

        // Kontrol: DELETE web memang menolak (guard literal sudah ada).
        $this->actingAs($admin)->delete('/admin/akses/super-admin-bootstrap', [
            'current_password' => 'password',
        ]);
        $this->assertTrue(
            Admin::query()->where('uid', 'super-admin-bootstrap')->exists(),
            'DELETE web harus tetap ditolak; baris bootstrap tidak boleh lenyap.'
        );

        // Regresi: DELETE API tidak boleh 204 dan tidak boleh menghapus baris.
        $response = $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/admins/super-admin-bootstrap');

        $this->assertNotSame(204, $response->status(), 'API DELETE uid bootstrap dibalas 204 (101-04).');
        $this->assertTrue(
            Admin::query()->where('uid', 'super-admin-bootstrap')->exists(),
            'Baris allowlist bootstrap dihapus lewat API (101-04).'
        );
    }

    /**
     * Guard: cabut admin biasa lewat API tetap berfungsi (204 + baris hilang
     * + role turun), supaya fix 101-04 tidak mematikan jalur sah.
     */
    public function test_api_delete_still_works_for_regular_allowlist_row(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->admin()->create(['email' => 'target.cabut@example.com']);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/admins/'.$target->uid)
            ->assertNoContent();

        $this->assertFalse(Admin::query()->where('uid', $target->uid)->exists());
        $this->assertSame(User::ROLE_MEMBER, $target->fresh()->role);
    }
}
