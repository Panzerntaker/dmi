<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordResetLinkJob;
use App\Jobs\SendVerificationEmailJob;
use App\Models\Admin;
use App\Models\Certificate;
use App\Models\User;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OrchWave38FixTest extends TestCase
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
        Admin::create(['uid' => $admin->uid, 'email' => $admin->email, 'label' => 'w38-admin']);

        return $admin;
    }

    /**
     * W37-G-03: kolom certificates.unit_group NOT NULL(40) tanpa default.
     * Web store harus required seperti API — nullable menyimpan '' diam-diam.
     */
    public function test_web_certificate_store_requires_unit_group_like_api(): void
    {
        $admin = $this->adminUser('w38.certadmin@example.com');
        $this->actingAs($admin);

        $payload = [
            'certId' => 'DMI-BNSP-2026-BI-9001',
            'holder' => 'Peserta W38',
            'scheme' => 'Business Intelligence Analyst',
            'issued' => '2026-01-15',
            'assessor' => 'Asesor W38',
            'regBnsp' => 'REG-W38-001',
            // unitGroup sengaja absen — API menolak (required), web harus sama.
        ];

        $before = Certificate::query()->count();
        $response = $this->from('/admin/sertifikat')->post('/admin/sertifikat', $payload);
        $response->assertSessionHasErrors('unitGroup');
        $this->assertSame($before, Certificate::query()->count());
    }

    /**
     * W37-O-02/G-03-lanjutan: job verifikasi wajib gate delivery_configured
     * di handle() (paritas Enrolled) — tanpa delivery nyata: tidak kirim, refund 1x.
     */
    public function test_verification_job_skips_send_when_delivery_not_configured(): void
    {
        config(['mail.delivery_configured' => false]);
        $user = User::factory()->create(['email' => 'w38.verify@example.com']);
        $budget = app(MailBudget::class);
        $token = $budget->reserve();
        $this->assertNotNull($token);
        $usedBefore = $budget->used();

        Notification::fake();
        (new SendVerificationEmailJob((int) $user->getKey(), $token))->handle($budget);

        Notification::assertNothingSent();
        $this->assertSame($usedBefore - 1, $budget->used(), 'Budget wajib refund 1x persis saat gate menolak kirim.');
    }

    /**
     * W37-O-02: job reset kata sandi wajib gate yang sama — tanpa delivery
     * nyata: broker tidak dipanggil (tidak ada token reset terbuat), refund 1x.
     */
    public function test_password_reset_job_skips_send_when_delivery_not_configured(): void
    {
        config(['mail.delivery_configured' => false]);
        $user = User::factory()->create([
            'email' => 'w38.reset@example.com',
            'password' => Hash::make('secret-w38'),
        ]);
        $budget = app(MailBudget::class);
        $token = $budget->reserve();
        $this->assertNotNull($token);
        $usedBefore = $budget->used();

        (new SendPasswordResetLinkJob($user->email, $token))->handle($budget);

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('password_reset_tokens')->count(),
            'Tanpa delivery_configured broker tidak boleh membuat token reset.');
        $this->assertSame($usedBefore - 1, $budget->used(), 'Budget wajib refund 1x persis saat gate menolak kirim.');
    }
}
