<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Halaman panel admin yang memuat formulir setel-sandi sementara harus tetap
 * merender (rute + nama route + markup), karena ini satu-satunya jalur
 * pemulihan akun selama reset lewat email belum bisa dipakai.
 */
class AdminRecoveryRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_inquiries_page_renders_the_password_recovery_form(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get('/admin/pesan')
            ->assertOk()
            ->assertSee('Setel Kata Sandi Sementara')
            ->assertSee(route('admin.admins.password'), false);
    }

    public function test_lupa_password_page_renders_without_promising_email_when_unavailable(): void
    {
        config(['mail.delivery_configured' => false]);

        $html = $this->get('/lupa-password')->assertOk()->getContent();

        $this->assertStringNotContainsString('Tautan reset berlaku 60 menit', $html);
        $this->assertStringContainsString('Hubungi admin admisi', $html);
        // Formulir yang tidak bisa mengirim apa pun tidak boleh dirender.
        $this->assertStringNotContainsString('Kirim Tautan Reset', $html);
    }

    public function test_lupa_password_page_renders_the_form_when_available(): void
    {
        config([
            'mail.delivery_configured' => true,
            'auth.resets.url' => 'https://dharmasagi.example.com/reset-password',
        ]);

        $this->get('/lupa-password')
            ->assertOk()
            ->assertSee('Tautan reset berlaku 60 menit')
            ->assertSee('Kirim Tautan Reset');
    }

    public function test_login_page_hides_the_forgot_link_when_unavailable(): void
    {
        config(['mail.delivery_configured' => false]);

        $html = $this->get('/masuk')->assertOk()->getContent();

        $this->assertStringNotContainsString(route('password.request'), $html);
        $this->assertStringContainsString('Hubungi admin admisi', $html);
    }
}
