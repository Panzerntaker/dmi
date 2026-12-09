<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_unknown_email_does_not_consume_the_email_budget(): void
    {
        $before = $this->used();

        $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada@gmail.com'])
            ->assertOk();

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

    public function test_register_sends_verification_through_the_budget(): void
    {
        config(['dmi.mail_daily_budget' => 1]);

        // Habiskan jatah lewat jalur lain.
        app(MailBudget::class)->consume();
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
}
