<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationLinkageTest extends TestCase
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

    public function test_registration_with_token_is_linked_to_the_user(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload('linked@example.com'));

        $response->assertCreated();
        $this->assertSame($user->uid, $response->json('userId'));

        // Peserta harus bisa melihat pendaftarannya sendiri.
        $mine = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/registrations/me')->assertOk();

        $this->assertCount(1, $mine->json());
        $this->assertSame('linked@example.com', $mine->json('0.email'));
    }

    public function test_guest_registration_still_works_without_token(): void
    {
        $response = $this->postJson('/api/registrations', $this->payload('guest@example.com'));

        $response->assertCreated();
        $this->assertSame('', $response->json('userId'));
    }

    public function test_invalid_token_is_treated_as_guest(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer not-a-real-token')
            ->postJson('/api/registrations', $this->payload('badtoken@example.com'));

        $response->assertCreated();
        $this->assertSame('', $response->json('userId'));
    }

    public function test_owner_can_cancel_own_registration(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $regCode = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload('cancel@example.com'))
            ->assertCreated()->json('regCode');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk();
    }

    /**
     * Gerbang verifikasi email pada aksi yang melepas kursi.
     *
     * Default server ini `MAIL_MAILER=log`, jadi penegakan NONAKTIF — kalau
     * dipaksa aktif, peserta baru akan terkunci permanen karena tautan
     * verifikasi tidak pernah terkirim. Tes ini mengunci kedua sisi.
     */
    public function test_cancel_requires_verified_email_only_when_delivery_is_configured(): void
    {
        config(['mail.delivery_configured' => false]);

        $user = User::factory()->create(['email_verified_at' => null]);
        $token = $user->createToken('test')->plainTextToken;

        $regCode = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload('gate@example.com'))
            ->assertCreated()->json('regCode');

        // Pengiriman email belum aktif -> tidak boleh memblokir apa pun.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk();

        // Setelah SMTP dikonfigurasi, akun tanpa verifikasi ditolak.
        config(['mail.delivery_configured' => true]);

        $regCode2 = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload('gate2@example.com'))
            ->assertCreated()->json('regCode');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode2}/cancel")
            ->assertStatus(403)
            ->assertJsonPath('emailVerified', false);

        // Setelah email diverifikasi, aksi kembali diizinkan.
        $user->forceFill(['email_verified_at' => now()])->save();
        // Guard menyimpan objek user dari request sebelumnya; buang cache-nya
        // supaya request berikutnya membaca baris yang sudah diverifikasi.
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode2}/cancel")
            ->assertOk();
    }
}
