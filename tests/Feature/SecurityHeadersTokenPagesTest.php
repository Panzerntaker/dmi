<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Halaman bertoken di URL (form reset + tautan verifikasi email) wajib
 * `Cache-Control: no-store` — salinan cache halaman memuat token reset
 * (input hidden) / menandai URL tautan bertanda tangan sebagai respons cache.
 * Wave-12 lane 3: SecurityHeaders dulu hanya match exact 'reset-password'.
 */
class SecurityHeadersTokenPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function assertNoStore(TestResponse $response): void
    {
        $this->assertStringContainsString(
            'no-store',
            (string) $response->headers->get('Cache-Control', ''),
            'Cache-Control harus memuat no-store.'
        );
    }

    public function test_reset_form_url_with_token_is_no_store(): void
    {
        $this->assertNoStore(
            $this->get('/reset-password/'.str_repeat('a', 64))->assertOk()
        );
    }

    public function test_email_verification_notice_is_no_store(): void
    {
        $user = User::factory()->unverified()->create();

        $this->assertNoStore(
            $this->actingAs($user)->get('/email/verifikasi')->assertOk()
        );
    }

    public function test_signed_email_verify_link_is_no_store(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'tautan.uji@gmail.com']);
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->getKey(),
            'hash' => sha1($user->email),
        ]);

        $this->assertNoStore($this->get($url)->assertRedirect(route('login')));
    }

    /** Guard: pola exact 'reset-password' lama tidak boleh hilang saat 'reset-password/*' ditambah. */
    public function test_post_reset_password_exact_route_stays_no_store(): void
    {
        $user = User::factory()->create(['email' => 'reset.uji@gmail.com']);
        $token = Password::broker()->createToken($user);

        $this->assertNoStore($this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SandiBaruUji1',
            'password_confirmation' => 'SandiBaruUji1',
        ])->assertRedirect());
    }
}
