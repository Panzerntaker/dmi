<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Regresi TIMING-ENUM-FORGOT.
 *
 * Jalur "email terdaftar" dulu membuat token + mengirim email DI DALAM request,
 * sehingga responsnya ~50 ms lebih lambat daripada email asing — selisih konstan
 * yang cukup untuk menyimpulkan keberadaan akun. Pengiriman kini ditunda ke fase
 * terminate (`defer()`), jadi jalur request-nya setara.
 */
class ForgotPasswordDeferralTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Jangan tambahkan 400 ms per request ke durasi suite.
        config(['dmi.forgot_response_floor_ms' => 10]);

        // Tes ini menguji jalur "tautan BISA dikirim": mailer dianggap aktif dan
        // APP_URL memakai domain publik. Bila reset tidak tersedia, controller
        // sengaja tidak memanggil broker sama sekali (lihat
        // PasswordResetAvailability + OrchPasswordResetAvailabilityTest).
        config([
            'mail.delivery_configured' => true,
            'app.url' => 'https://dharmasagi.example.com',
            'auth.resets.url' => 'https://dharmasagi.example.com/reset-password',
        ]);
    }

    public function test_notification_is_deferred_instead_of_sent_inline(): void
    {
        Notification::fake();

        $user = User::factory()->create(['email' => 'defer.reset@example.com']);

        // Panggil langsung seperti broker melakukannya saat email ditemukan.
        $user->sendPasswordResetNotification('token-uji');

        // Inti perbaikan: TIDAK ada email pada jalur request.
        Notification::assertNothingSent();

        // Fase terminate menjalankan callback yang ditunda.
        $this->app->make(DeferredCallbackCollection::class)->invoke();

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_api_forgot_password_returns_identical_body_for_known_and_unknown_email(): void
    {
        Notification::fake();

        User::factory()->create(['email' => 'ada.akun@example.com']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'ada.akun@example.com']);
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada@example.com']);

        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
    }

    public function test_web_forgot_password_returns_identical_flash_for_known_and_unknown_email(): void
    {
        Notification::fake();

        User::factory()->create(['email' => 'ada.web@example.com']);

        $known = $this->post('/lupa-password', ['email' => 'ada.web@example.com']);
        $unknown = $this->post('/lupa-password', ['email' => 'tidak.ada.web@example.com']);

        $message = 'Jika alamat email terdaftar, tautan reset kata sandi telah dikirim.';
        $known->assertRedirect()->assertSessionHas('status', $message);
        $unknown->assertRedirect()->assertSessionHas('status', $message);
    }

    public function test_deferred_callback_runs_only_for_successful_responses(): void
    {
        Notification::fake();

        $user = User::factory()->create(['email' => 'status.test@example.com']);

        $this->app->make(DeferredCallbackCollection::class)->invokeWhen(fn () => false);
        $user->sendPasswordResetNotification('token-uji');
        $this->app->make(DeferredCallbackCollection::class)->invokeWhen(fn () => false);

        Notification::assertNothingSent();
    }
}
