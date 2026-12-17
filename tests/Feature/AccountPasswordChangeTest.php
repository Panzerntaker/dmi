<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * S-03: ganti kata sandi mandiri dari portal akun + paksa ganti untuk
 * kata sandi sementara dari admin.
 *
 * F-03/F-04: helper @gmail.com di form daftar dan copy halaman verifikasi
 * yang jujur (tidak menjanjikan verifikasi manual admin yang tidak ada).
 */
class AccountPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private const CURRENT_PASSWORD = 'SandiLama123';

    private const NEW_PASSWORD = 'SandiBaru456';

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'password' => self::CURRENT_PASSWORD,
        ], $attributes));
    }

    private function payload(string $current, string $new, ?string $confirmation = null): array
    {
        return [
            'current_password' => $current,
            'password' => $new,
            'password_confirmation' => $confirmation ?? $new,
        ];
    }

    public function test_route_is_registered_with_expected_guards(): void
    {
        $this->assertTrue(Route::has('account.password'));

        $route = Route::getRoutes()->getByName('account.password');

        $this->assertContains('PATCH', $route->methods());
        $this->assertSame('akun/sandi', $route->uri());

        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth', $middleware);
        $this->assertContains('verified.if_enforced', $middleware);
        $this->assertContains('throttle:10,1', $middleware);
    }

    public function test_guest_cannot_change_a_password(): void
    {
        $user = $this->user();

        $this->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, self::NEW_PASSWORD))
            ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $user->fresh()->password));
    }

    public function test_user_can_change_password_and_current_session_stays_valid(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, self::NEW_PASSWORD))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password), 'Kata sandi baru tidak tersimpan.');
        $this->assertFalse(Hash::check(self::CURRENT_PASSWORD, $fresh->password), 'Kata sandi lama masih berlaku.');

        // Tanpa actingAs ulang: sesi yang sama harus tetap sah setelah cap
        // hash diperbarui.
        $this->get('/akun')
            ->assertOk()
            ->assertSee($user->email);
    }

    public function test_flagged_user_can_change_password_and_flag_is_cleared(): void
    {
        $user = $this->user(['must_change_password' => true]);
        $this->assertTrue($user->mustChangePassword());

        $this->actingAs($user)
            ->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, self::NEW_PASSWORD))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $fresh = $user->fresh();
        $this->assertFalse($fresh->must_change_password);
        $this->assertFalse($fresh->mustChangePassword());
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patch('/akun/sandi', $this->payload('SandiSalah123', self::NEW_PASSWORD))
            ->assertSessionHasErrors('current_password');

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $fresh->password));
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertFalse($fresh->must_change_password);
    }

    public function test_weak_password_is_rejected(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, 'pendek'))
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $user->fresh()->password));
    }

    public function test_same_password_is_rejected(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, self::CURRENT_PASSWORD))
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $user->fresh()->password));
    }

    public function test_api_tokens_are_revoked_and_remember_token_is_rotated(): void
    {
        $user = $this->user();
        $user->createToken('uji-lama');
        $oldRememberToken = $user->remember_token;

        $this->assertNotNull($oldRememberToken);
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());

        $this->actingAs($user)
            ->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, self::NEW_PASSWORD))
            ->assertSessionHasNoErrors();

        $fresh = $user->fresh();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertNotSame($oldRememberToken, $fresh->remember_token);
        $this->assertNotEmpty($fresh->remember_token);
    }

    public function test_middleware_redirects_flagged_user_off_other_pages_but_allows_account_and_logout(): void
    {
        // Middleware didaftarkan coordinator di bootstrap/app.php; untuk tes
        // ini dipasang manual ke grup web agar perilakunya terverifikasi.
        $this->app['router']->pushMiddlewareToGroup('web', EnsurePasswordChanged::class);

        $flagged = $this->user(['must_change_password' => true, 'email_verified_at' => null]);

        // Halaman web terautentikasi di luar /akun harus dialihkan ke portal.
        $this->actingAs($flagged)
            ->get('/katalog')
            ->assertRedirect(route('account'))
            ->assertSessionHas('status');

        // Halaman verifikasi tidak boleh memantulkan redirect balik ke /akun
        // (itu loop ketika verifikasi email sedang ditegakkan).
        $this->actingAs($flagged)
            ->get('/email/verifikasi')
            ->assertOk();

        // Area akun tetap boleh diakses dan menampilkan panel ganti sandi
        // beserta peringatan wajib-ganti.
        $this->actingAs($flagged)
            ->get('/akun')
            ->assertOk()
            ->assertSee('Ubah Kata Sandi')
            ->assertSee('Wajib ganti kata sandi');

        // Logout tetap boleh.
        $this->actingAs($flagged)
            ->post('/keluar')
            ->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_flagged_unverified_user_is_not_looped_when_verification_is_enforced(): void
    {
        $this->app['router']->pushMiddlewareToGroup('web', EnsurePasswordChanged::class);
        config([
            'mail.delivery_configured' => true,
            'app.url' => 'https://dharmasagi.example.com',
        ]);

        $flagged = $this->user(['must_change_password' => true, 'email_verified_at' => null]);

        // /akun diarahkan middleware verifikasi ke halaman verifikasi...
        $this->actingAs($flagged)
            ->get('/akun')
            ->assertRedirect(route('verification.notice'));

        // ...dan halaman verifikasi harus terbuka, bukan memantul ke /akun.
        $this->actingAs($flagged)
            ->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Verifikasi Email');
    }

    public function test_flagged_user_cannot_login_via_api_until_password_changed(): void
    {
        $user = $this->user(['must_change_password' => true]);

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => self::CURRENT_PASSWORD,
        ])
            ->assertStatus(403)
            ->assertJsonPath('mustChangePassword', true);

        $this->assertSame(
            0,
            DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count(),
            'API tidak boleh menerbitkan token untuk sandi sementara.'
        );

        // Jalur web tetap boleh login agar pengguna dapat membuka /akun/sandi.
        $this->post('/masuk', [
            'email' => $user->email,
            'password' => self::CURRENT_PASSWORD,
        ])->assertRedirect(route('account'));

        $this->actingAs($user->fresh())
            ->patch('/akun/sandi', $this->payload(self::CURRENT_PASSWORD, self::NEW_PASSWORD))
            ->assertSessionHasNoErrors();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ])
            ->assertOk()
            ->assertJsonStructure(['user', 'token']);
    }

    public function test_password_reset_clears_must_change_password(): void
    {
        $user = $this->user(['must_change_password' => true]);
        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_unflagged_user_can_access_other_pages_with_middleware_active(): void
    {
        $this->app['router']->pushMiddlewareToGroup('web', EnsurePasswordChanged::class);

        $user = $this->user(['must_change_password' => false, 'email_verified_at' => null]);

        $this->actingAs($user)
            ->get('/email/verifikasi')
            ->assertOk();
    }

    public function test_login_page_shows_gmail_hint_and_keeps_aria_tabs(): void
    {
        $this->get('/masuk')
            ->assertOk()
            ->assertSee('Pendaftaran akun baru hanya menerima email @gmail.com.')
            ->assertSee('aria-controls="authPanelLogin"', false)
            ->assertSee('aria-controls="authPanelRegister"', false)
            ->assertSee('role="tabpanel"', false)
            ->assertSee('aria-labelledby="authTabLogin"', false)
            ->assertSee('aria-labelledby="authTabRegister"', false);
    }

    public function test_verify_email_page_no_longer_promises_manual_admin_verification(): void
    {
        config(['mail.delivery_configured' => false]);

        $user = User::factory()->unverified()->create(['email' => 'belum.verif@gmail.com']);

        $this->actingAs($user)
            ->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Pengiriman email belum diaktifkan')
            ->assertSee('hubungi admisi bila memerlukan bantuan akses akun')
            ->assertSee('tetap belum terverifikasi')
            ->assertDontSee('diverifikasi secara manual oleh admin')
            ->assertDontSee('Kirim Ulang Tautan');
    }
}
