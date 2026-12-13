<?php

namespace Tests\Feature;

use App\Jobs\SendRegistrationEnrolledEmailJob;
use App\Models\Admin;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationEnrolledNotification;
use App\Services\AuthFlowService;
use App\Services\RegistrationIntakeService;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrchWave37FinalFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        $this->withoutRegistrationCaptcha();
    }

    private function adminUser(string $email): User
    {
        $admin = User::factory()->create(['email' => $email, 'role' => 'admin']);
        Admin::create(['uid' => $admin->uid, 'email' => $admin->email, 'label' => 'w37-admin']);

        return $admin;
    }

    private function paidRegistration(string $email = 'w37.paid@example.com'): Registration
    {
        $user = User::factory()->create(['email' => $email]);
        $program = Program::query()->whereKey('bi-analyst')->firstOrFail();
        $registration = app(RegistrationIntakeService::class)->register($program, 0, [
            'name' => 'Peserta W37',
            'email' => $email,
            'phone' => '081200001111',
            'affiliation' => 'Umum',
        ], $user, '127.0.0.1');
        $registration->forceFill(['status' => Registration::STATUS_PAID])->saveQuietly();

        return $registration->fresh();
    }

    /** K-01: notifikasi ShouldQueue dari dalam job mengantrekan job kedua (tries worker) — wajib sinkron. */
    public function test_enrolled_notification_sends_synchronously_inside_job(): void
    {
        config(['mail.delivery_configured' => true, 'mail.default' => 'array']);
        $registration = $this->paidRegistration();
        $budget = app(MailBudget::class);
        $token = $budget->reserve();
        $this->assertNotNull($token);

        Queue::fake();
        (new SendRegistrationEnrolledEmailJob($registration->reg_code, $token))->handle($budget);

        // K-01: notifikasi TIDAK boleh antre lagi di dalam job yang sudah antre.
        Queue::assertNotPushed(\Illuminate\Notifications\SendQueuedNotifications::class);

        $token2 = $budget->reserve();
        $this->assertNotNull($token2);
        \Illuminate\Support\Facades\Notification::fake();
        (new SendRegistrationEnrolledEmailJob($registration->reg_code, $token2))->handle($budget);
        \Illuminate\Support\Facades\Notification::assertSentTo(
            new \Illuminate\Notifications\AnonymousNotifiable,
            RegistrationEnrolledNotification::class,
            fn ($n) => true
        );
    }

    /** Harga overflow: feeUji+feeLatih UNSIGNED_MAX harus 422 di API, bukan 500 saat intake. */
    public function test_api_program_rejects_component_sum_overflow(): void
    {
        $admin = $this->adminUser('w37.admin@example.com');
        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);
        $payload = [
            'id' => 'w37-overflow', 'title' => 'Overflow', 'regCode' => 'W37OVF',
            'scheme' => 'mandiri', 'schemeLabel' => 'Kursus', 'schemeCode' => 'W37-01',
            'cat' => 'data', 'catLabel' => 'Data', 'price' => 0,
            'feeUji' => 4294967295, 'feeLatih' => 4294967295, 'jp' => 10,
            'audience' => 'Umum', 'outcome' => 'Terampil', 'delivery' => 'Online',
        ];
        $this->postJson('/api/programs', $payload)->assertStatus(422);
    }

    /** E-01: total_price wajib dari program TERKUNCI, bukan snapshot pemanggil. */
    public function test_intake_price_uses_locked_program_not_stale_snapshot(): void
    {
        $user = User::factory()->create(['email' => 'w37.price@example.com']);
        $program = Program::query()->whereKey('bi-analyst')->firstOrFail();
        $stalePrice = (int) $program->price;
        $freshPrice = $stalePrice + 777000;

        $program->forceFill(['price' => $stalePrice, 'fee_uji' => 0, 'fee_latih' => 0])->saveQuietly();
        DB::table('programs')->where('id', 'bi-analyst')->update(['price' => $freshPrice]);
        $program->setAttribute('price', $stalePrice);

        $registration = app(RegistrationIntakeService::class)->register($program, 0, [
            'name' => 'Peserta Harga', 'email' => $user->email,
            'phone' => '081200002222', 'affiliation' => 'Umum',
        ], $user, '127.0.0.1');

        $this->assertSame($freshPrice, (int) $registration->total_price,
            "Harga harus dari baris terkunci ({$freshPrice}), bukan snapshot ({$stalePrice}).");
    }

    /** H-01: race saat delete -> 409, bukan 500 RuntimeException. */
    public function test_program_delete_race_returns_conflict_not_500(): void
    {
        $program = Program::query()->create([
            'id' => 'w37-delrace', 'reg_code' => 'W37DLR', 'title' => 'Del Race',
            'scheme' => 'mandiri', 'scheme_label' => 'Kursus', 'scheme_code' => 'W37-DL',
            'cat' => 'data', 'cat_label' => 'Data', 'price' => 0, 'jp' => 1,
            'requirements_json' => '[]', 'units_json' => '[]', 'curriculum_json' => '[]',
            'audience' => 'x', 'outcome' => 'x', 'delivery' => 'x', 'active' => 0,
        ]);
        $user = User::factory()->create(['email' => 'w37.delrace@example.com']);
        Registration::query()->create([
            'reg_code' => 'W37RACE1', 'user_uid' => $user->uid, 'program_id' => 'w37-delrace',
            'program_title' => 'Del Race', 'scheme' => 'mandiri', 'batch_label' => 'Jadwal Menyusul',
            'batch_place' => '', 'full_name' => 'Race', 'email' => $user->email,
            'phone' => '081200003333', 'phone_norm' => '6281200003333', 'affiliation' => '',
            'total_price' => 0, 'status' => Registration::STATUS_CANCELLED,
        ]);

        $admin = $this->adminUser('w37.deladmin@example.com');
        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);
        $this->deleteJson('/api/programs/w37-delrace')->assertStatus(409);
    }

    /** I-01: label grant admin wajib strip_tags di web+API. */
    public function test_admin_grant_label_is_stripped_of_tags(): void
    {
        $admin = $this->adminUser('w37.grantor@example.com');
        $target = User::factory()->create(['email' => 'w37.target@example.com']);
        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/admins', [
            'uid' => $target->uid, 'email' => $target->email, 'label' => '<script>alert(7)</script>Boss',
        ])->assertStatus(201);

        $this->assertDatabaseHas('admins', ['uid' => $target->uid, 'label' => 'alert(7)Boss']);
    }

    /** F-01: payload cert challenge mode Turnstile wajib memuat turnstileConfigured. */
    public function test_cert_challenge_payload_exposes_turnstile_configured_flag(): void
    {
        config([
            'services.turnstile.site_key' => '1x00000000000000000000AA',
            'services.turnstile.secret_key' => '1x0000000000000000000000000000000AA',
        ]);
        $service = app(\App\Services\VerificationSecurityService::class);
        for ($i = 0; $i < 6; $i++) {
            $service->recordLookup('127.0.0.1');
        }
        $response = $this->getJson('/api/certificates/NOPE-0001');
        $response->assertStatus(422);
        $response->assertJsonPath('turnstileConfigured', true);
    }

    /** D-01: clear lockout pasca-reset memakai email KANONIK user, bukan input mentah. */
    public function test_password_reset_clears_lockout_by_canonical_email(): void
    {
        $user = User::factory()->create(['email' => 'w37.reset@example.com']);
        for ($i = 0; $i < 5; $i++) {
            \App\Support\LoginLockout::registerFailure('w37.reset@example.com');
        }
        $this->assertTrue(\App\Support\LoginLockout::isLocked('w37.reset@example.com'));

        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);
        $result = app(AuthFlowService::class)->resetPassword([
            'email' => 'W37.Reset@Example.com', 'token' => $token,
            'password' => 'password-baru-123', 'password_confirmation' => 'password-baru-123',
        ]);

        $this->assertSame('reset', $result['status']);
        $this->assertFalse(\App\Support\LoginLockout::isLocked('w37.reset@example.com'),
            'Lockout wajib ter-clear untuk email kanonik akun.');
    }

    /** CRS: csvCell kelas sisa (quote-lead + ZWSP/ZWNJ) wajib ter-prefix. */
    public function test_csvcell_prefixes_quote_lead_and_invisible_joiners(): void
    {
        $svc = app(\App\Services\CertificateBundleService::class);
        $m = new \ReflectionMethod($svc, 'csvCell');
        $m->setAccessible(true);
        foreach (['"=cmd', "\"\u{200C}=cmd", "\u{205F}=cmd", "\u{1680}=cmd"] as $raw) {
            $out = $m->invoke($svc, $raw);
            $this->assertStringStartsWith("'", $out, 'Sel berbahaya harus ter-prefix: '.json_encode($raw));
        }
    }

    /** Prune retensi audit: hanya baris lebih tua dari --days yang terhapus; days di-clamp >=1. */
    public function test_audit_prune_deletes_only_expired_rows(): void
    {
        \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
            ['action' => 'w37.old', 'created_at' => now()->subDays(400)],
            ['action' => 'w37.new', 'created_at' => now()],
        ]);

        $this->artisan('audit:prune', ['--days' => 365])->assertExitCode(0);

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'w37.old')->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'w37.new')->count());

        // --days=0 tidak boleh menghapus semua: clamp ke 1 hari.
        $this->artisan('audit:prune', ['--days' => 0])->assertExitCode(0);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'w37.new')->count());
    }

    /** Trailer logo: PNG dengan payload setelah IEND wajib terpotong. */
    public function test_logo_png_trailer_after_iend_is_stripped(): void
    {
        $svc = app(\App\Services\PartnerLogoStorageService::class);
        $m = new \ReflectionMethod($svc, 'stripRasterTrailer');
        $m->setAccessible(true);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $dirty = $png.'<?php evil();';
        $out = $m->invoke($svc, $dirty, 'png');
        $this->assertSame($png, $out);
    }
}
