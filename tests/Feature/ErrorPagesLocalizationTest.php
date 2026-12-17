<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * U-01: halaman galat lokal berbahasa Indonesia dan tidak bergantung pada
 * database/auth. View galat tidak boleh jatuh ke halaman bawaan Laravel
 * berbahasa Inggris ("Not Found", "Page Expired", "Server Error"), dan harus
 * tetap bisa dirender saat database tidak tersedia (tes ini sengaja tidak
 * memakai RefreshDatabase).
 */
class ErrorPagesLocalizationTest extends TestCase
{
    public function test_unknown_web_route_renders_the_indonesian_404_page(): void
    {
        $response = $this->get('/rute-yang-tidak-ada-'.bin2hex(random_bytes(6)));

        $response->assertNotFound();
        $response->assertSee('lang="id"', false);
        $response->assertSee('Halaman Tidak Ditemukan');
        $response->assertSee('Kembali ke Beranda');
        $response->assertSee('name="robots" content="noindex, nofollow"', false);
        $response->assertSee('name="viewport"', false);

        // Bukan halaman bawaan Laravel berbahasa Inggris.
        $response->assertDontSee('Not Found');
        $response->assertDontSee('Page Expired');
        $response->assertDontSee('Sorry, the page you are looking for could not be found.');
        $response->assertDontSee('Laravel');
    }

    public function test_all_local_error_views_exist(): void
    {
        $this->assertTrue(view()->exists('errors.layout'), 'errors.layout tidak ditemukan.');

        foreach (['403', '404', '419', '500'] as $status) {
            $this->assertTrue(view()->exists('errors.'.$status), 'errors.'.$status.' tidak ditemukan.');
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function errorViewProvider(): array
    {
        return [
            '403' => ['errors.403', 'Akses Ditolak', 'tidak memiliki izin', 'Forbidden'],
            '404' => ['errors.404', 'Halaman Tidak Ditemukan', 'tidak tersedia', 'Not Found'],
            '419' => ['errors.419', 'Sesi Formulir Kedaluwarsa', 'kedaluwarsa', 'Page Expired'],
            '500' => ['errors.500', 'Terjadi Gangguan', 'gangguan sementara', 'Server Error'],
        ];
    }

    #[DataProvider('errorViewProvider')]
    public function test_error_view_renders_indonesian_content_without_database(string $view, string $heading, string $messageFragment, string $englishDefault): void
    {
        $html = view($view)->render();

        $this->assertStringContainsString('lang="id"', $html);
        $this->assertStringContainsString('name="robots" content="noindex, nofollow"', $html);
        $this->assertStringContainsString('name="viewport"', $html);
        $this->assertStringContainsString($heading, $html);
        $this->assertStringContainsString($messageFragment, $html);
        $this->assertStringContainsString('Kembali ke Beranda', $html);
        $this->assertStringContainsString('/css/dmi.css', $html);

        // Tidak boleh ada judul/pesan bawaan Laravel berbahasa Inggris.
        $this->assertStringNotContainsString($englishDefault, $html);
        $this->assertStringNotContainsString('Sorry, the page you are looking for could not be found.', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }
}
