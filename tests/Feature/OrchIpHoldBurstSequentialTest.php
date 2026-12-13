<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * NAT-HOLD-LOCKOUT (Wave-26): kunci hold per user_uid, bukan per IP.
 *
 * Era lama invariant-nya "1 hold per (IP, program, batch)" — itu
 * memblokir peserta sah di balik NAT kantor/kampus yang sama. Kini:
 * 10 akun berbeda dari IP sama pada kohort sama semuanya boleh berhasil;
 * akun yang SAMA hanya boleh 1 hold aktif per (program, batch).
 * Burst sekuensial per-akun dikunci di sini sebagai regresi.
 *
 * Limiter `registrations` per IP tetap aktif di layer throttle; IP sumber
 * test didaftarkan sebagai allowlist institusi (10/menit) supaya penolakan
 * yang teramati murni dari assertUserHoldAllowance, bukan 429.
 */
class OrchIpHoldBurstSequentialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        config(['dmi.registration_ip_allowlist' => ['127.0.0.1']]);
    }

    private function payload(int $i): array
    {
        return [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Burst '.$i,
            'email' => 'burst-iphold-'.$i.'@example.com',
            'phone' => '08121'.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            'affiliation' => 'Umum',
            'consent' => '1',
        ];
    }

    private function account(int $i): User
    {
        return User::factory()->create(['email' => 'burst-iphold-'.$i.'@example.com']);
    }

    public function test_sequential_burst_same_ip_same_cohort_only_one_hold_succeeds(): void
    {
        $user = $this->account(1);
        $created = 0;
        $holdRejections = 0;

        for ($i = 1; $i <= 10; $i++) {
            $response = $this->actingAs($user, 'sanctum')
                ->postJson('/api/registrations', $this->payload(1));

            if ($response->status() === 201) {
                $created++;
            } elseif ($response->status() === 422
                && $response->json('errors.email.0') !== null) {
                // Penolakan per-akun: duplicate-email aktif (dicek sebelum
                // user-hold allowance) — keduanya 422 field email, bukan 429.
                $holdRejections++;
            }
        }

        $this->assertSame(1, $created, 'Tepat 1 dari 10 request sekuensial akun sama harus sukses.');
        // Request berikutnya ditolak duplicate-email (422) — dan setelah
        // kuota throttle registrations (3/jam per email, 10/menit per IP)
        // habis, sisanya 429. Keduanya sah; yang dikunci: tidak ada 201 kedua.
        $this->assertGreaterThanOrEqual(1, $holdRejections, 'Minimal satu penolakan 422 per-akun harus teramati.');
        $this->assertSame(
            1,
            Registration::query()->where('user_uid', $user->uid)->where('program_id', 'bi-analyst')->count(),
            'Hanya 1 baris holding boleh lahir untuk akun ini pada kohort yang sama.'
        );
    }

    public function test_different_ip_still_allowed_after_first_hold_same_cohort(): void
    {
        $this->actingAs($this->account(1), 'sanctum')
            ->postJson('/api/registrations', $this->payload(1))->assertCreated();

        $other = $this->payload(2);
        $other['email'] = 'burst-iphold-lain@example.com';
        $other['phone'] = '08121999999';

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])
            ->actingAs(User::factory()->create(['email' => 'burst-iphold-lain@example.com']), 'sanctum')
            ->postJson('/api/registrations', $other)
            ->assertCreated();

        $this->assertSame(2, Registration::query()->count());
    }

    public function test_two_accounts_same_nat_ip_both_succeed(): void
    {
        $this->actingAs($this->account(1), 'sanctum')
            ->postJson('/api/registrations', $this->payload(1))->assertCreated();

        $this->actingAs($this->account(2), 'sanctum')
            ->postJson('/api/registrations', $this->payload(2))->assertCreated();

        $this->assertSame(2, Registration::query()->count());
    }
}
