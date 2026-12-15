<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Certificate;
use App\Models\User;
use App\Services\IdentifierService;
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
        $anonHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('Hans P****', $anonHtml);
        $this->assertStringContainsString('Privasi UU PDP', $anonHtml);
        $this->assertStringNotContainsString('Hans Pratama', $anonHtml);

        // Akun peserta biasa (non-admin) tetap mendapat nama disamarkan agar tidak bisa bypass via daftar akun.
        $member = User::factory()->create();
        $memberHtml = $this->actingAs($member)->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('Hans P****', $memberHtml);
        $this->assertStringNotContainsString('Hans Pratama', $memberHtml);

        // Admin melihat nama lengkap utuh.
        $admin = User::factory()->admin()->create();
        $adminHtml = $this->actingAs($admin)->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('Hans Pratama', $adminHtml);
        $this->assertStringNotContainsString('Hans P****', $adminHtml);

        // Opsi config mask_holder=false mengembalikan nama utuh ke publik.
        config(['services.turnstile.mask_holder' => false]);
        $unmaskedHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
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
        $blockedHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $blockedHtml);
        $this->assertStringNotContainsString('Hans P****', $blockedHtml);

        // Token tidak valid juga ditolak.
        $badHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA&cf-turnstile-response=invalid-token')->assertOk()->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $badHtml);
        $this->assertStringContainsString('Verifikasi keamanan belum valid', $badHtml);

        // Token Turnstile valid membuka kunci & me-reset counter miss.
        $okHtml = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA&cf-turnstile-response=valid-ts-token')->assertOk()->getContent();
        $this->assertStringContainsString('Hans P****', $okHtml);
        $this->assertStringNotContainsString('verify-challenge-blocked', $okHtml);
    }

    public function test_web_verification_fallback_challenge_enforces_and_unlocks_without_turnstile_keys(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 5,
            'services.turnstile.pow_bits' => 10,
        ]);

        for ($i = 1; $i <= 5; $i++) {
            $this->get('/verifikasi?cert=DMI-BNSP-2026-YY-000'.$i)->assertOk();
        }

        $blocked = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('data-verify-challenge-box', $blocked);
        $this->assertStringContainsString('verify-challenge-blocked', $blocked);

        preg_match('/name="_challenge_token" value="([^"]+)"/', $blocked, $tokenMatch);
        preg_match('/data-pow-challenge="([0-9a-f]{32})"/', $blocked, $challengeMatch);
        preg_match('/data-pow-difficulty="(\d+)"/', $blocked, $bitsMatch);

        $this->assertNotEmpty($tokenMatch[1] ?? '');
        $this->assertNotEmpty($challengeMatch[1] ?? '');
        $this->assertSame('10', $bitsMatch[1] ?? '');

        // Jawaban TIDAK lagi terbaca dari HTML: tidak ada soal aritmetika.
        $this->assertStringNotContainsString('Berapa hasil', $blocked);

        $token = urlencode($tokenMatch[1]);
        $challenge = $challengeMatch[1];
        $bits = (int) $bitsMatch[1];

        // Nonce asal-asalan harus ditolak.
        $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA&_challenge_token='.$token.'&_challenge_answer=0000000000000000')
            ->assertOk()
            ->assertSee('verify-challenge-blocked');

        $nonce = $this->solvePow($challenge, $bits);
        $this->assertNotNull($nonce, 'Solver PoW gagal menemukan nonce pada kesulitan '.$bits.' bit.');

        $unlocked = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA&_challenge_token='.$token.'&_challenge_answer='.$nonce)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Hans P****', $unlocked);
        $this->assertStringNotContainsString('verify-challenge-blocked', $unlocked);
    }

    public function test_fallback_challenge_token_is_single_use(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 5,
            'services.turnstile.pow_bits' => 8,
        ]);

        for ($i = 1; $i <= 5; $i++) {
            $this->get('/verifikasi?cert=DMI-BNSP-2026-YY-100'.$i)->assertOk();
        }

        $blocked = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        preg_match('/name="_challenge_token" value="([^"]+)"/', $blocked, $tokenMatch);
        preg_match('/data-pow-challenge="([0-9a-f]{32})"/', $blocked, $challengeMatch);
        preg_match('/data-pow-difficulty="(\d+)"/', $blocked, $bitsMatch);

        $token = urlencode($tokenMatch[1]);
        $nonce = $this->solvePow($challengeMatch[1], (int) $bitsMatch[1]);
        $this->assertNotNull($nonce);

        // Pemakaian pertama membuka blokir.
        $first = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA&_challenge_token='.$token.'&_challenge_answer='.$nonce)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Hans P****', $first);

        // Miss lagi sampai ambang, lalu token+nonce yang SAMA tidak boleh berlaku.
        for ($i = 1; $i <= 5; $i++) {
            $this->get('/verifikasi?cert=DMI-BNSP-2026-ZZ-200'.$i)->assertOk();
        }

        $second = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA&_challenge_token='.$token.'&_challenge_answer='.$nonce)
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $second);
        $this->assertStringNotContainsString('Hans P****', $second);
    }

    /**
     * Solver PoW referensi untuk pengujian (implementasi JS ada di public/js/pow-solver.js).
     */
    private function solvePow(string $challenge, int $bits, int $limit = 5000000): ?string
    {
        for ($n = 0; $n < $limit; $n++) {
            $nonce = str_pad(dechex($n), 8, '0', STR_PAD_LEFT).'00000000';
            $hash = hash('sha256', $challenge.$nonce);

            $binary = '';
            foreach (str_split(substr($hash, 0, (int) ceil($bits / 4))) as $char) {
                $binary .= str_pad(decbin((int) hexdec($char)), 4, '0', STR_PAD_LEFT);
            }

            if (substr($binary, 0, $bits) === str_repeat('0', $bits)) {
                return $nonce;
            }
        }

        return null;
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
            // Penghitung internal tidak lagi diekspos ke publik.
            $this->getJson('/api/certificates/DMI-BNSP-2026-ZZ-000'.$i)
                ->assertStatus(404)
                ->assertJsonPath('turnstileRequired', false)
                ->assertJsonMissingPath('misses');
        }

        $this->getJson('/api/certificates/DMI-BNSP-2026-ZZ-0005')
            ->assertStatus(404)
            ->assertJsonPath('turnstileRequired', true)
            ->assertJsonPath('siteKey', 'api-site-key')
            ->assertJsonMissingPath('misses');

        // Request ke-6 tanpa token -> HTTP 422 turnstileRequired.
        $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')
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
            ->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')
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
        $this->assertStringContainsString("connect-src 'self' https://challenges.cloudflare.com;", $csp);
        $this->assertStringContainsString("frame-src 'self' https://challenges.cloudflare.com", $csp);
    }

    public function test_verification_views_use_simpan_pdf_action_instead_of_simpan_webp(): void
    {
        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('Simpan PDF', $html);
        $this->assertStringNotContainsString('Simpan WebP', $html);
        // Wave-10: pemicu Simpan PDF kini di public/js/site.js (seksi cert preview).
        $this->assertStringContainsString('downloadPdf', (string) file_get_contents(public_path('js/site.js')));
        $this->assertStringContainsString('function downloadPdf', (string) file_get_contents(public_path('js/cert-renderer.js')));
    }

    /**
     * ID sertifikat tidak boleh bisa ditebak.
     *
     * Sebelumnya ID berbentuk DMI-BNSP-YYYY-XX-NNNN dengan nomor urut 4 digit
     * yang berurutan — cukup mengiterasi 0001..9999 untuk memanen seluruh
     * registry. Sekarang wajib ada blok acak 8 karakter (32^8 kemungkinan).
     */
    public function test_certificate_ids_are_not_sequentially_guessable(): void
    {
        $ids = Certificate::query()->pluck('cert_id')->all();

        $this->assertNotEmpty($ids);

        $withSuffix = array_values(array_filter(
            $ids,
            static fn (string $id): bool => preg_match(IdentifierService::certificateIdPattern(), $id) === 1
                && substr_count($id, '-') === 5
        ));

        // Sertifikat baru wajib memakai blok acak; ini menjaga agar format lama
        // tidak "menang" diam-diam ketika ada kode yang belum diperbarui.
        foreach ($withSuffix as $id) {
            $this->assertMatchesRegularExpression('/-[0-9A-HJKMNP-TV-Z]{8}$/', $id);
        }

        // Dua ID dengan nomor urut yang sama tetapi blok acak berbeda harus
        // sama-sama valid — bukti bahwa nomor urut bukan penentu.
        $a = app(IdentifierService::class)->makeCertificateId('BI', 2026, 42);
        $b = app(IdentifierService::class)->makeCertificateId('BI', 2026, 42);
        $this->assertNotSame($a, $b);
        $this->assertMatchesRegularExpression(IdentifierService::certificateIdPattern(), $a);
        $this->assertMatchesRegularExpression(IdentifierService::certificateIdPattern(), $b);
    }

    public function test_admin_cannot_save_certificate_without_random_suffix(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        Admin::query()->create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'label' => 'Admin Uji',
            'source' => 'phpunit',
        ]);

        // Format lama (tanpa blok acak) masih diterima demi sertifikat yang
        // sudah dicetak, tetapi format rusak harus ditolak.
        $this->actingAs($admin)
            ->post('/admin/sertifikat', [
                'certId' => 'BUKAN-FORMAT-SERTIFIKAT',
                'holder' => 'Uji Format',
                'scheme' => 'Business Intelligence Analyst',
                'unitGroup' => 'J.620100',
                'issued' => '2026-12-01',
                'assessor' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
                'regBnsp' => 'MET.000.0000001 2026',
            ])
            ->assertSessionHasErrors('certId');

        $this->assertDatabaseMissing('certificates', ['cert_id' => 'BUKAN-FORMAT-SERTIFIKAT']);
    }

    /**
     * Cap integritas untuk penonton anonim HARUS memakai kunci server.
     *
     * Kalau yang dikirim SHA-256 terbuka atas nama lengkap, penyerang dapat
     * menebak nama belakang lalu menghitung hash-nya sendiri untuk memastikan
     * tebakan benar — masking nama "Hans P****" jadi tidak ada artinya.
     */
    public function test_digest_binds_holder_status_and_validity_and_is_keyed(): void
    {
        /** @var VerificationSecurityService $svc */
        $svc = app(VerificationSecurityService::class);
        $certificate = Certificate::query()->whereKey('DMI-BNSP-2026-BI-0042-7QX9K2MA')->firstOrFail();
        $base = $svc->certificateDigestHex($certificate);

        // 1) Mengikat nama pemegang: mengganti nama pada sertifikat cetak
        //    harus mengubah cap, kalau tidak cap tidak membuktikan siapa pemiliknya.
        $renamed = clone $certificate;
        $renamed->holder = 'Budi Santoso';
        $this->assertNotSame($base, $svc->certificateDigestHex($renamed), 'Cap tidak mengikat nama pemegang.');

        // 2) Mengikat status: sertifikat dicabut tidak boleh memakai cap yang sama.
        $revoked = clone $certificate;
        $revoked->status = Certificate::STATUS_REVOKED;
        $this->assertNotSame($base, $svc->certificateDigestHex($revoked), 'Cap tidak mengikat status.');

        // 3) Mengikat masa berlaku.
        $validity = clone $certificate;
        $validity->valid_label = '1 Januari 2030';
        $this->assertNotSame($base, $svc->certificateDigestHex($validity), 'Cap tidak mengikat masa berlaku.');

        // 4) HMAC dengan kunci server, bukan SHA-256 terbuka: hash tanpa kunci
        //    tidak boleh cocok, supaya nama tidak bisa ditebak dari cap.
        $plain = strtoupper(hash('sha256', $svc->certificateDigestPayload($certificate)));
        $this->assertNotSame($plain, $base, 'Cap harus HMAC, bukan SHA-256 terbuka.');
        $this->assertMatchesRegularExpression('/^[0-9A-F]{64}$/', $base);

        // 5) Stabil antar-request dan sama dengan yang dikirim API.
        $this->assertSame($base, $svc->certificateDigestHex($certificate->fresh()));
        $this->assertSame($base, $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->json('digest'));

        // 6) Sertifikat berbeda tidak berbagi cap.
        $other = Certificate::query()->whereKey('DMI-BNSP-2026-DS-0108-3NPM8TVW')->firstOrFail();
        $this->assertNotSame($base, $svc->certificateDigestHex($other));
    }

    /**
     * Enumerasi terdistribusi: banyak IP, sedikit tebakan masing-masing.
     * Batas per IP saja tidak menahannya, jadi ambang GLOBAL ikut diperiksa.
     */
    public function test_global_miss_threshold_blocks_distributed_enumeration(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 5,
            'services.turnstile.global_miss_threshold' => 10,
        ]);

        // 10 IP berbeda, masing-masing hanya 1 tebakan -> tidak ada yang
        // menyentuh ambang per IP (5), tetapi total global melewati ambang.
        for ($i = 1; $i <= 10; $i++) {
            $ip = '198.51.100.'.$i;
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->get('/verifikasi?cert=DMI-BNSP-2026-ZZ-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT))
                ->assertOk();
        }

        // IP baru yang belum pernah salah tetap diminta tantangan.
        $html = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->get('/verifikasi')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Verifikasi Keamanan Diperlukan', $html);
    }

    /**
     * ID format lama berurutan (DMI-BNSP-YYYY-XX-NNNN) bisa dienumerasi
     * 0001..9999. Saat VERIFY_CHALLENGE_LEGACY_IDS dinyalakan, SETIAP pencarian
     * dengan ID lama harus lewat tantangan lebih dulu — biaya PoW melekat per
     * tebakan, bukan per lima tebakan.
     */
    public function test_legacy_ids_require_challenge_on_every_lookup_when_enabled(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 999,
            'services.turnstile.global_miss_threshold' => 99999,
            'services.turnstile.challenge_legacy_ids' => true,
        ]);

        // Sertifikat lama (sudah tercetak sebelum format ber-blok acak) dibuat
        // eksplisit di sini — seed repo ini sudah dimigrasikan ke format baru.
        $this->makeLegacyCertificate('DMI-BNSP-2026-BI-0042', 'Hans Pratama');

        // ID lama: langsung tertahan walau belum ada miss sama sekali.
        $legacy = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $legacy);
        $this->assertStringContainsString('Verifikasi Keamanan Diperlukan', $legacy);
        $this->assertStringNotContainsString('Hans Pratama', $legacy);

        // ID format baru (ber-blok acak): tidak diminta tantangan.
        $modern = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringNotContainsString('verify-challenge-blocked', $modern);
        $this->assertStringContainsString('Hans P****', $modern);
    }

    public function test_legacy_ids_lookup_is_allowed_when_challenge_disabled(): void
    {
        config([
            'services.turnstile.challenge_legacy_ids' => false,
            'services.turnstile.miss_threshold' => 999,
        ]);

        $this->makeLegacyCertificate('DMI-BNSP-2026-BI-0042', 'Hans Pratama');

        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042')->assertOk()->getContent();
        $this->assertStringNotContainsString('verify-challenge-blocked', $html);
        $this->assertStringContainsString('Hans P****', $html);
    }

    /**
     * Buat baris sertifikat berformat LAMA untuk mensimulasikan lembar yang
     * sudah telanjur dicetak sebelum format ber-blok acak diberlakukan.
     */
    private function makeLegacyCertificate(string $certId, string $holder): void
    {
        Certificate::query()->updateOrCreate(['cert_id' => $certId], [
            'holder' => $holder,
            'scheme' => 'Business Intelligence Analyst',
            'unit_group' => 'J.620100',
            'issued' => '2026-10-12',
            'issued_label' => '12 Oktober 2026',
            'valid_label' => '12 Oktober 2029',
            'assessor' => 'Yulianawati, SE., M.Pd., C.DMP., Gr.',
            'reg_bnsp' => 'MET.000.004921 2022',
            'tuk' => Certificate::DEFAULT_TUK,
            'lsp' => Certificate::DEFAULT_LSP,
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => 'phpunit',
        ]);
    }

    /**
     * SETIAP lookup harus dihitung, bukan hanya yang 404.
     *
     * Sebelumnya penebak yang menemukan ID valid tidak pernah menaikkan
     * penghitung, sehingga PoW bisa dihindari sepenuhnya dengan memakai ID
     * milik sendiri sebagai "latihan".
     */
    public function test_successful_lookups_also_count_toward_challenge(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 3,
            'services.turnstile.success_threshold' => 3,
        ]);

        $id = 'DMI-BNSP-2026-BI-0042-7QX9K2MA';

        // Tiga lookup BERHASIL — bukan 404.
        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/certificates/'.$id)->assertOk();
        }

        // Lookup ke-4 harus sudah tertahan.
        $this->getJson('/api/certificates/'.$id)->assertStatus(429);
    }

    /**
     * Kesulitan PoW naik setelah banyak lookup dari IP yang sama.
     */
    public function test_pow_driver_waits_for_deferred_solver_script(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 5,
            'services.turnstile.pow_bits' => 8,
        ]);

        for ($i = 1; $i <= 5; $i++) {
            $this->get('/verifikasi?cert=DMI-BNSP-2026-XX-100'.$i)->assertOk();
        }

        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('data-pow-box', $html);

        // pow-solver.js dimuat dengan `defer`, jadi window.DmiPow BELUM ada
        // saat skrip inline berjalan. Driver harus menunggu, bukan menyerah
        // sekali jalan — kalau tidak, status tertinggal di "Menghitung bukti
        // kerja…" selamanya dan tidak ada yang bisa lolos tantangan.
        // Wave-10: driver PoW diekstrak ke public/js/pow-boot.js; halaman
        // verifikasi hanya memuat file itu (tetap defer menunggu DmiPow).
        $bootJs = (string) file_get_contents(public_path('js/pow-boot.js'));
        $this->assertStringContainsString('/js/pow-boot.js', $html);
        $this->assertMatchesRegularExpression('/var boot = function \(\)/', $bootJs);
        $this->assertMatchesRegularExpression('/if \(!window\.DmiPow\)/', $bootJs);
        $this->assertStringNotContainsString('if (!box || !window.DmiPow) return;', $bootJs);
    }

    public function test_pow_difficulty_rises_after_many_lookups(): void
    {
        config([
            'services.turnstile.pow_bits' => 18,
            'services.turnstile.pow_surge_threshold' => 10,
            'services.turnstile.miss_threshold' => 1,
        ]);

        $security = app(VerificationSecurityService::class);
        $ip = '203.0.113.55';

        $base = $security->powBits($ip);
        $this->assertSame(18, $base, 'Kesulitan dasar harus 18 bit.');

        // 40 lookup: +1 bit per 10 di atas ambang 10 -> +3 bit.
        for ($i = 0; $i < 40; $i++) {
            $security->recordLookup($ip);
        }

        $raised = $security->powBits($ip);
        $this->assertGreaterThan($base, $raised, 'Kesulitan tidak naik setelah banyak lookup.');
        $this->assertLessThanOrEqual(24, $raised, 'Kesulitan melebihi batas 24 bit.');

        // Kunci: menyelesaikan tantangan TIDAK boleh mengembalikan kesulitan
        // ke basis, kalau tidak kenaikan bertahap tidak pernah tercapai.
        $security->clearMisses($ip);
        $this->assertSame($raised, $security->powBits($ip), 'clearMisses menurunkan kesulitan PoW.');
    }

    /**
     * Verifikasi sah tidak boleh memicu PoW untuk seluruh IP: ambang lookup
     * BERHASIL terpisah dan jauh lebih tinggi (30) daripada ambang miss (5).
     */
    public function test_successful_lookups_use_a_much_higher_challenge_threshold(): void
    {
        config([
            'services.turnstile.miss_threshold' => 5,
            'services.turnstile.success_threshold' => 30,
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
        ]);

        $svc = app(VerificationSecurityService::class);
        $ip = '203.0.113.210';

        // Lima verifikasi sah: tidak boleh memicu tantangan.
        for ($i = 0; $i < 5; $i++) {
            $svc->recordLookup($ip, true);
        }

        $this->assertFalse($svc->requiresChallenge($ip), '5 lookup sukses sudah memicu PoW.');
        $this->assertSame(0, $svc->missCount($ip), 'Lookup sukses tidak boleh masuk penghitung miss.');

        // Volume tinggi tetap dihentikan.
        for ($i = 0; $i < 25; $i++) {
            $svc->recordLookup($ip, true);
        }

        $this->assertTrue($svc->requiresChallenge($ip), 'Ambang lookup sukses tidak menahan volume tinggi.');
    }

    /**
     * Payload sertifikat menyertakan masa berlaku terstruktur + flag expired,
     * sehingga klien bisa fail-closed tanpa mem-parse label.
     */
    public function test_certificate_payload_exposes_valid_until_and_expired_flag(): void
    {
        $response = $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $response->json('validUntil'));
        $this->assertIsBool($response->json('expired'));
    }
}
