<?php

namespace Tests\Feature;

use App\Models\Registration;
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
        // Email akun harus sama dengan email pendaftaran (EMAIL-FOREIGN-LINK).
        $user = User::factory()->create(['email' => 'linked@example.com']);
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
        $user = User::factory()->create(['email' => 'cancel@example.com']);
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

        $user = User::factory()->create(['email' => 'gate@example.com', 'email_verified_at' => null]);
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
            ->postJson('/api/registrations', $this->payload('gate@example.com'))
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

    /**
     * Auto-claim saat login TIDAK sah tanpa bukti kepemilikan email.
     *
     * Siapa pun bisa membuat akun memakai alamat email orang lain. Kalau login
     * langsung mengklaim baris tamu beremail itu, penyerang mendapat akses ke
     * pendaftaran orang lain — termasuk tombol batalkan yang melepas kursinya.
     */
    public function test_guest_registration_is_not_claimed_on_login_without_verified_email(): void
    {
        config(['mail.delivery_configured' => false]);

        $user = User::factory()->create(['email' => 'klaim@example.com', 'password' => 'Rahasia123!']);

        // Tamu mendaftar tanpa token, dari IP berbeda agar hold-cap per IP
        // tidak ikut campur.
        $regCode = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.61'])
            ->post('/api/registrations', $this->payload('klaim@example.com'))
            ->assertCreated()
            ->json('regCode');

        $this->assertSame('', (string) Registration::query()->whereKey($regCode)->value('user_uid'));

        $token = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.62'])
            ->postJson('/api/auth/login', ['email' => 'klaim@example.com', 'password' => 'Rahasia123!'])
            ->assertOk()
            ->json('token');

        $mine = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/registrations/me')
            ->assertOk()
            ->json();

        $this->assertCount(0, $mine, 'Login tanpa verifikasi email tidak boleh mengklaim baris tamu.');
        $this->assertSame('', (string) Registration::query()->whereKey($regCode)->value('user_uid'));
    }

    /**
     * Bila pengiriman email aktif dan akun benar-benar terverifikasi, baris
     * tamu beremail sama boleh langsung menjadi miliknya.
     */
    public function test_guest_registration_is_claimed_on_login_when_email_is_verified(): void
    {
        config(['mail.delivery_configured' => true]);

        $user = User::factory()->create([
            'email' => 'klaim.verified@example.com',
            'password' => 'Rahasia123!',
            'email_verified_at' => now(),
        ]);

        $regCode = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.64'])
            ->post('/api/registrations', $this->payload('klaim.verified@example.com'))
            ->assertCreated()
            ->json('regCode');

        $token = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.65'])
            ->postJson('/api/auth/login', ['email' => 'klaim.verified@example.com', 'password' => 'Rahasia123!'])
            ->assertOk()
            ->json('token');

        $mine = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/registrations/me')
            ->assertOk()
            ->json();

        $this->assertCount(1, $mine);
        $this->assertSame($regCode, $mine[0]['regCode']);
        $this->assertSame(
            (string) $user->uid,
            (string) Registration::query()->whereKey($regCode)->value('user_uid')
        );
    }

    /**
     * Saat mailer sungguhan diaktifkan (delivery_configured=true), akun baru
     * TIDAK boleh lahir terverifikasi dan gerbang /akun harus aktif.
     */
    public function test_enabling_mail_delivery_does_not_auto_verify_new_accounts(): void
    {
        config(['mail.delivery_configured' => true]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.63'])
            ->postJson('/api/auth/register', [
                'name' => 'Belum Verifikasi',
                'email' => 'belum.verifikasi@example.com',
                'password' => 'Rahasia123!',
                'password_confirmation' => 'Rahasia123!',
            ])->assertCreated();

        $user = User::query()->where('email', 'belum.verifikasi@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at, 'Akun baru tidak boleh dicap terverifikasi.');
        $this->assertFalse($user->hasVerifiedEmail());

        // Portal harus diarahkan ke halaman verifikasi, bukan dibuka.
        $this->actingAs($user)
            ->get('/akun')
            ->assertRedirect('/email/verifikasi');
    }
}
