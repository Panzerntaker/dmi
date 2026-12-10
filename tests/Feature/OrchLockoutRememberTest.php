<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\LoginLockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * ORCH-0652 — regresi lockout & remember-me untuk HEAD 8e8856f.
 *
 * 1. Remember-me E2E: login `remember=1` lalu sesi dibuang; cookie recaller
 *    saja harus bisa membuka /akun (200). Varian: setelah reset sandi, recaller
 *    lama harus mati (302).
 * 2. LoginLockout harus menerima nilai `until` yang tersimpan sebagai string
 *    (Cache driver non-array bisa mengembalikan string).
 * 4. Reset kata sandi lewat broker harus membuka kunci akun: login dengan
 *    sandi BARU langsung 200, bukan 429 sampai 10 menit.
 * 5. Guard lintas transport: 3 gagal API + 2 gagal web = terkunci di keduanya;
 *    sandi benar saat terkunci ditolak; percobaan saat terkunci tidak
 *    memperpanjang `until` dan tidak membuat ulang fail key.
 */
class OrchLockoutRememberTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email = 'ingat.aku@gmail.com'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => 'SandiLamaYang123',
        ]);
    }

    private function untilKey(string $email): string
    {
        return 'login-fail:'.sha1(strtolower(trim($email))).':until';
    }

    private function failKey(string $email): string
    {
        return 'login-fail:'.sha1(strtolower(trim($email)));
    }

    /**
     * Item 1 — remember-me harus bisa memulihkan sesi tanpa cookie sesi.
     */
    public function test_remember_me_authenticates_after_session_cookie_is_dropped(): void
    {
        $user = $this->user();

        $login = $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiLamaYang123',
            'remember' => '1',
        ]);
        $login->assertRedirect('/akun');

        $recaller = null;
        foreach ($login->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'remember_web_')) {
                $recaller = $cookie;
                break;
            }
        }

        $this->assertNotNull($recaller, 'Login remember=1 tidak mengirim cookie recaller.');

        // Buang sesi, pertahankan cookie recaller.
        $this->flushSession();
        Auth::forgetGuards();

        // Nilai cookie dari respons SUDAH terenkripsi EncryptCookies.
        // withCookie() akan mengenkripsinya sekali lagi (double-encrypt) dan
        // recaller jadi tidak valid sebelum middleware sempat berjalan.
        $this->withUnencryptedCookie($recaller->getName(), $recaller->getValue())
            ->get('/akun')
            ->assertOk();
    }

    /**
     * Item 1 (varian) — recaller lama tidak boleh hidup setelah reset sandi.
     */
    public function test_remember_me_cookie_is_dead_after_password_reset(): void
    {
        $user = $this->user();

        $login = $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiLamaYang123',
            'remember' => '1',
        ]);
        $login->assertRedirect('/akun');

        $recaller = null;
        foreach ($login->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'remember_web_')) {
                $recaller = $cookie;
                break;
            }
        }
        $this->assertNotNull($recaller);

        $token = Password::broker()->createToken($user);
        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
            'password_confirmation' => 'SandiBaruYang456',
        ])->assertRedirect(route('login'));

        $this->flushSession();
        Auth::forgetGuards();

        $this->withUnencryptedCookie($recaller->getName(), $recaller->getValue())
            ->get('/akun')
            ->assertRedirect('/masuk');
    }

    /**
     * Item 2 — `until` dari cache driver non-array bisa berupa string.
     */
    public function test_is_locked_accepts_a_string_until_value(): void
    {
        Cache::flush();
        $email = 'cache.string@gmail.com';

        Cache::put($this->untilKey($email), (string) (time() + 600), 3600);

        $this->assertTrue(LoginLockout::isLocked($email));
        $this->assertSame(time() + 600, LoginLockout::lockedUntil($email), 'Nilai string harus dinormalkan ke int.');
    }

    public function test_is_locked_still_accepts_int_and_rejects_expired_value(): void
    {
        Cache::flush();
        $email = 'cache.int@gmail.com';

        Cache::put($this->untilKey($email), time() + 600, 3600);
        $this->assertTrue(LoginLockout::isLocked($email));

        Cache::put($this->untilKey($email), time() - 1, 3600);
        $this->assertFalse(LoginLockout::isLocked($email));

        // null store / key hilang tidak boleh melempar atau mengunci.
        Cache::forget($this->untilKey($email));
        $this->assertFalse(LoginLockout::isLocked($email));

        config(['cache.default' => 'null']);
        $this->assertFalse(LoginLockout::isLocked('null.store@gmail.com'));
        $this->assertSame(0, LoginLockout::registerFailure('null.store@gmail.com'));
        config(['cache.default' => 'array']);
    }

    /**
     * Item 4 — reset sandi harus membuka kunci akun.
     */
    public function test_password_reset_clears_the_login_lockout(): void
    {
        $user = $this->user('buka.kunci@gmail.com');

        for ($i = 0; $i < LoginLockout::MAX_FAILURES; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'SandiSalahYang999',
            ])->assertStatus(422);
        }

        $this->assertTrue(LoginLockout::isLocked($user->email));

        $token = Password::broker()->createToken($user);
        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
            'password_confirmation' => 'SandiBaruYang456',
        ])->assertOk();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
        ])->assertOk()->assertJsonStructure(['user', 'token']);
    }

    /**
     * Item 5 — guard lintas transport (sudah hijau; dikunci sebagai regresi).
     */
    public function test_lockout_is_shared_across_web_and_api_and_not_extended_by_attempts(): void
    {
        $user = $this->user('lintas.transport@gmail.com');

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'SandiSalahYang999',
            ])->assertStatus(422);
        }

        for ($i = 0; $i < 2; $i++) {
            $this->post('/masuk', [
                'email' => $user->email,
                'password' => 'SandiSalahYang999',
            ])->assertSessionHasErrors('email');
        }

        $this->assertTrue(LoginLockout::isLocked($user->email), '3 gagal API + 2 gagal web harus mengunci akun.');

        $until = Cache::get($this->untilKey($user->email));
        $this->assertNotNull($until);
        $this->assertFalse(Cache::has($this->failKey($user->email)), 'Fail key harus dihapus saat kunci aktif.');

        // Sandi benar saat terkunci: ditolak di kedua transport.
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'SandiLamaYang123',
        ])->assertStatus(429);

        $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiLamaYang123',
        ])->assertSessionHasErrors('email');

        // Percobaan saat terkunci tidak memperpanjang `until` / membuat fail key.
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'SandiSalahLagi888',
        ])->assertStatus(429);

        $this->assertSame($until, Cache::get($this->untilKey($user->email)), 'until berubah karena percobaan saat terkunci.');
        $this->assertFalse(Cache::has($this->failKey($user->email)), 'fail key dibuat ulang saat terkunci.');
    }
}
