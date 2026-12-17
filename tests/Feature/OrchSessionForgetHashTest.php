<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Kontrak `BindSessionToPassword::forgetCurrentHash()` (batch memo hash).
 *
 * Middleware men-memo hash kata sandi per-request pada
 * `$request->attributes['dmi.password_hash.{id}']`. Bila kata sandi berubah
 * di TENGAH request, memo lama harus dibuang supaya `storeIfAuthenticated()`
 * sesudah respons menulis cap hash BARU — bukan memo basi.
 *
 * Dua sisi kontrak yang dijaga di sini:
 *  1. Sesi yang sedang berjalan TETAP terautentikasi setelah kata sandinya
 *     diubah lewat jalur yang memang mempertahankan sesi admin
 *     (`setTemporaryPassword` untuk diri sendiri): cap diperbarui ke hash
 *     baru, bukan logout palsu di request berikutnya.
 *  2. Sesi web KEDUA milik akun yang sama (cap lama) mati pada request
 *     berikutnya.
 *
 * Catatan soal form reset web: `Web\AuthController::resetPassword()`
 * SENGAJA mengakhiri sesi yang dipakai untuk reset bila pemilik sesi ==
 * pemilik akun yang direset (logout + invalidate). Jadi untuk jalur itu
 * "sesi yang sedang jalan tetap hidup" TIDAK berlaku — yang berlaku adalah
 * sesi tersebut berakhir. Test kedua mengunci perilaku as-built itu supaya
 * tidak berubah diam-diam saat refactor.
 */
class OrchSessionForgetHashTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_changing_own_temporary_password_keeps_current_session_but_kills_other_session(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'admin.sendiri@gmail.com',
            'password' => 'SandiAdmin12345',
        ]);

        $oldHash = (string) $admin->getAuthPassword();
        $sessionKey = Auth::guard('web')->getName();

        // Sesi KEDUA milik admin yang sama, dibuat dari cap sebelum perubahan.
        $otherSession = [
            $sessionKey => $admin->getKey(),
            'password_hash_web' => $oldHash,
        ];

        // Login admin lewat form web sungguhan supaya sesi + cap tercipta
        // seperti di peramban (actingAs tidak meniru cap sesi tersimpan).
        $this->from('/masuk')->post('/masuk', [
            'email' => $admin->email,
            'password' => 'SandiAdmin12345',
        ])->assertRedirect(route('admin.dashboard'));

        $this->get('/admin')->assertOk();

        // Admin menyetel kata sandi sementara untuk DIRINYA SENDIRI melalui
        // sesi yang sedang berjalan. Di sinilah forgetCurrentHash bekerja:
        // tanpa pembuangan memo, cap sesi ini ditulis ulang dengan hash LAMA
        // oleh storeIfAuthenticated() sesudah respons.
        $this->post('/admin/akses/sandi', [
            'email' => $admin->email,
            'current_password' => 'SandiAdmin12345',
            'password' => 'SandiSementara99',
            'password_confirmation' => 'SandiSementara99',
        ])->assertSessionHasNoErrors();

        $this->assertNotSame($oldHash, (string) $admin->fresh()->getAuthPassword());

        // Sisi 1: sesi yang sedang berjalan TETAP terautentikasi (cap sudah
        // diperbarui ke hash baru). Gagal di sini berarti memo lama dipakai
        // dan pengguna ter-logout palsu pada request berikutnya.
        $this->get('/admin')->assertOk();
        $this->get('/akun')->assertOk();

        // Sisi 2: sesi kedua dengan cookie/cap lama harus mati.
        $this->withSession($otherSession)->get('/akun')->assertRedirect('/masuk');
    }

    public function test_web_self_reset_terminates_the_executing_session(): void
    {
        $user = User::factory()->create([
            'email' => 'reset.sendiri@gmail.com',
            'password' => 'SandiLamaYang123',
        ]);

        // Login lewat form web, lalu reset kata sandi sendiri dalam sesi yang
        // sama. Berbeda dengan setTemporaryPassword admin, jalur ini memang
        // mengakhiri sesi yang dipakai untuk reset (lihat docblock kelas).
        $this->from('/masuk')->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiLamaYang123',
        ])->assertRedirect('/akun');

        $this->get('/akun')->assertOk();

        $this->post('/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
            'password_confirmation' => 'SandiBaruYang456',
        ])->assertRedirect(route('login'));

        // Sesi yang dipakai untuk reset sudah berakhir: request berikutnya
        // tidak lagi terautentikasi (bukan sesi baru hasil adopsi actingAs).
        $this->get('/akun')->assertRedirect('/masuk');
    }
}
