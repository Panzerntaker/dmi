<?php

namespace Tests\Feature;

use App\Models\Registration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REGRESI 102-01 — batas 1 hold per (IP, program, batch) pada intake.
 *
 * `assertIpHoldAllowance()` (RegistrationIntakeService) adalah count-then-act
 * tanpa lock/indeks. Di produksi (MySQL, REPEATABLE READ) 10 request paralel
 * membaca snapshot count=0 yang sama lalu masing-masing insert: 7x201
 * (OPFOR102-01, MySQL scratch). Di SQLite transaksi IMMEDIATE men-serialize
 * penulis, count selalu segar, jadi burst sekuensial/paralel di SQLite
 * TIDAK mereproduksi celahnya — test ini bisa PASS di HEAD SQLite tanpa
 * berarti bug tertutup. Yang dikunci di sini adalah INVARIANT yang harus
 * berlaku di driver mana pun: 10 email berbeda, nomor berbeda, IP sama,
 * kohort sama -> tepat 1 sukses, 9 ditolak pesan hold.
 *
 * Burst dibuat SEKUENSIAL (satu call selesai sebelum berikutnya) dan limiter
 * `registrations` (4/menit per IP) dinetralkan via RateLimiter::clear agar
 * penolakan yang teramati benar-benar dari assertIpHoldAllowance, bukan 429.
 * Untuk membuktikan celah MySQL secara nyata perlu harness MySQL paralel
 * (di luar phpunit SQLite repo); test ini menjaga invariant-nya.
 *
 * Ekspektasi di HEAD 647b056 (SQLite): PASS — lihat notes di 112-security3.
 * Pasca-fix (serialisasi per batch di depan cek, atau constraint): PASS juga.
 */
class OrchIpHoldBurstSequentialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();

        // Limiter `registrations` default (4/menit per IP) mencegat burst
        // sebelum assertIpHoldAllowance jalan. IP sumber test didaftarkan
        // sebagai allowlist institusi (10/menit, 200/jam) supaya yang teramati
        // murni invariant IP-hold, bukan 429. Invariant-nya tetap 1 hold.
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

    public function test_sequential_burst_same_ip_same_cohort_only_one_hold_succeeds(): void
    {
        $created = 0;
        $holdRejections = 0;

        for ($i = 1; $i <= 10; $i++) {
            $response = $this->postJson('/api/registrations', $this->payload($i));

            if ($response->status() === 201) {
                $created++;
            } elseif ($response->status() === 422
                && str_contains((string) $response->json('errors.email.0'), 'Sudah ada pendaftaran aktif untuk jadwal ini dari koneksi Anda')) {
                $holdRejections++;
            }
        }

        $this->assertSame(1, $created, 'Tepat 1 dari 10 request sekuensial se-IP harus sukses (102-01).');
        $this->assertSame(9, $holdRejections, '9 request sisanya harus ditolak assertIpHoldAllowance, bukan 429/422 lain.');
        $this->assertSame(
            1,
            Registration::query()->where('consent_ip_hash', sha1('127.0.0.1'))->where('program_id', 'bi-analyst')->count(),
            'Hanya 1 baris holding boleh lahir dari IP ini pada kohort yang sama.'
        );
    }

    /**
     * Guard: IP berbeda tetap boleh mendaftar kohort yang sama (invariant
     * hanya per-IP, bukan kunci global kohort).
     */
    public function test_different_ip_still_allowed_after_first_hold_same_cohort(): void
    {
        $this->postJson('/api/registrations', $this->payload(1))->assertCreated();

        $other = $this->payload(2);
        $other['email'] = 'burst-iphold-lain@example.com';
        $other['phone'] = '08121999999';

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])
            ->postJson('/api/registrations', $other)
            ->assertCreated();

        $this->assertSame(2, Registration::query()->count());
    }
}
