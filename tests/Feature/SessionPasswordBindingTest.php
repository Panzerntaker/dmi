<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Penjaga dua perbaikan yang mudah hilang saat refactor.
 *
 * B-02: URL di email reset harus cocok dengan route terdaftar
 *       `GET /reset-password/{token}`. Bentuk `?token=` menghasilkan 404 dan
 *       membuat reset mustahil diselesaikan walau emailnya terkirim.
 *
 * B-01: sesi web lama harus mati saat kata sandi berganti. Di sini diperiksa
 *       juga bahwa middleware pengikat sesi benar-benar TERDAFTAR pada grup
 *       `web` — tanpa pendaftaran itu, reset kata sandi tidak mematikan sesi
 *       mana pun dan tidak ada test perilaku yang akan menangkapnya.
 */
class SessionPasswordBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_session_binding_middleware_is_registered_on_the_web_group(): void
    {
        $group = Route::getMiddlewareGroups()['web'] ?? [];

        $this->assertContains(
            \App\Http\Middleware\BindSessionToPassword::class,
            $group,
            'Middleware pengikat sesi-kata-sandi hilang dari grup web: sesi lama akan bertahan setelah reset.'
        );
    }

    public function test_notification_url_resolves_to_the_registered_reset_route(): void
    {
        $user = User::factory()->create(['email' => 'tautan.uji@gmail.com']);
        $token = Password::broker()->createToken($user);

        $url = (string) (new ResetPasswordNotification($token))->toMail($user)->actionUrl;

        $parts = parse_url($url);
        $this->assertIsArray($parts);
        $path = $parts['path'] ?? '';

        $this->assertStringContainsString('/reset-password/'.$token, $path, 'Token tidak berada di segmen path.');

        // Route benar-benar ada dan bisa dibuka (bukan hanya cocok string).
        $this->get($path.'?'.($parts['query'] ?? ''))->assertOk();
    }

    public function test_reset_url_follows_auth_resets_url_config(): void
    {
        config(['auth.resets.url' => 'https://dharmasagi.example.com/reset-password']);

        $user = User::factory()->create(['email' => 'tautan2@gmail.com']);
        $token = Password::broker()->createToken($user);

        $url = (string) (new ResetPasswordNotification($token))->toMail($user)->actionUrl;

        $this->assertStringStartsWith('https://dharmasagi.example.com/reset-password/', $url);
        $this->assertStringContainsString('?email='.urlencode('tautan2@gmail.com'), $url);
    }

    /**
     * AUTH380-01: sesi tersimpan yang TIDAK punya cap kata sandi (dibuat
     * sebelum middleware ini dipasang, mis. sesudah deploy) tidak boleh
     * diadopsi. Dulu cabang "cap belum ada" langsung menstempel dan lanjut,
     * sehingga sesi pra-deploy tetap 200 di /akun walau kata sandinya sudah
     * diganti (terbukti dengan probe).
     */
    public function test_stored_session_without_password_stamp_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'pra.deploy@gmail.com', 'password' => 'SandiLama12345']);
        $sessionKey = Auth::guard('web')->getName();

        // Kunci login ada (sesi peramban sungguhan), cap tidak ada.
        $legacy = [$sessionKey => $user->getKey()];

        $this->withSession($legacy)->get('/akun')->assertRedirect('/masuk');
    }

    public function test_session_with_matching_stamp_still_works(): void
    {
        $user = User::factory()->create(['email' => 'bercap@gmail.com', 'password' => 'SandiLama12345']);
        $sessionKey = Auth::guard('web')->getName();

        $session = [
            $sessionKey => $user->getKey(),
            'password_uid_web' => (string) $user->getKey(),
            'password_hash_web' => (string) $user->getAuthPassword(),
        ];

        $this->withSession($session)->get('/akun')->assertOk();
    }

    public function test_login_writes_the_stamp_so_the_next_request_passes(): void
    {
        $user = User::factory()->create(['email' => 'login.stamp@gmail.com', 'password' => 'SandiBenar12345']);

        $this->from('/masuk')->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiBenar12345',
        ])->assertRedirect('/akun');

        // Request berikutnya memakai sesi hasil login: harus lolos, bukan
        // ditolak sebagai "sesi tanpa cap".
        $this->get('/akun')->assertOk();
    }

    public function test_admin_password_reset_invalidates_existing_web_session(): void
    {
        $target = User::factory()->create([
            'email' => 'sesi.target@gmail.com',
            'password' => 'SandiLama12345',
        ]);
        $admin = User::factory()->admin()->create();

        $oldHash = (string) $target->getAuthPassword();
        $sessionKey = Auth::guard('web')->getName();
        $oldSession = [$sessionKey => $target->getKey(), 'password_hash_web' => $oldHash];

        // Sesi lama memang sah sebelum reset.
        $this->withSession($oldSession)->get('/akun')->assertOk();

        $this->actingAs($admin)
            ->post('/admin/akses/sandi', [
                'email' => $target->email,
                'current_password' => 'password',
                'password' => 'SandiBaruTemp99',
                'password_confirmation' => 'SandiBaruTemp99',
            ])
            ->assertSessionHasNoErrors();

        // Cookie sesi lama dipakai lagi: harus ditolak.
        $this->withSession($oldSession)->get('/akun')->assertRedirect('/masuk');
    }

    public function test_password_reset_still_leaves_a_fresh_login_working(): void
    {
        // Guard terhadap fix yang terlalu agresif: setelah reset, login baru
        // dengan kata sandi baru harus tetap berfungsi dan sesinya sah.
        $user = User::factory()->create([
            'email' => 'sesi.fresh@gmail.com',
            'password' => 'SandiLama12345',
        ]);

        $this->post('/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
            'password_confirmation' => 'SandiBaruYang456',
        ])->assertRedirect();

        $this->from('/masuk')->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
        ])->assertRedirect('/akun');

        $this->get('/akun')->assertOk();
    }
}
