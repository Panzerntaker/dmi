<?php

namespace Tests\Feature;

use App\Jobs\SendVerificationEmailJob;
use App\Models\User;
use App\Notifications\RegistrationEnrolledNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\MailBudget;
use App\Support\PasswordResetAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OrchWave39EmailTemplateAndUrlGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_url_helper_rejects_localhost_local_internal_and_ips(): void
    {
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('http://localhost:5000'));
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('http://sub.localhost/verify'));
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('http://100.79.26.53'));
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('http://127.0.0.1:8000'));
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('https://tuk.local'));
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('https://tuk.internal'));
        $this->assertFalse(PasswordResetAvailability::isPublicUrl('javascript:alert(1)'));
        $this->assertTrue(PasswordResetAvailability::isPublicUrl('https://dharmasagi.id'));
    }

    public function test_verification_job_refuses_and_refunds_when_app_url_is_localhost_or_private_ip(): void
    {
        config([
            'mail.delivery_configured' => true,
            'dmi.mail_daily_budget' => 10,
        ]);

        foreach (['http://localhost:5000', 'http://100.79.26.53'] as $badUrl) {
            config(['app.url' => $badUrl]);

            $user = User::factory()->unverified()->create([
                'email' => 'guard.'.md5($badUrl).'@gmail.com',
            ]);

            $budget = app(MailBudget::class);
            $token = $budget->reserve();
            $this->assertNotNull($token);
            $usedBefore = $budget->used();

            Notification::fake();
            (new SendVerificationEmailJob((int) $user->getKey(), $token))
                ->handle($budget, app(PasswordResetAvailability::class));

            Notification::assertNothingSent();
            $this->assertSame($usedBefore - 1, $budget->used(), "Budget harus direfund 1x saat APP_URL={$badUrl}");
        }
    }

    public function test_enrolled_notification_never_outputs_localhost_or_private_ip_url(): void
    {
        config(['app.url' => 'http://localhost:5000']);

        $user = User::factory()->create(['display_name' => 'Ahmad Uji', 'email' => 'ahmad.uji@gmail.com']);
        $notification = new RegistrationEnrolledNotification(
            'DMI-REG-202612-BI-TEST0001',
            'Ahmad Uji',
            'Business Intelligence Analyst',
            '12-13 Des 2026',
            'Lab TUK Bantargebang',
            '2026-12-12',
            '2026-12-13',
        );

        $mail = $notification->toMail($user);
        $this->assertNull($mail->actionUrl);

        $html = (string) $mail->render();
        $this->assertStringNotContainsString('localhost', strtolower($html));
        $this->assertStringNotContainsString('100.79.26.53', $html);
        $this->assertStringContainsString('PT. Dharma Masagi Indonesia', $html);
    }

    public function test_all_three_notifications_render_indonesian_copy_with_dmi_contact_and_no_english_vendor_boilerplate(): void
    {
        config([
            'app.url' => 'https://dharmasagi.example.com',
            'auth.resets.url' => 'https://dharmasagi.example.com/reset-password',
        ]);

        $user = User::factory()->create(['display_name' => 'Ahmad Uji', 'email' => 'ahmad.uji@gmail.com']);

        $cases = [
            new VerifyEmailNotification(),
            new ResetPasswordNotification('tok-uji-123456'),
            new RegistrationEnrolledNotification(
                'DMI-REG-202612-BI-TEST0002',
                'Ahmad Uji',
                'Digital Marketing Specialist',
                '23-24 Jan 2027',
                'Online',
                '2027-01-23',
                '2027-01-24',
            ),
        ];

        foreach ($cases as $notification) {
            $html = (string) $notification->toMail($user)->render();
            foreach (['Hello!', 'Regards,', "If you're having trouble", 'All rights reserved', 'localhost', 'leadstack'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html);
            }
            $this->assertStringContainsString('Halo, Ahmad Uji,', $html);
            $this->assertStringContainsString('Hormat kami,', $html);
            $this->assertStringContainsString('PT. Dharma Masagi Indonesia', $html);
            $this->assertStringContainsString('dharmamasagi@gmail.com', $html);
            $this->assertStringContainsString('subcopy-url', $html);
        }
    }
}
