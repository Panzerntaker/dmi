<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TODO100 #34/#35 (OPFOR122 seat4): perilaku hold kedaluwarsa.
 *
 * #34 "hold-extension renew tanpa plafon": TIDAK ADA jalur renew publik di
 * kode @HEAD — `hold_expires_at` hanya ditulis RegistrationIntakeService
 * saat create; satu-satunya pembaca adalah ExpireRegistrationHolds. Test (b)
 * membuktikan konsekuensinya: percobaan register ulang saat hold masih
 * aktif ditolak, bukan memperpanjang hold yang ada.
 *
 * #35 "post-expire same-email 201": pendaftaran lama yang sudah `expired`
 * bukan HOLDING_STATUSES, jadi email yang sama boleh mendaftar ulang.
 * Itu by-design (peserta sah yang telat bayar), dikunci oleh test (a)
 * supaya perubahan perilaku nanti terlihat sebagai kegagalan sadar.
 */
class OrchHoldExpiryRenewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        config(['dmi.registration_ip_allowlist' => ['127.0.0.1']]);
    }

    private function reg(): \Illuminate\Testing\TestResponse
    {
        $user = User::query()->where('email', 'kedaluwarsa@example.com')->first()
            ?? User::factory()->create(['email' => 'kedaluwarsa@example.com']);

        return $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload());
    }

    private function payload(): array
    {
        return [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Kedaluwarsa',
            'email' => 'kedaluwarsa@example.com',
            'phone' => '08121988888',
            'affiliation' => 'Umum',
            'consent' => '1',
        ];
    }

    public function test_same_email_may_register_again_after_prior_row_expired(): void
    {
        $first = $this->reg();
        $first->assertCreated();

        $reg = Registration::query()->where('email', 'kedaluwarsa@example.com')->firstOrFail();
        $reg->update([
            'status' => Registration::STATUS_EXPIRED,
            'hold_expires_at' => now()->subHour(),
        ]);

        $second = $this->reg();
        $second->assertCreated();

        $this->assertSame(
            2,
            Registration::query()->where('email', 'kedaluwarsa@example.com')->count(),
            'Row expired lama + row pending baru harus sama-sama ada.'
        );
        $this->assertSame(
            1,
            Registration::query()->where('email', 'kedaluwarsa@example.com')
                ->whereIn('status', Registration::HOLDING_STATUSES)->count()
        );
    }

    public function test_active_hold_cannot_be_extended_by_reregistering(): void
    {
        $this->reg()->assertCreated();

        $reg = Registration::query()->where('email', 'kedaluwarsa@example.com')->firstOrFail();
        $originalExpiry = $reg->hold_expires_at;

        // Percobaan kedua saat hold aktif: bukan "renew", harus ditolak.
        $this->reg()->assertStatus(422);

        $reg->refresh();
        $this->assertTrue(
            $reg->hold_expires_at->equalTo($originalExpiry),
            'hold_expires_at tidak boleh berubah akibat request publik mana pun.'
        );
        $this->assertSame(1, Registration::query()->where('email', 'kedaluwarsa@example.com')->count());
    }
}
