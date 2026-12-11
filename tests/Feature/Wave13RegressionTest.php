<?php

namespace Tests\Feature;

use App\Services\PartnerLogoStorageService;
use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Wave-13 regresi: PoW generik ditolak untuk lookup sertifikat,
 * SVG image-set/unclosed-url ditolak, theme delegation, copy-b64.
 */
class Wave13RegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_generic_pow_token_rejected_for_cert_lookup(): void
    {
        $security = app(VerificationSecurityService::class);
        $generic = $security->makeFallbackChallenge('127.0.0.1', null);
        $bound = $security->makeFallbackChallenge('127.0.0.1', 'DMI-BNSP-2024-ID-0001');

        $mkReq = function (string $token, string $nonce): Request {
            $r = Request::create('/api/certificates/DMI-BNSP-2024-ID-0001', 'GET');
            $r->headers->set('X-Verify-Challenge-Token', $token);
            $r->headers->set('X-Verify-Challenge-Answer', $nonce);

            return $r;
        };

        $solve = function (string $challenge, int $bits): string {
            for ($n = 0; $n < 2000000; $n++) {
                $nonce = dechex($n);
                $hash = hash('sha256', $challenge.$nonce);
                $ok = true;
                for ($b = 0; $b < $bits; $b++) {
                    $byte = hexdec(substr($hash, intdiv($b, 8) * 2, 2));
                    if ((($byte >> (7 - ($b % 8))) & 1) !== 0) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    return $nonce;
                }
            }
            self::fail('nonce not found');
        };

        $genericNonce = $solve($generic['challenge'], $generic['difficulty']);
        $this->assertFalse(
            $security->verifyChallenge($mkReq($generic['token'], $genericNonce), 'DMI-BNSP-2024-ID-0001'),
            'Token generik tanpa cert harus ditolak untuk lookup sertifikat.'
        );

        $boundNonce = $solve($bound['challenge'], $bound['difficulty']);
        $this->assertTrue(
            $security->verifyChallenge($mkReq($bound['token'], $boundNonce), 'DMI-BNSP-2024-ID-0001'),
            'Token terikat cert yang sama harus diterima.'
        );
    }

    public function test_svg_image_set_and_unclosed_url_rejected(): void
    {
        $svc = app(PartnerLogoStorageService::class);
        $svgBad1 = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><style>.a{fill:image-set("http://evil.example/x.png" 1x)}</style><rect width="10" height="10"/></svg>';
        $svgBad2 = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><style>.a{fill:url(http://evil.example/x.png}</style><rect width="10" height="10"/></svg>';
        $svgGood = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><style>.a{fill:url(#grad)}</style><rect width="10" height="10"/></svg>';

        $store = function (string $svg) use ($svc): bool {
            try {
                $svc->storeFromString($svg, 'uji');
                return true;
            } catch (\Throwable) {
                return false;
            }
        };

        // storeFromString exists? fallback: use reflection on isSafeSvg if absent.
        if (! method_exists($svc, 'storeFromString')) {
            $m = new \ReflectionMethod($svc, 'isSafeSvg');
            $m->setAccessible(true);
            $this->assertFalse($m->invoke($svc, $svgBad1));
            $this->assertFalse($m->invoke($svc, $svgBad2));
            $this->assertTrue($m->invoke($svc, $svgGood));
            return;
        }

        $this->assertFalse($store($svgBad1));
        $this->assertFalse($store($svgBad2));
        $this->assertTrue($store($svgGood));
    }

    public function test_theme_js_uses_delegation_and_copy_b64_selector(): void
    {
        $theme = file_get_contents(public_path('js/theme.js'));
        $this->assertStringContainsString("closest('[data-theme-toggle]')", $theme);
        $this->assertStringNotContainsString("querySelectorAll('[data-theme-toggle]')", $theme);

        $site = file_get_contents(public_path('js/site.js'));
        $this->assertStringContainsString('[data-copy], [data-copy-b64]', $site);
        $this->assertStringContainsString('cert.expired', $site);
    }

    public function test_inquiry_strips_tags_before_length_validation(): void
    {
        $this->post('/kontak', [
            'name' => '<b></b>',
            'email' => 'uji-wave13@gmail.com',
            'topic' => config('dmi.inquiry_topics')[0] ?? 'Umum',
            'message' => '<b></b><i></i>',
        ])->assertSessionHasErrors(['name', 'message']);
    }
}
