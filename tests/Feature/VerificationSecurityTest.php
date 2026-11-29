<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\User;
use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VerificationSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_mask_holder_name_formats_single_and_multiword_names(): void
    {
        /** @var VerificationSecurityService $svc */
        $svc = app(VerificationSecurityService::class);

        $this->assertSame('Hans P****', $svc->maskHolderName('Hans Pratama'));
        $this->assertSame('Rani K****', $svc->maskHolderName('Rani Kusumawardhani'));
        $this->assertSame('Siti N**** R****', $svc->maskHolderName('Siti Nur Rahma'));
        $this->assertSame('A****', $svc->maskHolderName('Adi'));
        $this->assertSame('Su****', $svc->maskHolderName('Sukarno'));
    }

    public function test_web_verification_masks_anonymous_and_member_lookups_but_unmasks_for_admin(): void
    {
        $anonHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('Hans P****', $anonHtml);
        $this->assertStringContainsString('Privasi UU PDP', $anonHtml);
        $this->assertStringNotContainsString('Hans Pratama', $anonHtml);

        // Akun peserta biasa (non-admin) tetap mendapat nama disamarkan agar tidak bisa bypass via daftar akun.
        $member = User::factory()->create();
        $memberHtml = $this->actingAs($member)->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('Hans P****', $memberHtml);
        $this->assertStringNotContainsString('Hans Pratama', $memberHtml);

        // Admin melihat nama lengkap utuh.
        $admin = User::factory()->admin()->create();
        $adminHtml = $this->actingAs($admin)->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('Hans Pratama', $adminHtml);
        $this->assertStringNotContainsString('Hans P****', $adminHtml);

        // Opsi config mask_holder=false mengembalikan nama utuh ke publik.
        config(['services.turnstile.mask_holder' => false]);
        $unmaskedHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('Hans Pratama', $unmaskedHtml);
    }

    public function test_web_verification_triggers_turnstile_after_five_misses_and_clears_when_solved(): void
    {
        config([
            'services.turnstile.site_key' => 'test-turnstile-site-key',
            'services.turnstile.secret_key' => 'test-turnstile-secret-key',
            'services.turnstile.miss_threshold' => 5,
        ]);

        Http::fake(function ($request) {
            $ok = $request['response'] === 'valid-ts-token';

            return Http::response(['success' => $ok], 200);
        });

        for ($i = 1; $i <= 4; $i++) {
            $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-XX-000'.$i)->assertOk()->getContent();
            $this->assertStringNotContainsString('cf-turnstile', $html);
        }

        // Miss ke-5 mengaktifkan widget Cloudflare Turnstile untuk percobaan berikutnya.
        $fifthHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-XX-0005')->assertOk()->getContent();
        $this->assertStringContainsString('cf-turnstile', $fifthHtml);
        $this->assertStringContainsString('test-turnstile-site-key', $fifthHtml);

        // Lookup berikutnya tanpa token Turnstile harus tertahan sebelum menyentuh data sertifikat.
        $blockedHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $blockedHtml);
        $this->assertStringNotContainsString('Hans P****', $blockedHtml);

        // Token tidak valid juga ditolak.
        $badHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042&cf-turnstile-response=invalid-token')->assertOk()->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $badHtml);
        $this->assertStringContainsString('Verifikasi keamanan belum valid', $badHtml);

        // Token Turnstile valid membuka kunci & me-reset counter miss.
        $okHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042&cf-turnstile-response=valid-ts-token')->assertOk()->getContent();
        $this->assertStringContainsString('Hans P****', $okHtml);
        $this->assertStringNotContainsString('verify-challenge-blocked', $okHtml);
    }

    public function test_web_verification_fallback_challenge_enforces_and_unlocks_without_turnstile_keys(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 5,
        ]);

        for ($i = 1; $i <= 5; $i++) {
            $this->get('/verifikasi?cert=DMI-BNSP-2026-YY-000'.$i)->assertOk();
        }

        $blocked = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('data-verify-challenge-box', $blocked);
        $this->assertStringContainsString('verify-challenge-blocked', $blocked);

        preg_match('/name="_challenge_token" value="([^"]+)"/', $blocked, $tokenMatch);
        preg_match('/Berapa hasil (\d+) \+ (\d+)\?/', $blocked, $mathMatch);
        $this->assertNotEmpty($tokenMatch[1] ?? '');
        $this->assertNotEmpty($mathMatch[1] ?? '');

        $sum = ((int) $mathMatch[1]) + ((int) $mathMatch[2]);

        $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042&_challenge_token='.urlencode($tokenMatch[1]).'&_challenge_answer=999')
            ->assertOk()
            ->assertSee('verify-challenge-blocked');

        $unlocked = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042&_challenge_token='.urlencode($tokenMatch[1]).'&_challenge_answer='.$sum)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Hans P****', $unlocked);
        $this->assertStringNotContainsString('verify-challenge-blocked', $unlocked);
    }

    public function test_api_certificate_lookup_enforces_turnstile_after_five_misses(): void
    {
        config([
            'services.turnstile.site_key' => 'api-site-key',
            'services.turnstile.secret_key' => 'api-secret-key',
            'services.turnstile.miss_threshold' => 5,
        ]);

        Http::fake(function ($request) {
            return Http::response(['success' => $request['response'] === 'api-valid-token'], 200);
        });

        for ($i = 1; $i <= 4; $i++) {
            $this->getJson('/api/certificates/DMI-BNSP-2026-ZZ-000'.$i)
                ->assertStatus(404)
                ->assertJsonPath('turnstileRequired', false)
                ->assertJsonPath('misses', $i);
        }

        $this->getJson('/api/certificates/DMI-BNSP-2026-ZZ-0005')
            ->assertStatus(404)
            ->assertJsonPath('turnstileRequired', true)
            ->assertJsonPath('siteKey', 'api-site-key')
            ->assertJsonPath('misses', 5);

        // Request ke-6 tanpa token -> HTTP 422 turnstileRequired.
        $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042')
            ->assertStatus(422)
            ->assertJsonPath('turnstileRequired', true)
            ->assertJsonPath('siteKey', 'api-site-key');

        // Dengan IP baru (bebas throttle 6/min), uji token valid sesudah 5 miss membuka data sertifikat.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
                ->getJson('/api/certificates/DMI-BNSP-2026-ZZ-100'.$i)
                ->assertStatus(404);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
            ->withHeader('X-Turnstile-Token', 'api-valid-token')
            ->getJson('/api/certificates/DMI-BNSP-2026-BI-0042')
            ->assertOk()
            ->assertJsonPath('holder', 'Hans P****')
            ->assertJsonPath('holderMasked', true);
    }

    public function test_csp_allows_cloudflare_turnstile_domains(): void
    {
        $response = $this->get('/verifikasi')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self' 'nonce-", $csp);
        $this->assertStringContainsString('https://challenges.cloudflare.com', $csp);
        $this->assertStringContainsString("connect-src 'self';", $csp);
        $this->assertStringContainsString("frame-src 'self' https://challenges.cloudflare.com", $csp);
    }

    public function test_verification_views_use_simpan_pdf_action_instead_of_simpan_webp(): void
    {
        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('Simpan PDF', $html);
        $this->assertStringNotContainsString('Simpan WebP', $html);
        $this->assertStringContainsString('downloadPdf', $html);
        $this->assertStringContainsString('function downloadPdf', (string) file_get_contents(public_path('js/cert-renderer.js')));
    }
}
