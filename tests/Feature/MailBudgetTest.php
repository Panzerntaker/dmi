<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Anggaran email harian (plan Resend: 100/hari).
 *
 * wave-19: reserve() kini mengembalikan token reservasi (string|null,
 * bukan bool) — assertion test diperbarui ke assertNotNull/assertNull
 * (semantik sama: berhasil vs kuota habis).
 *
 * Throttle yang ada tidak cukup: satu akun terdaftar tetap bisa memicu ~1 email
 * per menit lewat /lupa-password, cukup menghabiskan kuota harian dari satu IP.
 */
class MailBudgetTest extends TestCase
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

    public function test_budget_stops_sending_and_stops_creating_reset_tokens(): void
    {
        config(['dmi.mail_daily_budget' => 2]);
        $user = User::factory()->create(['email' => 'anggaran@gmail.com']);

        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
                ->assertOk()
                ->assertJsonPath('passwordResetAvailable', true);
            // Reset token per akun punya throttle 60 detik; lewati agar tiap
            // percobaan benar-benar mengirim.
            $this->travel(61)->seconds();
        }

        $before = DB::table('password_reset_tokens')->count();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('passwordResetAvailable', false);

        $this->assertSame($before, DB::table('password_reset_tokens')->count(), 'Token baru dibuat padahal anggaran email habis.');
    }

    public function test_budget_is_counted_per_day(): void
    {
        config(['dmi.mail_daily_budget' => 1]);
        $budget = app(MailBudget::class);

        $this->assertNotNull($budget->reserve());
        $this->assertNull($budget->reserve());
        $this->assertSame(0, $budget->remaining());

        // Hari berikutnya: kunci berubah, anggaran penuh lagi.
        $this->travel(1)->days();
        cache()->flush();
        $this->assertNotNull(app(MailBudget::class)->reserve());
    }

    /**
     * W3A9-MAILBUDGET-HASCAPACITY-RACE: reservasi harus atomik.
     *
     * Pola lama `hasCapacity() -> kirim -> consume()` bisa mengirim lebih banyak
     * daripada batas (terukur 6 email terkirim dengan limit 2 pada cache file,
     * enam worker paralel). reserve() menutup celah itu: cek dan pesan terjadi
     * di dalam satu lock.
     */
    public function test_reserve_never_exceeds_the_limit_even_under_repeated_calls(): void
    {
        config(['dmi.mail_daily_budget' => 2]);
        $budget = app(MailBudget::class);

        $granted = 0;
        for ($i = 0; $i < 10; $i++) {
            if ($budget->reserve()) {
                $granted++;
            }
        }

        $this->assertSame(2, $granted, 'Reservasi melebihi batas harian.');
        $this->assertSame(0, $budget->remaining());
    }

    public function test_refund_returns_an_unused_reservation(): void
    {
        config(['dmi.mail_daily_budget' => 1]);
        $budget = app(MailBudget::class);

        $this->assertNotNull($budget->reserve());
        $this->assertNull($budget->reserve());

        // Pengiriman gagal -> jatah kembali, satu email sah masih bisa dikirim.
        $budget->refund();
        $this->assertSame(1, $budget->remaining());
        $this->assertNotNull($budget->reserve());
    }

    public function test_resend_verification_reports_exhausted_budget(): void
    {
        config(['dmi.mail_daily_budget' => 1]);
        $user = User::factory()->unverified()->create(['email' => 'anggaran2@gmail.com']);
        $token = $user->createToken('uji')->plainTextToken;

        // Pakai jatah pertama untuk jalur lain.
        app(MailBudget::class)->reserve();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/resend-verification')
            ->assertStatus(429);
    }
}
