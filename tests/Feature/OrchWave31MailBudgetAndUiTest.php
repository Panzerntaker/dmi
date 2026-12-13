<?php

namespace Tests\Feature;

use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OrchWave31MailBudgetAndUiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_mail_budget_day_key_uses_wib_not_utc(): void
    {
        // 2026-12-13 17:30 UTC = 2026-12-14 00:30 WIB. Jendela anggaran
        // harian harus mengikuti hari WIB (reset tengah malam lokal),
        // bukan bergeser ke 07:00 WIB seperti UTC.
        Carbon::setTestNow('2026-12-13 17:30:00');
        $budget = app(MailBudget::class);

        $this->assertSame('mail-budget:2026-12-14', $budget->key());
    }

    public function test_mail_budget_refund_with_explicit_token_on_other_instance(): void
    {
        config(['dmi.mail_daily_budget' => 5]);
        $a = app(MailBudget::class);
        $b = new MailBudget;

        $token = $a->reserve();
        $this->assertNotNull($token);
        $this->assertSame(1, $b->used());

        // Instance lain yang me-refund WAJIB dengan token eksplisit.
        $b->refund($token);
        $this->assertSame(0, $b->used());

        // Refund kedua token sama tetap no-op.
        $b->refund($token);
        $this->assertSame(0, $b->used());
    }

    public function test_site_js_restores_submit_label_when_batches_reopen(): void
    {
        $js = file_get_contents(public_path('js/site.js'));
        $this->assertStringContainsString("submitBtn.textContent = 'Kirim Pendaftaran'", $js);
    }

    public function test_resend_verification_refund_uses_explicit_token(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Web/EmailVerificationController.php'));
        $this->assertStringContainsString('$budget->refund($reserved)', $controller);
        $this->assertStringNotContainsString('$budget->refund();', $controller);

        $flow = file_get_contents(app_path('Services/AuthFlowService.php'));
        $this->assertStringContainsString('$this->budget->refund($reserved)', $flow);
    }
}
