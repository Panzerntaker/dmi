<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * OPFOR120-05 [LOW] — remember-me Laravel tidak memutar `remember_token` saat
 * cookie recaller dipakai (`SessionGuard::userFromRecaller()` hanya memvalidasi
 * token DB + HMAC; rotasi hanya terjadi saat logout). Akibatnya nilai cookie
 * yang sama bisa direplay dari jar segar dan tetap 200 sampai kata sandi
 * berganti (TERBUKTI di scratch HTTP, `120-opfor-auth4`).
 *
 * Fix: di `BindSessionToPassword` (satu-satunya tempat yang sudah membedakan
 * `viaRemember()`), hop recaller yang lolos verifikasi memutar token:
 * token DB baru ditulis, dan cookie recaller respons membawa token baru.
 * Cookie lama dengan nilai sama kemudian tidak lagi cocok dengan DB.
 *
 * Pola E2E mengikuti `OrchLockoutRememberTest` item 1: nilai cookie dari
 * respons test-client sudah terenkripsi, jadi kirim ulang dengan
 * `withUnencryptedCookie()` (menghindari double-encrypt).
 */
class OrchRememberRotationTest extends TestCase
{
    use RefreshDatabase;

    private function loginWithRemember(User $user): array
    {
        $login = $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiLamaYang123',
            'remember' => '1',
        ]);
        $login->assertRedirect('/akun');

        foreach ($login->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'remember_web_')) {
                return [$cookie->getName(), $cookie->getValue()];
            }
        }

        $this->fail('Login remember=1 tidak mengirim cookie recaller.');
    }

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'rotasi.ingat@gmail.com',
            'password' => 'SandiLamaYang123',
        ]);
    }

    public function test_recaller_hop_rotates_remember_token_in_db_and_cookie(): void
    {
        $user = $this->user();
        [$name, $value] = $this->loginWithRemember($user);

        $tokenBefore = (string) $user->fresh()->getRememberToken();
        $this->assertNotSame('', $tokenBefore);

        // Buang sesi, pertahankan cookie recaller: hop recaller.
        $this->flushSession();
        Auth::forgetGuards();

        $hop = $this->withUnencryptedCookie($name, $value)->get('/akun');
        $hop->assertOk();

        $tokenAfter = (string) $user->fresh()->getRememberToken();
        $this->assertNotSame($tokenBefore, $tokenAfter, 'Token remember di DB harus berotasi pada hop recaller.');
        $this->assertNotSame('', $tokenAfter);

        // Cookie recaller pada respons hop harus membawa token BARU
        // (nilai di respons test-client sudah terenkripsi middleware, jadi
        // nilai mentahnya tidak bisa dibandingkan langsung; yang bisa
        // dipastikan: respons memang mengantrekan cookie recaller baru).
        $queued = false;
        foreach ($hop->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                $queued = true;
            }
        }
        $this->assertTrue($queued, 'Respons hop recaller harus mengantrekan cookie recaller baru.');
    }

    public function test_old_recaller_value_cannot_be_replayed_after_rotation(): void
    {
        $user = $this->user();
        [$name, $value] = $this->loginWithRemember($user);

        $this->flushSession();
        Auth::forgetGuards();

        // Hop legit pertama (memutar token).
        $this->withUnencryptedCookie($name, $value)->get('/akun')->assertOk();

        // Replay nilai cookie LAMA dari jar segar: harus mati.
        $this->flushSession();
        Auth::forgetGuards();

        $this->withUnencryptedCookie($name, $value)
            ->get('/akun')
            ->assertRedirect('/masuk');
    }
}
