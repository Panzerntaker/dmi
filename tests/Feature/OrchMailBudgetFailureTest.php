<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Support\MailBudget;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * ORCH-0652 — kegagalan pengiriman tidak boleh membakar jatah / bocor 500.
 *
 * (a) Kirim-ulang verifikasi: transport SMTP melempar -> 502, tetapi jatah
 *     harian TIDAK boleh berkurang (sekarang consume sebelum kirim).
 * (b) Lupa sandi: broker melempar (mis. tabel token hilang) -> respons
 *     generik 200/redirect, bukan 500 + body SQLSTATE.
 * (c) Register API saat jatah habis: akun dibuat, email tidak terkirim, tetapi
 *     respons harus memberi sinyal (bukan 201 senyap tanpa penanda apa pun).
 *
 * Tes ini boleh MERAH sampai backend menambal.
 */
class OrchMailBudgetFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'dmi.forgot_response_floor_ms' => 1,
            'dmi.mail_daily_budget' => 5,
            'mail.delivery_configured' => true,
            'mail.default' => 'smtp',
            'app.url' => 'https://dharmasagi.example.com',
            'auth.resets.url' => 'https://dharmasagi.example.com/reset-password',
        ]);
    }

    /** Broker forgot kini job antrean database — refund terjadi di worker. */
    private function runForgotJobs(): void
    {
        config(['queue.default' => 'database']);
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);
    }

    private function used(): int
    {
        return app(MailBudget::class)->used();
    }

    /**
     * Ganti mail factory dengan yang selalu melempar saat mengirim.
     */
    private function makeTransportThrow(): void
    {
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('send')->andThrow(new \RuntimeException('SMTP down 502'));

        $factory = Mockery::mock(MailFactory::class);
        $factory->shouldReceive('mailer')->andReturn($mailer);

        $this->app->instance(MailFactory::class, $factory);
    }

    public function test_resend_transport_failure_does_not_consume_budget(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'gagal.resend@gmail.com']);
        $token = $user->createToken('uji')->plainTextToken;

        $before = $this->used();
        $this->makeTransportThrow();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/resend-verification')
            ->assertStatus(502);

        $this->assertSame($before, $this->used(), 'SMTP gagal tetapi jatah email tetap terbakar.');
    }

    public function test_web_resend_transport_failure_does_not_consume_budget(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'gagal.web.resend@gmail.com']);

        $before = $this->used();
        $this->makeTransportThrow();

        $this->actingAs($user)
            ->post('/email/verifikasi/kirim-ulang')
            ->assertRedirect();

        $this->assertSame($before, $this->used(), 'SMTP gagal (web) tetapi jatah email tetap terbakar.');
    }

    /**
     * Broker melempar: hilangkan tabel token supaya Password::sendResetLink
     * gagal di lapisan DB, bukan di transport email.
     */
    public function test_forgot_broker_failure_returns_generic_response(): void
    {
        $user = User::factory()->create(['email' => 'broker.throw@gmail.com']);
        $before = $this->used();

        Schema::drop('password_reset_tokens');

        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);

        $response->assertOk();
        $response->assertJsonStructure(['message']);
        $response->assertDontSee('SQLSTATE');
        $this->runForgotJobs();
        $this->assertSame($before, $this->used(), 'Broker gagal tetapi jatah email terbakar.');
    }

    public function test_web_forgot_broker_failure_returns_generic_redirect(): void
    {
        $user = User::factory()->create(['email' => 'broker.throw.web@gmail.com']);
        $before = $this->used();

        Schema::drop('password_reset_tokens');

        $this->from('/lupa-password')
            ->post('/lupa-password', ['email' => $user->email])
            ->assertRedirect();
        $this->runForgotJobs();

        $this->assertSame($before, $this->used(), 'Broker gagal (web) tetapi jatah email terbakar.');
    }

    /**
     * (c) Jatah habis: akun boleh dibuat, email dilewati, tetapi respons wajib
     * memberi sinyal. Sinyal yang diterima: status bukan 201, ATAU ada field
     * JSON yang menyebut email/verifikasi (mis. emailVerificationDeferred,
     * emailQueued, verificationEmailSent).
     */
    public function test_register_while_budget_exhausted_gives_a_signal(): void
    {
        config(['dmi.mail_daily_budget' => 1]);
        Notification::fake();

        // Habiskan jatah lewat jalur reset yang sah (bukan panggilan internal).
        User::factory()->create(['email' => 'pemakai.jatah@gmail.com']);
        $this->postJson('/api/auth/forgot-password', ['email' => 'pemakai.jatah@gmail.com'])
            ->assertOk();
        $this->assertSame(0, app(MailBudget::class)->remaining(), 'Prasyarat: jatah harus habis.');

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Calon Tanpa Email',
            'email' => 'tanpa.email.budget@gmail.com',
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ]);

        $this->assertDatabaseHas('users', ['email' => 'tanpa.email.budget@gmail.com']);

        $newUser = User::query()->where('email', 'tanpa.email.budget@gmail.com')->firstOrFail();
        Notification::assertNotSentTo($newUser, VerifyEmailNotification::class);

        $json = $response->json() ?? [];
        $hasFieldSignal = collect(array_keys($json))->contains(
            fn (string $key): bool => str_contains(strtolower($key), 'email')
                || str_contains(strtolower($key), 'verif')
        );

        $this->assertTrue(
            $response->status() !== 201 || $hasFieldSignal,
            'Register saat jatah habis membalas 201 generik tanpa sinyal email tertunda.'
        );
    }
}
