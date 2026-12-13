<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectGuestToLoginWithNotice;
use App\Models\Certificate;
use App\Models\Registration;
use App\Models\User;
use App\Services\CertificateBundleService;
use App\Services\PartnerLogoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Regresi Wave 29 lane SEC: csvCell spasi eksotik (LOW-3), bundle addFile
 * (LOW-1), passthrough logo eksternal (LOW-2), kontrak guest AJAX captcha
 * (P-01), dan refund token captcha web pada kegagalan intake non-validasi
 * (LOW-5).
 */
class OrchWave29SecurityFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        Cache::flush();
        Storage::fake('public');
    }

    private function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta W29',
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    private function account(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }

    public function test_csv_cell_prefixes_exotic_whitespace_formula_leads(): void
    {
        $svc = app(CertificateBundleService::class);

        foreach (["\u{2000}", "\u{2003}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{3000}"] as $lead) {
            $this->assertSame("'".$lead.'=2+5', $svc->csvCell($lead.'=2+5'),
                'spasi eksotik '.bin2hex($lead).' sebelum formula harus ter-prefix');
        }

        // Kasus standar dan teks biasa tidak berubah.
        $this->assertSame("'=2+5", $svc->csvCell('=2+5'));
        $this->assertSame("'  @SUM(1)", $svc->csvCell('  @SUM(1)'));
        $this->assertSame('Nama biasa', $svc->csvCell('Nama biasa'));
        $this->assertSame('', $svc->csvCell(null));
    }

    public function test_bundle_zip_contents_intact_via_temp_files(): void
    {
        Certificate::query()->delete();
        Certificate::forceCreate([
            'cert_id' => 'W29-CERT-0001',
            'holder' => "\u{3000}=cmd",
            'scheme' => 'BI',
            'unit_group' => 'Unit',
            'issued' => '2026-01-01',
            'issued_label' => '1 Januari 2026',
            'valid_label' => '1 Januari 2029',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'REG-W29-1',
            'issued_by_uid' => 'w29-admin',
            'status' => Certificate::STATUS_ACTIVE,
        ]);

        $bundle = app(CertificateBundleService::class)
            ->buildZipBundle(Certificate::query()->orderByDesc('issued'), 'all', '', 'w29-admin');

        $this->assertFileExists($bundle['path']);
        $this->assertSame(1, $bundle['count']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($bundle['path']));
        $this->assertSame(3, $zip->numFiles);

        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertSame(1, $manifest['count']);
        $this->assertSame('W29-CERT-0001', $manifest['certificates'][0]['certId']);

        $csv = (string) $zip->getFromName('data.csv');
        $this->assertStringContainsString('W29-CERT-0001', $csv);
        $this->assertStringContainsString("'\u{3000}=cmd", $csv);
        $this->assertStringContainsString('ARSIP BUNDLE SERTIFIKAT', (string) $zip->getFromName('README.txt'));
        $zip->close();

        // File temp perantara wajib bersih setelah close.
        $leftovers = glob(sys_get_temp_dir().'/dmi-bundle-*') ?: [];
        $this->assertSame([], $leftovers, 'file temp bundle harus dihapus di finally');
    }

    public function test_external_logo_url_passthrough_rejected_but_local_and_upload_ok(): void
    {
        $svc = app(PartnerLogoStorageService::class);

        foreach (['https://example.com/logo.png', 'https://evil.test/x.svg', 'http://cdn.example.com/a.jpg'] as $url) {
            try {
                $svc->resolveLogoUrl(null, ['logoUrl' => $url, 'name' => 'uji']);
                $this->fail('URL eksternal harus ditolak: '.$url);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // Path lokal terkelola (/images/, /storage/) tetap diterima.
        $this->assertSame('/images/partners/jw2.webp', $svc->resolveLogoUrl(null, [
            'logoUrl' => '/images/partners/jw2.webp', 'name' => 'uji',
        ]));
        $this->assertSame('/storage/partners/x.png', $svc->resolveLogoUrl(null, [
            'logoUrl' => '/storage/partners/x.png', 'name' => 'uji',
        ]));

        // Raster valid via data URL tetap diterima (tanpa GD, signature gate).
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aW1sAAAAASUVORK5CYII=');
        $url = $svc->resolveLogoUrl(null, [
            'logoUrl' => 'data:image/png;base64,'.base64_encode($png), 'name' => 'uji',
        ]);
        $this->assertStringStartsWith('/storage/partners/', (string) $url);
    }

    public function test_guest_ajax_captcha_returns_401_json_not_redirect(): void
    {
        $this->getJson('/daftar/captcha')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_guest_browser_captcha_still_redirects_with_notice(): void
    {
        // Middleware guest.notice untuk browser biasa: redirect + flash, bukan
        // JSON — kontrak form tidak boleh regresi (MIDDLEWARE-1).
        $request = \Illuminate\Http\Request::create('/daftar/captcha', 'GET', [], [], [], [
            'HTTP_HOST' => 'localhost',
        ]);
        $request->setLaravelSession(app('session.store'));

        $response = (new RedirectGuestToLoginWithNotice)->handle(
            $request,
            static fn () => response('lolos', 200),
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('/masuk', (string) $response->headers->get('Location'));
    }

    public function test_web_token_released_when_intake_throws_non_validation_error(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('refund.web@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        // Kegagalan non-validasi nyata di dalam intake: listener creating
        // melempar RuntimeException sekali, retry dengan token sama sukses.
        $attempts = 0;
        Registration::creating(static function () use (&$attempts): void {
            $attempts++;
            if ($attempts === 1) {
                throw new \RuntimeException('simulated transient DB failure');
            }
        });

        $this->actingAs($user)->post('/daftar', $this->payload($user, $captcha))->assertStatus(500);
        $this->assertSame(0, Registration::query()->count());

        // Token direfund catch Throwable -> retry sukses (bukan _challenge).
        $this->actingAs($user)->post('/daftar', $this->payload($user, $captcha))->assertRedirect();
        $this->assertSame(1, Registration::query()->count());

        // Replay pasca-sukses tetap ditolak.
        $this->actingAs($user)->post('/daftar', $this->payload($user, $captcha))
            ->assertSessionHasErrors('_challenge');
    }

    public function test_web_token_released_on_validation_error_and_replay_after_success_still_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('replay.web@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        // Intake menolak validasi -> token direfund, retry terkoreksi berhasil.
        $this->actingAs($user)->post('/daftar', $this->payload($user, $captcha + ['consent' => '0']))
            ->assertSessionHasErrors('consent');

        $this->actingAs($user)->post('/daftar', $this->payload($user, $captcha))->assertRedirect();
        $this->assertSame(1, Registration::query()->count());

        // Replay pasca-sukses tetap 422 _challenge (klaim atomik tidak dibuka).
        $this->actingAs($user)->post('/daftar', $this->payload($user, $captcha))
            ->assertSessionHasErrors('_challenge');
    }
}
