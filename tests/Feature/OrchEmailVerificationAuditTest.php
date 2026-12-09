<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * ORCH-0652-RESEND/OTP — audit jalur verifikasi email yang ada.
 *
 * Keputusan Hans: TIDAK membangun OTP numerik baru. Yang ada adalah tautan
 * bertanda tangan (VerifyEmailNotification). Tes ini mengunci sifat-sifat yang
 * membuat tautan itu setara OTP: bertanda tangan, kedaluwarsa, dan dibatasi
 * laju saat dikirim ulang.
 */
class OrchEmailVerificationAuditTest extends TestCase
{
    use RefreshDatabase;

    private function unverifiedUser(): User
    {
        return User::factory()->unverified()->create([
            'email' => 'verifikasi.uji@gmail.com',
        ]);
    }

    private function signedUrl(User $user, ?\DateTimeInterface $expiry = null): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            $expiry ?? now()->addMinutes(60),
            ['id' => $user->getKey(), 'hash' => sha1($user->email)]
        );
    }

    public function test_signed_verification_link_verifies_the_email(): void
    {
        $user = $this->unverifiedUser();

        $this->get($this->signedUrl($user))
            ->assertRedirect(route('login'));

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_tampered_signature_is_rejected(): void
    {
        $user = $this->unverifiedUser();
        $url = $this->signedUrl($user);

        // Rusak signature tanpa mengubah id/hash.
        $tampered = preg_replace('/signature=[^&]+/', 'signature=deadbeef', $url);

        $this->get($tampered)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_expired_link_is_rejected(): void
    {
        $user = $this->unverifiedUser();

        $this->get($this->signedUrl($user, now()->subMinute()))->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    /**
     * Tautan verifikasi BUKAN OTP numerik: tidak ada kode pendek yang bisa
     * ditebak dalam isi email.
     */
    public function test_notification_contains_no_numeric_otp(): void
    {
        $user = $this->unverifiedUser();
        $mail = (new VerifyEmailNotification())->toMail($user);

        $this->assertStringContainsString('signature=', (string) $mail->actionUrl);

        $body = implode("\n", array_merge(
            (array) ($mail->introLines ?? []),
            (array) ($mail->outroLines ?? [])
        ));

        $this->assertDoesNotMatchRegularExpression('/\b\d{4,8}\b/', $body, 'Isi email memuat kode numerik pendek.');
    }

    /**
     * Guard: resend API dibatasi 3 kali per 5 menit saat verifikasi aktif.
     */
    public function test_resend_verification_is_rate_limited(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.delivery_configured' => true,
            'mail.from.address' => 'no-reply@dmi.example.com',
        ]);
        Mail::fake();

        $user = $this->unverifiedUser();
        $token = $user->createToken('uji')->plainTextToken;

        for ($i = 0; $i < 3; $i++) {
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->postJson('/api/auth/resend-verification')
                ->assertOk();
        }

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/resend-verification')
            ->assertStatus(429);
    }
}
