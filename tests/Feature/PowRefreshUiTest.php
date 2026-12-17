<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * U-01 refresh UI:
 * - Pendaftaran (katalog + halaman program) memakai tombol/mekanisme refresh
 *   PoW lewat GET /daftar/captcha.
 * - Verifikasi sertifikat berdiri sendiri hanya memuat ulang halaman (tidak
 *   pernah memanggil endpoint pendaftaran) dan menampilkan masa berlaku token.
 */
class PowRefreshUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        Cache::flush();
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.challenge_legacy_ids' => false,
            'services.turnstile.miss_threshold' => 1,
            'services.turnstile.pow_bits' => 8,
        ]);
    }

    private function account(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }

    public function test_katalog_and_program_render_registration_pow_refresh_controls(): void
    {
        $user = $this->account('pow.refresh.katalog@example.com');

        $katalog = $this->actingAs($user)->get('/katalog')->assertOk()->getContent();
        $this->assertRegistrationPowRefreshMarkup($katalog, '/katalog');

        $program = $this->actingAs($user)->get('/katalog/bi-analyst')->assertOk()->getContent();
        $this->assertRegistrationPowRefreshMarkup($program, '/katalog/bi-analyst');
    }

    private function assertRegistrationPowRefreshMarkup(string $html, string $page): void
    {
        $this->assertStringContainsString('data-reg-pow-box', $html, $page.' harus memuat kotak PoW pendaftaran.');
        $this->assertStringContainsString('data-reg-pow-refresh', $html, $page.' harus memuat tombol refresh CAPTCHA.');
        $this->assertStringContainsString('Muat ulang CAPTCHA', $html, $page.' harus memuat label tombol Indonesia.');
        $this->assertStringContainsString('data-reg-pow-challenge="', $html, $page.' harus memuat challenge PoW.');
        $this->assertStringContainsString('data-reg-pow-difficulty="', $html, $page.' harus memuat difficulty PoW.');
        $this->assertStringContainsString('name="_challenge_token"', $html, $page.' harus memuat token tersembunyi.');
        $this->assertStringContainsString('name="_challenge_answer"', $html, $page.' harus memuat jawaban tersembunyi.');
        $this->assertStringContainsString('js/reg-pow-boot.js', $html, $page.' harus memuat skrip refresh PoW.');
        $this->assertStringContainsString('js/pow-solver.js', $html, $page.' harus memuat solver PoW.');
    }

    public function test_daftar_captcha_requires_auth_and_returns_expected_pow_json(): void
    {
        $this->getJson('/daftar/captcha')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $user = $this->account('pow.refresh.endpoint@example.com');
        $response = $this->actingAs($user)
            ->getJson('/daftar/captcha')
            ->assertOk()
            ->assertJsonPath('mode', 'pow')
            ->assertJsonStructure(['mode', 'challenge', 'difficulty', 'token', 'prompt']);

        $json = $response->json();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $json['challenge']);
        $this->assertIsInt($json['difficulty']);
        $this->assertGreaterThanOrEqual(8, $json['difficulty']);
        $this->assertNotEmpty($json['token']);

        // Payload token adalah base64url(JSON) sebelum tanda titik; `exp` harus
        // sekitar 10 menit ke depan dan `uid` milik user yang login.
        [$payload] = explode('.', (string) $json['token'], 2) + [1 => ''];
        $payload = strtr($payload, '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $decoded = json_decode((string) base64_decode($payload, true), true);

        $this->assertIsArray($decoded, 'Payload token captcha harus JSON base64url.');
        $this->assertGreaterThan(time() + 540, (int) ($decoded['exp'] ?? 0));
        $this->assertLessThanOrEqual(time() + 605, (int) ($decoded['exp'] ?? 0));
        $this->assertSame(sha1((string) $user->uid), (string) ($decoded['uid'] ?? ''));
    }

    public function test_registration_pow_script_refreshes_through_captcha_endpoint(): void
    {
        $js = (string) file_get_contents(public_path('js/reg-pow-boot.js'));

        $this->assertStringContainsString("var CAPTCHA_URL = '/daftar/captcha';", $js);
        $this->assertStringContainsString("credentials: 'same-origin'", $js);
        $this->assertStringContainsString("'Accept': 'application/json'", $js);
        $this->assertStringContainsString('credentials', $js);
        $this->assertStringContainsString('decodeExpiry', $js);
        $this->assertStringContainsString("split('.')", $js);
        $this->assertStringContainsString('data-reg-pow-refresh', $js);
        $this->assertStringContainsString('requestSubmit', $js);
        $this->assertStringContainsString('solveAsync', $js);
        $this->assertStringContainsString('Gagal memuat ulang CAPTCHA', $js);
        $this->assertStringContainsString('unlockSubmit();', $js);
    }

    public function test_verification_challenge_offers_reload_control_without_registration_captcha(): void
    {
        // Lookup pertama menaikkan hitungan miss; lookup kedua memicu challenge
        // fallback PoW (Turnstile tidak dikonfigurasi di test ini).
        $this->get('/verifikasi?cert=DMI-BNSP-2026-ZZ-0001')->assertOk();
        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')
            ->assertOk()
            ->assertSee('data-verify-challenge-box', false)
            ->assertSee('data-pow-box', false)
            ->assertSee('data-pow-refresh', false)
            ->assertSee('Muat ulang CAPTCHA', false)
            ->assertSee('data-pow-expiry', false)
            ->assertSee('name="_challenge_token"', false)
            ->assertSee('name="_challenge_answer"', false)
            ->getContent();

        $this->assertStringContainsString('data-pow-challenge="', $html);
        $this->assertStringContainsString('data-pow-difficulty="', $html);
        $this->assertStringContainsString('js/pow-boot.js', $html);
        $this->assertStringNotContainsString('/daftar/captcha', $html, 'Halaman verifikasi tidak boleh mereferensikan endpoint captcha pendaftaran.');

        // Sumber JS verifikasi tidak boleh memanggil endpoint pendaftaran.
        $powJs = (string) file_get_contents(public_path('js/pow-boot.js'));
        $this->assertStringNotContainsString('/daftar/captcha', $powJs);
        $this->assertStringNotContainsString('fetch(', $powJs);
        $this->assertStringContainsString('data-pow-refresh', $powJs);
        $this->assertStringContainsString('window.location.reload()', $powJs);
        $this->assertStringContainsString('decodeExpiry', $powJs);

        // Markup sumber tetap memuat kontrol reload walau challenge tidak bisa
        // dipicu di lingkungan tertentu.
        $view = (string) file_get_contents(resource_path('views/site/verifikasi.blade.php'));
        $this->assertStringContainsString('data-pow-refresh', $view);
        $this->assertStringContainsString('data-pow-expiry', $view);
        $this->assertStringNotContainsString('/daftar/captcha', $view);
    }
}
