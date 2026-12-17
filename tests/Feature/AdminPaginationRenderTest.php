<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Panel admin memakai CSS DMI tanpa Tailwind. View pagination default
 * Laravel membawa kelas w-5/h-5 sehingga SVG panah membesar memenuhi layar;
 * halaman admin wajib memakai pagination DMI.
 */
class AdminPaginationRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_inquiries_pagination_uses_dmi_markup_not_tailwind(): void
    {
        $admin = User::factory()->admin()->create();

        for ($i = 1; $i <= 29; $i++) {
            Inquiry::query()->create([
                'id' => 'inq_page_render_'.$i,
                'full_name' => 'Pemesan '.$i,
                'email' => 'page-render-'.$i.'@example.com',
                'topic' => 'Sertifikasi Kompetensi BNSP',
                'message' => 'Pesan pagination nomor '.$i.'.',
                'status' => Inquiry::STATUS_NEW,
            ]);
        }

        $response = $this->actingAs($admin)
            ->get('/admin/pesan?page=2')
            ->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('class="dmi-pagination"', $html);
        $this->assertStringContainsString('Menampilkan 21–29 dari 29 hasil', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
        $this->assertStringContainsString('page=1', $html);
        $this->assertStringNotContainsString('w-5 h-5', $html);
        $this->assertStringNotContainsString('Showing 21 to 29', $html);
    }

    public function test_dmi_stylesheet_has_bounded_pagination_controls(): void
    {
        $css = (string) file_get_contents(public_path('css/dmi.css'));

        $this->assertStringContainsString('.dmi-pagination__item', $css);
        $this->assertStringContainsString('height: 32px', $css);
        $this->assertStringContainsString('.dmi-pagination__item--active', $css);
    }
}
