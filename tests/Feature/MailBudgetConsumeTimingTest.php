<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * MB-01 / AUTH380-04: jatah email hanya dipakai saat email BENAR-BENAR dikirim,
 * dan pendaftaran akun ikut memakai anggaran yang sama.
 *
 * Sebelumnya `MailBudget::consume()` dipanggil sebelum broker, sehingga email
 * yang tidak terdaftar pun membakar kuota. Penyerang anonim cukup mengirim
 * alamat acak untuk menghabiskan 90/hari, lalu pengguna sah tidak bisa reset.
 */
class MailBudgetConsumeTimingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'dmi.forgot_response_floor_ms' => 1,
            'mail.delivery_configured' => true,
            'app.url' => 'https://dharmasagi.example.com',
            'auth.resets.url' => 'https://dharmasagi.example.com/reset-password',
        ]);
    }

    private function used(): int
    {
        return app(MailBudget::class)->used();
    }

    /** Broker forgot kini job antrean database (LANE AUTH #1/#2) — jalankan worker sebelum assert budget/token. */
    private function runForgotJobs(): void
    {
        config(['queue.default' => 'database']);
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default']);
    }

    public function test_unknown_email_does_not_consume_the_email_budget(): void
    {
        $before = $this->used();

        $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada@gmail.com'])
            ->assertOk();
        $this->runForgotJobs();

        $this->assertSame($before, $this->used(), 'Email yang tidak terdaftar membakar jatah kuota.');
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_known_email_consumes_exactly_one_unit(): void
    {
        User::factory()->create(['email' => 'ada.akun@gmail.com']);
        $before = $this->used();

        $this->postJson('/api/auth/forgot-password', ['email' => 'ada.akun@gmail.com'])
            ->assertOk();

        $this->assertSame($before + 1, $this->used());
    }

    /**
     * Regresi double-refund: broker MELEMPAR exception tidak boleh
     * mengembalikan jatah dua kali.
     *
     * Sebelumnya `refund()` dipanggil di cabang catch DAN di cabang
     * `$status !== RESET_LINK_SENT` (karena catch menyetel $status=null).
     * Terukur: used 2 -> 0 padahal seharusnya 2 -> 1. Setiap exception
     * menghilangkan satu jatah, sehingga pemakaian bisa melampaui batas keras
     * harian provider.
     */
    public function test_broker_exception_refunds_exactly_once(): void
    {
        User::factory()->create(['email' => 'gagal.infra@gmail.com']);

        // Reservasi lain supaya kelihatan kalau ada refund berlebih.
        app(MailBudget::class)->reserve();
        $before = $this->used();
        $this->assertSame(1, $before);

        \Illuminate\Support\Facades\Password::shouldReceive('sendResetLink')
            ->once()
            ->andThrow(new \RuntimeException('tabel token hilang'));

        $this->postJson('/api/auth/forgot-password', ['email' => 'gagal.infra@gmail.com'])
            ->assertOk();
        $this->runForgotJobs();

        $this->assertSame($before, $this->used(), 'Refund terjadi lebih dari sekali: jatah hilang.');
    }

    public function test_register_sends_verification_through_the_budget(): void
    {
        config(['dmi.mail_daily_budget' => 1]);

        // Habiskan jatah lewat jalur lain.
        app(MailBudget::class)->reserve();
        $this->assertSame(0, app(MailBudget::class)->remaining());

        // Pendaftaran tetap berhasil, tetapi TIDAK boleh mengirim email dan
        // TIDAK boleh menambah jatah.
        $this->postJson('/api/auth/register', [
            'name' => 'Calon Peserta',
            'email' => 'calon.budget@gmail.com',
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'calon.budget@gmail.com']);
        $this->assertSame(0, app(MailBudget::class)->remaining(), 'Register memakai jatah di luar anggaran.');
    }

    /**
     * Jatah MASIH ADA: register harus benar-benar mengirim verifikasi dan
     * memakai tepat satu jatah (bukan nol, bukan dua).
     */
    public function test_register_with_available_budget_sends_and_consumes_exactly_one(): void
    {
        config(['dmi.mail_daily_budget' => 5]);
        Notification::fake();

        $before = $this->used();

        $this->postJson('/api/auth/register', [
            'name' => 'Calon Berjatah',
            'email' => 'calon.berjatah@gmail.com',
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ])->assertCreated();

        config(['queue.default' => 'database']); // worker di bawah membaca tabel jobs (100-03)
        // OPFOR100-03: verifikasi register kini job antrian database —
        // jalankan worker dulu, baru assertion terkirim berlaku.
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default'])->assertSuccessful();
        $user = User::query()->where('email', 'calon.berjatah@gmail.com')->firstOrFail();
        Notification::assertSentTo($user, VerifyEmailNotification::class);
        $this->assertSame($before + 1, $this->used(), 'Register dengan jatah ada harus memakai tepat satu jatah.');
    }

    /**
     * Jalur WEB: email asing tidak memakai jatah, email terdaftar memakai satu.
     */
    public function test_web_forgot_only_consumes_for_a_registered_email(): void
    {
        $before = $this->used();

        $this->from('/lupa-password')
            ->post('/lupa-password', ['email' => 'tidak.ada.web@gmail.com'])
            ->assertRedirect();
        $this->runForgotJobs();

        $this->assertSame($before, $this->used(), 'Email asing (web) membakar jatah.');

        User::factory()->create(['email' => 'ada.web.budget@gmail.com']);
        $beforeKnown = $this->used();

        $this->post('/lupa-password', ['email' => 'ada.web.budget@gmail.com'])
            ->assertRedirect();

        $this->assertSame($beforeKnown + 1, $this->used(), 'Email terdaftar (web) tidak memakai satu jatah.');
    }

    /**
     * Throttle ganda: saat limit sudah tercapai, percobaan berikutnya tidak
     * menambah hit/`used` (baik lewat broker throttle maupun budget penuh).
     */
    public function test_second_request_at_limit_does_not_increase_hits(): void
    {
        config(['dmi.mail_daily_budget' => 1]);
        User::factory()->create(['email' => 'batas.jatah@gmail.com']);

        $this->from('/lupa-password')
            ->post('/lupa-password', ['email' => 'batas.jatah@gmail.com'])
            ->assertRedirect();

        $this->assertSame(1, $this->used(), 'Permintaan pertama harus memakai satu jatah.');
        $this->assertSame(0, app(MailBudget::class)->remaining());

        // Lewati throttle broker (60 detik) supaya yang menahan memang budget.
        $this->travel(61)->seconds();

        $this->post('/lupa-password', ['email' => 'batas.jatah@gmail.com'])
            ->assertRedirect();

        $this->assertSame(1, $this->used(), 'Permintaan kedua saat limit menambah hit anggaran.');
    }
}
