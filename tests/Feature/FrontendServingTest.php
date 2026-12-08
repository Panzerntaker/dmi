<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Integrasi web (Blade) + API pada satu origin Laravel.
 *
 * Seluruh halaman dirender Blade dan memakai aset publik (public/css/dmi.css,
 * public/images). SPA React sudah dihapus; tidak ada catch-all yang menelan
 * path aset maupun rute API.
 */
class FrontendServingTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_renders_blade_home_with_stylesheet(): void
    {
        $this->seedCatalog();

        $response = $this->get('/')->assertOk();

        // CSS halaman Blade adalah aset publik, bukan /assets/*.css dari dist.
        $response->assertSee('/css/dmi.css', false);
        $response->assertSee('id="konten"', false);
    }

    public function test_public_css_and_images_are_served_from_public_dir(): void
    {
        $this->assertFileExists(public_path('css/dmi.css'), 'Aset CSS Blade hilang dari public/css.');
        $this->assertFileExists(public_path('images/dmi-brand-mark.png'));

        // Router Laravel tidak boleh menelan path aset (tidak ada catch-all SPA).
        $this->get('/css/dmi.css')->assertNotFound();
        $this->get('/images/dmi-brand-mark.png')->assertNotFound();
    }

    public function test_spa_build_artifacts_stay_removed(): void
    {
        // SPA React sudah dihapus; kalau build-nya muncul lagi, berarti alur
        // deploy atau seseorang menghidupkannya kembali tanpa disengaja.
        $this->assertDirectoryDoesNotExist(public_path('dist'), 'public/dist kembali muncul.');
        $this->assertFileDoesNotExist(base_path('vite.config.ts'), 'vite.config.ts kembali muncul.');
        $this->assertFileDoesNotExist(base_path('package.json'), 'package.json kembali muncul.');
    }

    public function test_api_route_is_not_swallowed_by_web_routes(): void
    {
        $this->getJson('/api/tidak-ada')
            ->assertStatus(404)
            ->assertJsonStructure(['message']);
    }

    public function test_security_headers_present_on_api_responses(): void
    {
        $this->getJson('/api/programs')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_csp_allows_google_fonts(): void
    {
        $this->seedCatalog();

        $csp = (string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('fonts.googleapis.com', $csp);
        $this->assertStringContainsString('fonts.gstatic.com', $csp);
    }

    public function test_seeder_populates_catalog_and_certificates(): void
    {
        $this->seedCatalog();

        $this->assertSame(6, Program::query()->count());
        $this->assertSame(12, ProgramBatch::query()->count());
        $this->assertSame(2, Certificate::query()->count());

        $this->assertSame(
            'Business Intelligence Analyst',
            Program::query()->whereKey('bi-analyst')->first()?->title
        );
    }

    public function test_admin_seeder_is_idempotent_and_requires_password(): void
    {
        $_ENV['ADMIN_EMAIL'] = 'seeder@example.com';
        $_ENV['ADMIN_PASSWORD'] = 'SeederRahasia123';
        $_ENV['ADMIN_NAME'] = 'Seeder Admin';

        try {
            $this->seed(\Database\Seeders\AdminSeeder::class);
            $this->seed(\Database\Seeders\AdminSeeder::class);
        } finally {
            unset($_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD'], $_ENV['ADMIN_NAME']);
        }

        $this->assertSame(1, User::query()->where('email', 'seeder@example.com')->count());
        $this->assertSame(User::ROLE_ADMIN, User::query()->where('email', 'seeder@example.com')->first()?->role);

        $admin = Admin::query()->where('email', 'seeder@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertSame(
            User::query()->where('email', 'seeder@example.com')->first()?->uid,
            $admin->uid
        );
    }

    public function test_admin_seeder_skips_when_email_missing(): void
    {
        unset($_ENV['ADMIN_EMAIL']);

        $this->seed(\Database\Seeders\AdminSeeder::class);

        $this->assertSame(0, Admin::query()->count());
    }
}
