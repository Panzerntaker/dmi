<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrchWave43HardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_portal_shows_honest_email_verification_status(): void
    {
        config(['mail.default' => 'log', 'mail.delivery_configured' => false]);

        $unverified = User::query()->create([
            'uid' => 'usr_'.Str::lower(Str::random(16)),
            'email' => 'belum.verif@gmail.com',
            'display_name' => 'Peserta Belum Verif',
            'role' => User::ROLE_MEMBER,
            'password' => 'SandiKuat123!',
            'email_verified_at' => null,
        ]);

        $htmlUnverified = $this->actingAs($unverified)->get('/akun')->assertOk()->getContent();
        $this->assertStringContainsString('Akun Peserta · Email Belum Terverifikasi', $htmlUnverified);
        $this->assertStringNotContainsString('Akun Peserta Terverifikasi', $htmlUnverified);

        $verified = User::query()->create([
            'uid' => 'usr_'.Str::lower(Str::random(16)),
            'email' => 'sudah.verif@gmail.com',
            'display_name' => 'Peserta Terverif',
            'role' => User::ROLE_MEMBER,
            'password' => 'SandiKuat123!',
            'email_verified_at' => now(),
        ]);

        $htmlVerified = $this->actingAs($verified)->get('/akun')->assertOk()->getContent();
        $this->assertStringContainsString('Akun Peserta Terverifikasi', $htmlVerified);

        $adminUid = 'usr_'.Str::lower(Str::random(16));
        $admin = User::query()->create([
            'uid' => $adminUid,
            'email' => 'admin.w43@example.test',
            'display_name' => 'Admin Uji',
            'role' => 'admin',
            'password' => 'SandiKuat123!',
            'email_verified_at' => null,
        ]);
        Admin::query()->create(['uid' => $adminUid, 'email' => $admin->email]);

        $htmlAdmin = $this->actingAs($admin)->get('/akun')->assertOk()->getContent();
        $this->assertStringContainsString('Administrator '.config('dmi.tuk'), $htmlAdmin);
    }

    public function test_health_up_endpoint_is_stateless_minimal_and_reports_503_on_db_failure(): void
    {
        $res = $this->get('/up')->assertOk();
        $this->assertSame('ok', $res->getContent());
        $this->assertStringContainsString('text/plain', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertSame('noindex, nofollow', $res->headers->get('X-Robots-Tag'));
        // W43-BE-01: /up di luar grup web -> 0 cookie sesi / Set-Cookie per health probe.
        $this->assertSame([], $res->headers->getCookies(), 'GET /up tidak boleh memancarkan cookie sesi.');
        $this->assertFalse($res->headers->has('Set-Cookie'));

        $this->post('/up')->assertStatus(405);

        DB::shouldReceive('connection')->once()->andThrow(new \RuntimeException('db down'));
        $fail = $this->get('/up')->assertStatus(503);
        $this->assertSame('unavailable', $fail->getContent());
        $this->assertSame('noindex, nofollow', $fail->headers->get('X-Robots-Tag'));
    }

    public function test_custom_429_responses_include_retry_after_header(): void
    {
        config([
            'services.turnstile.site_key' => '',
            'services.turnstile.secret_key' => '',
            'services.turnstile.miss_threshold' => 1,
            'services.turnstile.global_miss_threshold' => 99999,
        ]);

        // 1. Certificate verification PoW 429
        $this->getJson('/api/certificates/DMI-BNSP-2026-ZZ-0001')->assertNotFound();
        $cert429 = $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertStatus(429);
        $this->assertTrue($cert429->headers->has('Retry-After'));
        $this->assertGreaterThan(0, (int) $cert429->headers->get('Retry-After'));

        // 2. Login lockout 429 JSON
        $user = User::query()->create([
            'uid' => 'usr_'.Str::lower(Str::random(16)),
            'email' => 'lockout.w43@gmail.com',
            'display_name' => 'Lockout Uji',
            'role' => User::ROLE_MEMBER,
            'password' => 'SandiKuat123!',
            'email_verified_at' => now(),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'SalahTerus123!',
            ])->assertStatus(422);
        }

        $lock429 = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'SandiKuat123!',
        ])->assertStatus(429)->assertJsonStructure(['message', 'errors' => ['email']]);
        $this->assertTrue($lock429->headers->has('Retry-After'));
        $this->assertGreaterThanOrEqual(60, (int) $lock429->headers->get('Retry-After'));

        // 3. Resend verification rate limit + budget exhausted 429
        config([
            'app.url' => 'https://tuk.dharmamasagi.example',
            'mail.default' => 'smtp',
            'mail.delivery_configured' => true,
            'dmi.mail_daily_budget' => 10,
        ]);
        $unverified = User::query()->create([
            'uid' => 'usr_'.Str::lower(Str::random(16)),
            'email' => 'resend.w43@gmail.com',
            'display_name' => 'Resend Uji',
            'role' => User::ROLE_MEMBER,
            'password' => 'SandiKuat123!',
            'email_verified_at' => null,
        ]);

        Notification::fake();
        $token = $unverified->createToken('test')->plainTextToken;
        for ($i = 0; $i < 3; $i++) {
            $this->withToken($token)->postJson('/api/auth/resend-verification')->assertOk();
        }

        $rl429 = $this->withToken($token)
            ->postJson('/api/auth/resend-verification')
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'errors' => ['email']]);
        $this->assertTrue($rl429->headers->has('Retry-After'));
        $this->assertGreaterThan(0, (int) $rl429->headers->get('Retry-After'));

        // User kedua untuk uji budget_exhausted 429 tanpa kena limiter per-user pertama.
        $unverified2 = User::query()->create([
            'uid' => 'usr_'.Str::lower(Str::random(16)),
            'email' => 'resend2.w43@gmail.com',
            'display_name' => 'Resend Uji 2',
            'role' => User::ROLE_MEMBER,
            'password' => 'SandiKuat123!',
            'email_verified_at' => null,
        ]);
        $token2 = $unverified2->createToken('test')->plainTextToken;
        config(['dmi.mail_daily_budget' => 1]);
        $budget = app(MailBudget::class);
        while ($budget->remaining() > 0) {
            $budget->reserve();
        }
        $this->app['auth']->forgetGuards();
        try {
            $budget429 = $this->withToken($token2)
                ->postJson('/api/auth/resend-verification')
                ->assertStatus(429);
            $this->assertSame('3600', $budget429->headers->get('Retry-After'));
        } finally {
            Cache::forget($budget->key());
        }
    }

    public function test_csp_allows_worker_self_and_nginx_worker_assets_present(): void
    {
        $csp = (string) $this->get('/katalog')->assertOk()->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("worker-src 'self';", $csp);

        $nginx = (string) file_get_contents(base_path('deploy/nginx.conf'));
        $this->assertStringContainsString('absolute_redirect off;', $nginx);

        $workerPath = public_path('js/pow-worker.js');
        $this->assertFileExists($workerPath);
        $worker = (string) file_get_contents($workerPath);
        $this->assertStringContainsString("importScripts('/js/pow-solver.js'", $worker);

        $solver = (string) file_get_contents(public_path('js/pow-solver.js'));
        $this->assertStringContainsString('solveAsync', $solver);
        $this->assertStringContainsString('/js/pow-worker.js', $solver);
        $this->assertStringContainsString('30000', $solver);
    }
}
