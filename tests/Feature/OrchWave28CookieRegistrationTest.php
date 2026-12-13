<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class OrchWave28CookieRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function account(): User
    {
        return User::factory()->create([
            'email' => 'cookie.w28@gmail.com',
            'password' => 'SandiCookieW28!',
        ]);
    }

    private function extractPow(string $html): array
    {
        $this->assertSame(1, preg_match('/data-reg-pow-challenge="([^"]+)"/', $html, $mCh), 'PoW challenge box must render for logged-in user.');
        $this->assertSame(1, preg_match('/data-reg-pow-difficulty="(\d+)"/', $html, $mDf), 'PoW difficulty must render.');
        $this->assertSame(1, preg_match('/name="_challenge_token" value="([^"]+)"/', $html, $mTk), 'PoW token input must render.');

        $challenge = $mCh[1];
        $bits = (int) $mDf[1];
        $nonce = null;
        for ($n = 0; $n < 20000000; $n++) {
            $candidate = str_pad(dechex($n), 8, '0', STR_PAD_LEFT).'00000000';
            $hash = hash('sha256', $challenge.$candidate);
            $binary = '';
            foreach (str_split(substr($hash, 0, (int) ceil($bits / 4))) as $char) {
                $binary .= str_pad(decbin((int) hexdec($char)), 4, '0', STR_PAD_LEFT);
            }
            if (substr($binary, 0, $bits) === str_repeat('0', $bits)) {
                $nonce = $candidate;
                break;
            }
        }
        $this->assertNotNull($nonce, 'PoW solver gagal menemukan nonce.');

        return ['_challenge_token' => $mTk[1], '_challenge_answer' => $nonce];
    }

    private function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Cookie W28',
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    public function test_real_cookie_login_then_web_registration_via_catalog_and_program(): void
    {
        $user = $this->account();

        // Login sungguhan lewat POST /masuk — TANPA actingAs().
        $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiCookieW28!',
        ])->assertRedirect('/akun');

        $this->assertNotNull(Auth::user(), 'Sesi cookie harus terautentikasi setelah POST /masuk nyata.');

        // Katalog memuat form modal + PoW bila login.
        $katalog = $this->get('/katalog')->assertOk();
        $this->assertStringContainsString('data-reg-pow-box', $katalog->getContent());

        // Halaman program memuat form + PoW; ekstrak dari HTML nyata lalu solve.
        $program = $this->get('/katalog/bi-analyst')->assertOk();
        $this->withoutRegistrationCaptcha();
        $captcha = $this->extractPow($program->getContent());

        $this->post('/daftar', $this->payload($user, $captcha))
            ->assertRedirect('/katalog/bi-analyst');

        $this->assertSame(1, Registration::query()->count(), 'Registrasi cookie-session harus tersimpan di DB, bukan terpental ke /masuk.');
        $this->assertSame((string) $user->uid, (string) Registration::query()->firstOrFail()->user_uid);
    }

    public function test_guest_captcha_json_is_401_and_guest_post_redirects_with_flash(): void
    {
        $this->withoutRegistrationCaptcha();

        // XHR/JSON: kontrak 401 JSON, bukan redirect HTML paksaan.
        $this->withHeaders(['Accept' => 'application/json'])
            ->getJson('/daftar/captcha')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $this->assertSame(0, Registration::query()->count());

        // Form biasa: redirect /masuk + flash status. Header JSON dari getJson
        // di atas masih menempel di test client, jadi reset eksplisit.
        $this->withHeaders(['Accept' => 'text/html']);
        $this->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Tamu W28',
            'email' => 'tamu.w28@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertRedirect('/masuk')->assertSessionHas('status', 'Masuk dulu untuk mendaftar.');

        $this->assertSame(0, Registration::query()->count());
    }
}
