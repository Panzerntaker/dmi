<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresi EMAIL-FOREIGN-LINK.
 *
 * Akun yang sudah masuk tidak boleh mendaftarkan email orang lain: baris akan
 * tercatat milik penyerang sambil menahan email korban selama hold.
 */
class ForeignEmailRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function payload(string $email): array
    {
        return [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Uji',
            'email' => $email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ];
    }

    public function test_authenticated_registration_with_a_foreign_email_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'akun.sendiri@example.com']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload('korban.lain@example.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email')
            ->assertJsonPath('errors.email.0', 'Email pendaftaran harus sesuai dengan email akun Anda.');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_authenticated_registration_with_own_email_still_works(): void
    {
        $user = User::factory()->create(['email' => 'akun.sendiri@example.com']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload('AKUN.SENDIRI@example.com'))
            ->assertCreated()
            ->assertJsonPath('userId', $user->uid);

        $this->assertSame(1, Registration::query()->count());
    }

    public function test_guest_registration_is_rejected(): void
    {
        // Wave-26: pendaftaran wajib akun — tamu mendapat 401, bukan baris guest.
        $this->postJson('/api/registrations', $this->payload('tamu@example.com'))
            ->assertStatus(401);

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_guest_web_registration_redirects_to_login(): void
    {
        $this->post('/daftar', $this->payload('tamu.web@example.com'))
            ->assertRedirect('/masuk');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_web_registration_with_a_foreign_email_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'akun.web@example.com']);

        $this->actingAs($user)
            ->post('/daftar', $this->payload('korban.web@example.com'))
            ->assertSessionHasErrors('email');

        $this->assertSame(0, Registration::query()->count());
    }
}
