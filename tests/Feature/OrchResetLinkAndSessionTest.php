<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * ORCH-0652 — dua temuan HIGH re-audit (slice A/B) yang belum punya regresi.
 *
 * B-02: URL yang dibangun ResetPasswordNotification tidak cocok dengan route
 *       terdaftar `GET /reset-password/{token}` (notifikasi memakai
 *       `/reset-password?token=...`), sehingga tautan di email 404.
 * B-01: reset kata sandi tidak mencabut sesi web lama; cookie sesi yang sudah
 *       ada tetap terautentikasi sampai kedaluwarsa. Backend sedang memasang
 *       AuthenticateSession — tes ini harus FAIL sampai itu mendarat.
 */
class OrchResetLinkAndSessionTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'sesi.uji@gmail.com',
            'password' => 'SandiLamaYang123',
        ]);
    }

    /**
     * B-02 — URL notifikasi harus benar-benar bisa dibuka (200), bukan 404.
     */
    public function test_reset_notification_url_matches_a_registered_route(): void
    {
        $user = $this->user();
        $token = Password::broker()->createToken($user);

        $mail = (new ResetPasswordNotification($token))->toMail($user);
        $url = (string) $mail->actionUrl;

        $this->assertStringContainsString($token, $url, 'URL reset harus memuat token.');

        $parts = parse_url($url);
        $this->assertIsArray($parts);

        $requestPath = ($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');

        $this->get($requestPath)->assertOk();
    }

    /**
     * B-01 — sesi web lama harus mati setelah reset kata sandi.
     */
    public function test_old_web_session_is_revoked_after_password_reset(): void
    {
        $user = $this->user();
        $oldHash = (string) $user->getAuthPassword();

        $guard = Auth::guard('web');
        $sessionKey = $guard->getName();

        $oldSession = [
            $sessionKey => $user->getKey(),
            'password_hash_web' => $oldHash,
        ];

        // Sanity: sesi lama memang terautentikasi sebelum reset.
        $this->withSession($oldSession)->get('/akun')->assertOk();

        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
            'password_confirmation' => 'SandiBaruYang456',
        ])->assertRedirect();

        // Cookie sesi LAMA dipakai lagi: harus ditolak.
        $this->withSession($oldSession)
            ->get('/akun')
            ->assertRedirect('/masuk');
    }

    /**
     * B-01 (varian admin) — setel sandi sementara dari panel juga harus
     * mematikan sesi web lama target.
     */
    public function test_old_web_session_is_revoked_after_admin_password_reset(): void
    {
        $target = $this->user();
        $admin = User::factory()->admin()->create();

        $oldHash = (string) $target->getAuthPassword();
        $sessionKey = Auth::guard('web')->getName();

        $oldSession = [
            $sessionKey => $target->getKey(),
            'password_hash_web' => $oldHash,
        ];

        $this->actingAs($admin)
            ->post('/admin/akses/sandi', [
                'email' => $target->email,
                'password' => 'SandiSementara789',
                'password_confirmation' => 'SandiSementara789',
            ])
            ->assertSessionHasNoErrors();

        $this->withSession($oldSession)
            ->get('/akun')
            ->assertRedirect('/masuk');
    }

    /**
     * Guard: cookie remember-me lama (dari sebelum reset) juga tidak boleh
     * menghidupkan sesi baru.
     */
    public function test_old_remember_cookie_cannot_authenticate_after_reset(): void
    {
        $user = $this->user();
        $oldHash = (string) $user->getAuthPassword();
        $oldRemember = (string) $user->getRememberToken();

        $guard = Auth::guard('web');

        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SandiBaruYang456',
            'password_confirmation' => 'SandiBaruYang456',
        ])->assertRedirect();

        $recaller = $user->getKey().'|'.$oldRemember.'|'.$oldHash;

        $this->withCookie($guard->getRecallerName(), $recaller)
            ->get('/akun')
            ->assertRedirect('/masuk');
    }
}
