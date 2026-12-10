<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ORCH-0652 / batch D — reset kata sandi yang jujur saat email tidak mungkin
 * berangkat.
 *
 * Kondisi produksi: MAIL_MAILER=log, LOG_LEVEL=warning. `Password::sendResetLink`
 * tetap menulis baris `password_reset_tokens`, padahal emailnya tidak pernah
 * terkirim dan isinya tidak tercatat. Tautan reset juga dibangun dari
 * `auth.resets.url` = APP_URL + /reset-password, dengan APP_URL berupa IP
 * internal.
 *
 * Ekspektasi: FAIL di 75d7ec7, PASS setelah fix 7269.
 */
class OrchPasswordResetAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Jangan biarkan ambang 400 ms memperlambat tes.
        config(['dmi.forgot_response_floor_ms' => 10]);
    }

    private function user(): User
    {
        return User::factory()->create(['email' => 'reset.uji@example.com']);
    }

    private function tokensFor(string $email): int
    {
        return DB::table('password_reset_tokens')->where('email', $email)->count();
    }

    public function test_forgot_password_does_not_create_a_token_when_delivery_is_not_configured(): void
    {
        config(['mail.delivery_configured' => false]);
        $this->user();

        $this->postJson('/api/auth/forgot-password', ['email' => 'reset.uji@example.com'])
            ->assertOk();

        $this->assertSame(0, DB::table('password_reset_tokens')->count(), 'Token tidak boleh dibuat bila email tidak mungkin dikirim.');
    }

    public function test_forgot_password_response_carries_password_reset_available_false(): void
    {
        config(['mail.delivery_configured' => false]);
        $this->user();

        $this->postJson('/api/auth/forgot-password', ['email' => 'reset.uji@example.com'])
            ->assertOk()
            ->assertJsonPath('passwordResetAvailable', false);
    }

    /**
     * Flag ini konstan per instalasi, bukan per email: email terdaftar dan asing
     * harus mendapat nilai yang sama supaya tidak menjadi oracle akun.
     */
    public function test_password_reset_available_flag_does_not_depend_on_the_email(): void
    {
        config(['mail.delivery_configured' => false]);
        $this->user();

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'reset.uji@example.com']);
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada@example.com']);

        $this->assertSame($known->json('passwordResetAvailable'), $unknown->json('passwordResetAvailable'));
    }

    public function test_web_forgot_password_does_not_create_a_token_when_delivery_is_not_configured(): void
    {
        config(['mail.delivery_configured' => false]);
        $this->user();

        $this->from('/lupa-password')
            ->post('/lupa-password', ['email' => 'reset.uji@example.com'])
            ->assertRedirect();

        $this->assertSame(0, $this->tokensFor('reset.uji@example.com'));
    }

    /**
     * APP_URL berupa IP internal: walau mailer disetel, tautan reset tidak bisa
     * dipakai publik. Jangan buat token yang tak bisa dikirim; nyatakan lewat
     * flag.
     */
    public function test_internal_ip_reset_url_does_not_yield_a_reset_token(): void
    {
        config([
            'mail.delivery_configured' => true,
            'app.url' => 'http://100.79.26.53',
            'auth.resets.url' => 'http://100.79.26.53/reset-password',
        ]);
        $this->user();

        $this->postJson('/api/auth/forgot-password', ['email' => 'reset.uji@example.com'])
            ->assertOk()
            ->assertJsonPath('passwordResetAvailable', false);

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_lupa_password_page_stops_promising_email_when_unavailable(): void
    {
        config(['mail.delivery_configured' => false]);

        $this->get('/lupa-password')
            ->assertOk()
            ->assertDontSee('Tautan reset berlaku 60 menit');
    }

    /**
     * Guard: saat mailer benar-benar dikonfigurasi, token tetap dibuat supaya
     * alur reset tidak ikut mati. (LULUS juga di HEAD; mengunci fix agar tidak
     * mematikan jalur yang sah.)
     */
    public function test_token_is_still_created_when_delivery_is_configured(): void
    {
        config([
            'mail.delivery_configured' => true,
            'app.url' => 'https://dharmasagi.example.com',
            'auth.resets.url' => 'https://dharmasagi.example.com/reset-password',
        ]);
        $user = $this->user();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('passwordResetAvailable', true);
        // Broker kini job antrean database (LANE AUTH #1) — token lahir di worker.
        config(['queue.default' => 'database']);
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);

        $this->assertSame(1, $this->tokensFor($user->email));
    }
}
