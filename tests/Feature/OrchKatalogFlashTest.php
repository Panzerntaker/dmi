<?php

namespace Tests\Feature;

use App\Models\Registration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ORCH-0652 / batch C — WEB-DAFTAR-SILENT-ERROR.
 *
 * POST /daftar yang gagal validasi dari modal /katalog mendarat kembali di
 * /katalog, tetapi halaman itu tidak pernah mencetak `$errors`: satu-satunya
 * `@include('partials.flash')` ada di site/program.blade.php:120. Pengguna
 * hanya melihat modal yang tertutup tanpa alasan.
 *
 * Ekspektasi: FAIL di 75d7ec7, PASS setelah fix 7269 (flash di layout publik,
 * tanpa include ganda di halaman program).
 */
class OrchKatalogFlashTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function invalidPayload(): array
    {
        return [
            'programId' => 'bi-analyst',
            // Lolos aturan global `max:50`, tetapi tidak ada batch ke-51.
            'batchIndex' => 50,
            'name' => 'Calon Peserta',
            'email' => 'calon.katalog@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ];
    }

    public function test_validation_error_is_visible_on_katalog_after_failed_post(): void
    {
        $response = $this->actingAs(\App\Models\User::factory()->create(['email' => $this->invalidPayload()['email']]))
            ->followingRedirects()
            ->from('/katalog')
            ->post('/daftar', $this->invalidPayload());

        $response->assertOk();
        $response->assertSee('Jadwal yang dipilih tidak tersedia');
        $this->assertSame(0, Registration::query()->count());
    }

    /**
     * Guard: setelah flash dipindah ke layout, halaman program yang sudah punya
     * include sendiri tidak boleh mencetak blok galat dua kali.
     *
     * Test ini LULUS di 75d7ec7 (halaman program memang sudah mencetak satu
     * kali); gunanya menahan regresi include ganda setelah fix.
     */
    public function test_program_page_renders_the_error_block_exactly_once(): void
    {
        $html = $this->actingAs(\App\Models\User::factory()->create(['email' => $this->invalidPayload()['email']]))
            ->followingRedirects()
            ->from('/katalog/bi-analyst')
            ->post('/daftar', $this->invalidPayload())
            ->assertOk()
            ->getContent();

        $this->assertSame(
            1,
            substr_count($html, 'Periksa kembali isian berikut'),
            'Blok galat tidak boleh dirender dua kali (layout + halaman).'
        );
    }

    /**
     * Guard XSS: isi flash berasal dari session dan harus tetap di-escape.
     */
    public function test_flash_status_is_escaped(): void
    {
        $response = $this->withSession(['status' => '<script>alert(1)</script>'])
            ->get('/masuk');

        $response->assertOk();
        $response->assertDontSee('<script>alert(1)</script>', false);
        $response->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }
}
