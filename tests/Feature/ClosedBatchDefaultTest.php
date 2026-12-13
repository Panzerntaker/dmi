<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jadwal tertutup tidak boleh menjadi pilihan default.
 *
 * Server menolak pendaftaran ke batch yang tanggal akhirnya sudah lewat
 * (RegistrationIntakeService::assertBatchSelectable). Kalau UI tetap memilih
 * batch tertutup secara default, pengunjung yang mengisi formulir tanpa
 * menyentuh dropdown "Jadwal" selalu ditolak pada percobaan pertama.
 *
 * Sebelum perbaikan ini, ketiga pemilih jadwal (form halaman program, drawer
 * katalog, modal daftar) semuanya memilih indeks 0 — dan di seluruh data seed,
 * batch indeks 0 sudah selesai.
 */
class ClosedBatchDefaultTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    /**
     * Tandai batch tertentu sebagai sudah selesai dengan tanggal kolom, yang
     * dipakai BatchScheduleService lebih dulu daripada tanggal di label.
     */
    private function closeBatch(string $programId, int $index): void
    {
        $batches = ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $batch = $batches->get($index);
        $this->assertNotNull($batch, 'Indeks batch tidak ditemukan.');

        $batch->forceFill([
            'start_date' => now()->subDays(10)->toDateString(),
            'end_date' => now()->subDays(8)->toDateString(),
        ])->save();
    }

    public function test_program_page_preselects_first_open_batch(): void
    {
        $this->closeBatch('bi-analyst', 0);

        // Form hanya tampil untuk pengguna login (Wave-26).
        $html = $this->actingAs(\App\Models\User::factory()->create())
            ->get('/katalog/bi-analyst')->assertOk()->getContent();

        // Batch 0 tertutup -> tidak boleh terpilih dan harus nonaktif.
        $this->assertDoesNotMatchRegularExpression('/<option value="0"[^>]*\bselected\b/', $html);
        $this->assertMatchesRegularExpression('/<option value="0"\s+disabled/', $html);

        // Batch 1 terbuka -> menjadi default.
        $this->assertMatchesRegularExpression('/<option value="1"\s+selected/', $html);
    }

    public function test_program_page_preselects_index_zero_when_it_is_still_open(): void
    {
        // Semua batch hasil seedCatalog masih terbuka.
        $html = $this->actingAs(\App\Models\User::factory()->create())
            ->get('/katalog/bi-analyst')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="0"\s+selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="0"[^>]*\bdisabled\b/', $html);
    }

    public function test_program_page_disables_every_finished_batch(): void
    {
        $this->closeBatch('bi-analyst', 0);
        $this->closeBatch('bi-analyst', 1);

        $html = $this->actingAs(\App\Models\User::factory()->create())
            ->get('/katalog/bi-analyst')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="0"[^>]*\bdisabled\b/', $html);
        $this->assertMatchesRegularExpression('/<option value="1"[^>]*\bdisabled\b/', $html);

        // Tidak ada jadwal terbuka -> beri tahu pengunjung dan tahan kirim.
        $this->assertStringContainsString('Semua jadwal pada program ini sudah selesai', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*type="submit"[^>]*\bdisabled\b/', $html);
    }

    public function test_catalog_payload_exposes_closed_flag(): void
    {
        $this->closeBatch('bi-analyst', 0);

        $html = $this->get('/katalog')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/"closed":\s*true/', $html, 'Payload katalog harus menandai batch tertutup.');
        $this->assertMatchesRegularExpression('/"closed":\s*false/', $html, 'Payload katalog harus menandai batch terbuka.');
    }

    public function test_registration_to_closed_default_is_rejected_by_server(): void
    {
        // Mengunci kontrak: server memang menolak, jadi default UI wajib menghindarinya.
        $this->closeBatch('bi-analyst', 0);

        $this->actingAs(\App\Models\User::factory()->create(['email' => 'tertutup@example.com']))->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Uji',
            'email' => 'tertutup@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertSessionHasErrors('batchIndex');

        $this->actingAs(\App\Models\User::factory()->create(['email' => 'terbuka@example.com']))->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 1,
            'name' => 'Peserta Uji',
            'email' => 'terbuka@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertSessionHasNoErrors();
    }
}
