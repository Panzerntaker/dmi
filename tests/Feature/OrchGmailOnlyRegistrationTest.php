<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ORCH-0652-RESEND/GMAIL — keputusan Hans: akun BARU wajib email @gmail.com.
 *
 * Batas yang disepakati: aturan hanya untuk pendaftaran akun (POST /api/auth/register
 * dan /daftar-akun). Login akun lama non-gmail, inquiry, pendaftaran program
 * oleh akun lama, dan akun admin lama TIDAK boleh ikut diblokir.
 *
 * Ekspektasi: FAIL di 75d7ec7 (semua domain diterima), PASS setelah patch 7269.
 */
class OrchGmailOnlyRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function apiPayload(string $email): array
    {
        return [
            'name' => 'Calon Peserta',
            'email' => $email,
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ];
    }

    public function test_gmail_domain_is_accepted(): void
    {
        $this->postJson('/api/auth/register', $this->apiPayload('peserta.baru@gmail.com'))
            ->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'peserta.baru@gmail.com']);
    }

    public function test_googlemail_alias_is_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->apiPayload('peserta.legacy@googlemail.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'peserta.legacy@googlemail.com']);
    }

    public function test_non_gmail_domain_is_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->apiPayload('peserta.kantor@example.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'peserta.kantor@example.com']);
    }

    /**
     * Domain jahat yang berakhir dengan "gmail.com" tetapi bukan gmail.com.
     */
    public function test_lookalike_subdomain_is_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->apiPayload('penyusup@gmail.com.example.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'penyusup@gmail.com.example.com']);
    }

    public function test_uppercase_gmail_is_normalized_to_lowercase(): void
    {
        $this->postJson('/api/auth/register', $this->apiPayload('Peserta.KapitaL@GMAIL.COM'))
            ->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'peserta.kapital@gmail.com']);
    }

    public function test_web_registration_rejects_non_gmail(): void
    {
        $this->from('/daftar-akun')
            ->post('/daftar-akun', [
                'name' => 'Calon Web',
                'email' => 'calon.web@example.com',
                'password' => 'RahasiaPanjang123',
                'password_confirmation' => 'RahasiaPanjang123',
            ])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'calon.web@example.com']);
    }

    /**
     * Guard: aturan register tidak boleh berlaku surut ke akun lama.
     */
    public function test_existing_non_gmail_user_can_still_login(): void
    {
        User::factory()->create([
            'email' => 'akun.lama@example.com',
            'password' => 'SandiLama123',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'akun.lama@example.com',
            'password' => 'SandiLama123',
        ])->assertOk()->assertJsonStructure(['user', 'token']);
    }

    /**
     * Guard: akun lama non-gmail yang sudah ada tetap bisa mendaftar program
     * (aturan gmail hanya di pembuatan akun). Tamu tanpa akun ditolak 401
     * sejak Wave-26.
     */
    public function test_existing_non_gmail_account_can_still_register_program(): void
    {
        $this->seedCatalog();

        $user = User::factory()->create(['email' => 'tamu.kantor@example.com']);

        $this->actingAs($user, 'sanctum')->postJson('/api/registrations', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Tamu',
            'email' => 'tamu.kantor@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertCreated();

        $this->assertSame(1, Registration::query()->count());
    }

    /**
     * Plan §1.4: domain divalidasi SEBELUM cek duplikat, supaya aturan gmail
     * tidak berubah menjadi oracle keberadaan akun. Email non-gmail yang sudah
     * terdaftar tetap ditolak oleh aturan domain (422), bukan dibalas generik.
     */
    public function test_existing_non_gmail_email_is_rejected_by_domain_rule_first(): void
    {
        User::factory()->create(['email' => 'lama.kantor@example.com']);

        $this->postJson('/api/auth/register', $this->apiPayload('lama.kantor@example.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    /**
     * Guard anti-enumerasi: email gmail yang SUDAH terdaftar tetap dibalas
     * 201 generik seperti email baru, bukan pesan duplikat.
     */
    public function test_existing_gmail_email_still_returns_generic_created(): void
    {
        User::factory()->create(['email' => 'sudah.ada@gmail.com']);

        $this->postJson('/api/auth/register', $this->apiPayload('sudah.ada@gmail.com'))
            ->assertCreated();
    }

    /**
     * Guard: akun lama non-gmail tetap bisa meminta reset kata sandi
     * (respons seragam 200; flag tergantung kesiapan server).
     */
    public function test_existing_non_gmail_user_can_still_request_password_reset(): void
    {
        config(['dmi.forgot_response_floor_ms' => 10]);
        User::factory()->create(['email' => 'lama.reset@example.com']);

        $this->postJson('/api/auth/forgot-password', ['email' => 'lama.reset@example.com'])
            ->assertOk()
            ->assertJsonStructure(['message']);
    }
}
