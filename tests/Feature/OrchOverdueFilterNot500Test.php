<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REGRESI 101-02 — GET /admin/pendaftaran?filter=overdue selalu 500.
 *
 * Cabang overdue (Web/AdminController::registrations) memanggil
 * chunkById(200, ..., 'id', 'DESC'), padahal tabel registrations tidak
 * punya kolom `id` — PK-nya string `reg_code` (migration 000006).
 * chunkById melempar RuntimeException "column is not present in the query
 * result" sebelum filter selesai: tab overdue tak bisa dibuka sama sekali.
 *
 * Test minimal saja: satu baris overdue (tanggal batch lampau) + satu
 * baris belum overdue. Bukan soal 20k di STB (101-03) — cukup membuktikan
 * filter tidak 500 dan baris lampau benar-benar tampil.
 *
 * Ekspektasi: FAIL (500) di HEAD 647b056, PASS pasca-fix (chunk pakai
 * reg_code, atau paginate manual).
 */
class OrchOverdueFilterNot500Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function makeRegistration(string $code, string $start, string $end, string $status = Registration::STATUS_PENDING): Registration
    {
        return Registration::create([
            'reg_code' => $code,
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Program Uji Overdue',
            'scheme' => 'mandiri',
            'batch_label' => 'Batch Uji '.$code,
            'batch_place' => 'Kampus Uji',
            'batch_start_date' => $start,
            'batch_end_date' => $end,
            'full_name' => 'Peserta '.$code,
            'email' => strtolower($code).'@example.com',
            'phone' => '081200000000',
            'phone_norm' => '6281200000000',
            'affiliation' => 'Umum',
            'total_price' => 100000,
            'status' => $status,
            'hold_expires_at' => now()->addHour(),
            'consent_at' => now(),
            'consent_ip_hash' => sha1('127.0.0.1'),
            'admin_note' => '',
        ]);
    }

    public function test_overdue_filter_returns_ok_and_shows_only_overdue_row(): void
    {
        $admin = User::factory()->admin()->create();

        $past = now()->subDays(30)->toDateString();
        $pastEnd = now()->subDays(28)->toDateString();
        $future = now()->addDays(14)->toDateString();
        $futureEnd = now()->addDays(16)->toDateString();

        $this->makeRegistration('REG-OVD-PAST', $past, $pastEnd);
        $this->makeRegistration('REG-OVD-FUTR', $future, $futureEnd);

        $response = $this->actingAs($admin)
            ->get('/admin/pendaftaran?filter=overdue')
            ->assertOk();

        $response->assertSee('REG-OVD-PAST');
        $response->assertDontSee('REG-OVD-FUTR');
    }
}
