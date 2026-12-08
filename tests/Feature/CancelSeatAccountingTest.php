<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresi CANCEL-EXPIRED-DOUBLE-RELEASE.
 *
 * Scheduler `registrations:expire-holds` sudah mengembalikan kursi saat baris
 * ditandai expired. Membatalkan baris itu tidak boleh menambah kursi kedua.
 */
class CancelSeatAccountingTest extends TestCase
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

    private function seats(): int
    {
        return (int) ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->firstOrFail()
            ->seats;
    }

    private function registerFor(User $user, string $email): string
    {
        $token = $user->createToken('test')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', $this->payload($email))
            ->assertCreated()
            ->json('regCode');
    }

    public function test_cancelling_an_expired_registration_does_not_release_the_seat_twice(): void
    {
        $user = User::factory()->create(['email' => 'expired.cancel@example.com']);
        $before = $this->seats();

        $regCode = $this->registerFor($user, 'expired.cancel@example.com');
        $this->assertSame($before - 1, $this->seats());

        // Tiru scheduler: hold lewat, baris jadi expired, kursi kembali.
        Registration::query()->whereKey($regCode)->update(['hold_expires_at' => now()->subMinutes(5)]);
        $this->artisan('registrations:expire-holds')->assertSuccessful();

        $this->assertSame('expired', Registration::query()->whereKey($regCode)->firstOrFail()->status);
        $this->assertSame($before, $this->seats(), 'Expire mengembalikan kursi tepat satu kali.');

        // Pembatalan baris expired hanya mengubah status; kursi TIDAK bertambah.
        $token = $user->createToken('cancel')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame($before, $this->seats(), 'Cancel baris expired tidak boleh menambah kursi hantu.');
    }

    public function test_cancelling_a_pending_registration_releases_exactly_one_seat(): void
    {
        $user = User::factory()->create(['email' => 'pending.cancel@example.com']);
        $before = $this->seats();

        $regCode = $this->registerFor($user, 'pending.cancel@example.com');
        $this->assertSame($before - 1, $this->seats());

        $token = $user->createToken('cancel')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk();

        $this->assertSame($before, $this->seats());

        // Idempoten: pembatalan kedua tidak menambah kursi lagi.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk();

        $this->assertSame($before, $this->seats());
    }

    public function test_web_cancel_of_an_expired_registration_does_not_inflate_seats(): void
    {
        $user = User::factory()->create(['email' => 'web.expired@example.com']);
        $before = $this->seats();

        $regCode = $this->registerFor($user, 'web.expired@example.com');
        Registration::query()->whereKey($regCode)->update(['hold_expires_at' => now()->subMinutes(5)]);
        $this->artisan('registrations:expire-holds')->assertSuccessful();

        $this->actingAs($user)
            ->patch("/akun/pendaftaran/{$regCode}/batal")
            ->assertRedirect();

        $this->assertSame('expired', Registration::query()->whereKey($regCode)->firstOrFail()->status);
        $this->assertSame($before, $this->seats());
    }
}
