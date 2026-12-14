<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationEnrolledNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\PasswordResetAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OrchWave40EmailLegalHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function renderMail(object $notification): string
    {
        $message = $notification->toMail(new class
        {
            public ?string $display_name = null;

            public ?string $name = null;

            public ?string $email = null;
        });

        return $message->render();
    }

    public function test_verify_email_greeting_escapes_markdown_link_from_display_name(): void
    {
        $user = User::factory()->unverified()->create([
            'display_name' => '[Klik Hadiah](https://evil.test)',
            'email' => 'w40md1@gmail.com',
        ]);

        $html = (new VerifyEmailNotification($user))->toMail($user)->render();

        $this->assertStringNotContainsString('<a href="https://evil.test"', $html);
        $this->assertStringNotContainsString('>Klik Hadiah</a>', $html);
    }

    public function test_reset_email_greeting_escapes_markdown_link_from_display_name(): void
    {
        $user = User::factory()->create([
            'display_name' => '[Klik Hadiah](https://evil.test) **bold**',
            'email' => 'w40md2@gmail.com',
        ]);

        $html = (new ResetPasswordNotification('token-rahasia'))->toMail($user)->render();

        $this->assertStringNotContainsString('<a href="https://evil.test"', $html);
        $this->assertStringNotContainsString('<strong>bold</strong>', $html);
    }

    public function test_enrolled_email_escapes_markdown_in_program_and_name(): void
    {
        $html = (new RegistrationEnrolledNotification(
            'REG-W40MD',
            '[Klik](https://evil.test)',
            '[Program](https://evil.test)',
            '[Batch](https://evil.test)',
            '[Ruang](https://evil.test)',
            '2027-01-10',
            '2027-01-12',
        ))->toMail(new class
        {
            public ?string $email = null;
        })->render();

        $this->assertStringNotContainsString('<a href="https://evil.test"', $html);
    }

    public function test_is_public_url_rejects_obfuscated_loopback_and_internal_hosts(): void
    {
        $blocked = [
            'http://localhost.',
            'http://app.localhost.',
            'http://foo.local.',
            'http://2130706433',
            'http://0177.0.0.1',
            'http://0x7f000001',
            'http://127.1',
            'http://0',
            'http://%6c%6f%63%61%6c%68%6f%73%74',
            'http://foo%2elocal',
            'http://127.0.0.1.nip.io',
            'http://192.168.1.1.sslip.io',
        ];
        foreach ($blocked as $url) {
            $this->assertFalse(PasswordResetAvailability::isPublicUrl($url), "harus ditolak: {$url}");
        }

        $this->assertTrue(PasswordResetAvailability::isPublicUrl('https://dharmasagi.id'));
        $this->assertTrue(PasswordResetAvailability::isPublicUrl('https://www.dharmasagi.id'));
    }

    public function test_web_verification_notice_hides_resend_when_app_url_not_public(): void
    {
        config([
            'mail.delivery_configured' => true,
            'app.url' => 'http://100.79.26.53',
        ]);

        $user = User::factory()->unverified()->create(['email' => 'w40webgate@gmail.com']);

        $res = $this->actingAs($user)->get('/email/verifikasi');
        $res->assertOk();
        $res->assertViewHas('verificationAvailable', false);
    }

    public function test_web_resend_refuses_when_app_url_not_public(): void
    {
        config([
            'mail.delivery_configured' => true,
            'app.url' => 'http://100.79.26.53',
        ]);
        Notification::fake();

        $user = User::factory()->unverified()->create(['email' => 'w40webresend@gmail.com']);

        $this->actingAs($user)->post('/email/verifikasi/kirim-ulang')
            ->assertRedirect();

        Notification::assertNothingSent();
    }
}
