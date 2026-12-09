<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Halaman /verifikasi-email harus jujur soal ketersediaan pengiriman.
 *
 * Keputusan Hans: yang diaktifkan adalah VERIFIKASI EMAIL BERLINK (setara OTP),
 * bukan OTP numerik. Tanpa mailer yang benar-benar mengirim
 * (`mail.delivery_configured=false`), halaman tidak boleh menjanjikan tautan
 * terkirim dan tidak boleh menawarkan tombol kirim ulang.
 */
class EmailVerificationHonestyTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_hides_resend_when_delivery_is_not_configured(): void
    {
        config(['mail.delivery_configured' => false]);

        $user = User::factory()->unverified()->create(['email' => 'belum.verif@gmail.com']);

        $this->actingAs($user)
            ->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Pengiriman email belum diaktifkan')
            ->assertDontSee('Kirim Ulang Tautan')
            ->assertDontSee('Kami telah mengirim tautan verifikasi');
    }

    public function test_page_offers_resend_when_delivery_is_configured(): void
    {
        config(['mail.delivery_configured' => true]);

        $user = User::factory()->unverified()->create(['email' => 'belum.verif2@gmail.com']);

        $this->actingAs($user)
            ->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Kami telah mengirim tautan verifikasi')
            ->assertSee('Kirim Ulang Tautan');
    }

    public function test_api_resend_reports_unavailable_instead_of_pretending(): void
    {
        config(['mail.delivery_configured' => false]);

        $user = User::factory()->unverified()->create(['email' => 'belum.verif3@gmail.com']);
        $token = $user->createToken('uji')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/resend-verification')
            ->assertOk()
            ->assertJsonPath('emailVerificationAvailable', false);
    }
}
