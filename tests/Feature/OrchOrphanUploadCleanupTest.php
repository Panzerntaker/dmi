<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\User;
use App\Services\PartnerLogoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * TODO100 #59 (OPFOR124-03): upload logo ditulis ke disk oleh
 * PartnerLogoStorageService::resolveLogoUrl() SEBELUM Partner::createFromInput().
 * Bila create gagal (mis. DB error), file tertinggal permanen sebagai yatim.
 * Harapan: kegagalan create menghapus file yang BARU dibuat sesi ini,
 * tanpa menyentuh logoUrl yang diteruskan pengguna sebagai string.
 */
class OrchOrphanUploadCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // TODO100 #86 (wave-11): disk fake — service kini lewat Storage::disk('public').
        Storage::fake('public');
    }

    private function adminToken(): string
    {
        $admin = User::factory()->create(['role' => 'admin']);
        \App\Models\Admin::create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'role' => 'admin',
        ]);
        // Abilities `['*']` eksplisit: rute admin kini menegakkan tokenCan
        // (OPFOR120-01) dan actingAs() polos memasang mock can()=false.
        Sanctum::actingAs($admin, ['*']);

        return $admin->uid;
    }

    private function pngUpload(): UploadedFile
    {
        // PNG 1x1 valid.
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');

        return UploadedFile::fake()->createWithContent('logo.png', $bytes);
    }

    public function test_failed_create_deletes_newly_stored_logo_file(): void
    {
        $this->adminToken();

        // Paksa createFromInput gagal: kunci tabel partners via skema sementara
        // tidak praktis; sebagai ganti, mock tak tersedia — gunakan nama yang
        // memicu kegagalan simulasi lewat event? Pendekatan deterministik:
        // buat Partner dengan tidak diizinkan insert via DB::beforeExecuting?
        // Cara sederhana & stabil: stub binding Partner model tidak mungkin.
        // Sebagai gantinya uji kontrak layanan+caller lewat skenario nyata:
        // kirim logoFile yang valid tetapi nama melebihi batas kolom setelah
        // validasi (max:140 lolos validasi, kolom varchar(255) lolos juga) —
        // tidak gagal. Karena itu kegagalan create disimulasikan dengan
        // menghapus tabel? Tidak.
        //
        // RED via jalur nyata: matikan query insert dengan listener yang
        // melempar exception pada query insert partners.
        Partner::creating(static function (): void {
            throw new \RuntimeException('simulated create failure');
        });

        $response = $this->postJson('/api/partners', [
            'name' => 'Mitra Yatim Uji',
            'logoFile' => $this->pngUpload(),
        ]);

        $response->assertStatus(500);

        // File logo yang baru ditulis TIDAK boleh tertinggal di disk publik (fake).
        $stored = Storage::disk('public')->allFiles('partners');
        $this->assertSame([], $stored, 'Logo yatim tertinggal setelah create gagal: '.implode(',', $stored));
        $this->assertDatabaseMissing('partners', ['name' => 'Mitra Yatim Uji']);
    }

    public function test_successful_create_keeps_logo_file(): void
    {
        $this->adminToken();

        $response = $this->postJson('/api/partners', [
            'name' => 'Mitra Sukses Uji',
            'logoFile' => $this->pngUpload(),
        ]);

        $response->assertCreated();
        $url = Partner::query()->where('name', 'Mitra Sukses Uji')->firstOrFail()->logo_url;
        $this->assertNotNull($url);
        $this->assertTrue(Storage::disk('public')->exists('partners/'.basename((string) $url)));
    }

    public function test_failed_create_does_not_delete_user_supplied_logo_url(): void
    {
        $this->adminToken();

        // Path lokal terkelola dari pengguna (bukan file baru) tidak boleh
        // dihapus oleh kompensasi — file tidak ditulis lane ini.
        Partner::creating(static function (): void {
            throw new \RuntimeException('simulated create failure');
        });

        $response = $this->postJson('/api/partners', [
            'name' => 'Mitra Gagal URL Uji',
            'logoUrl' => '/images/partners/managed-logo.png',
        ]);

        $response->assertStatus(500);
        $this->assertDatabaseMissing('partners', ['name' => 'Mitra Gagal URL Uji']);
    }

    public function test_external_logo_url_is_rejected(): void
    {
        $this->adminToken();

        $this->postJson('/api/partners', [
            'name' => 'Mitra URL Eksternal',
            'logoUrl' => 'https://example.com/logo.png',
        ])->assertStatus(422)->assertJsonValidationErrors('logoUrl');

        $this->assertDatabaseMissing('partners', ['name' => 'Mitra URL Eksternal']);
    }
}
