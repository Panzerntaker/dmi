<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use App\Services\PartnerLogoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Regresi TODO100 sesi ini: CSS-escape SVG (104-01), gerbang dimensi
 * raster (104-07), katalog array params (73-07), programs cache header,
 * web cancel paid (D-14/#78).
 */
class OrchTodo100RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['dmi.forgot_response_floor_ms' => 1]);
    }

    public function test_css_escaped_import_is_rejected(): void
    {
        $slug = 'uji-escape';
        $storage = app(PartnerLogoStorageService::class);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><style>@\69mport "https://evil.example/x.css";</style></svg>';
        $file = UploadedFile::fake()->createWithContent('logo.svg', $svg, 'image/svg+xml');
        try {
            $storage->resolveLogoUrl($file, []);
            $this->fail('SVG CSS-escape @import harus ditolak.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_oversized_png_dimensions_are_rejected(): void
    {
        // PNG 5000x10: signature + IHDR (width 5000, height 10) — getimagesizefromstring membaca IHDR.
        $binary = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 5000, 10) . "\x08\x02\x00\x00\x00" . pack('N', 0) . 'IEND' . pack('N', 0);

        $file = UploadedFile::fake()->createWithContent('big.png', $binary, 'image/png');
        try {
            app(PartnerLogoStorageService::class)->resolveLogoUrl($file, []);
            $this->fail('PNG 5000px harus ditolak gerbang dimensi.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_katalog_array_params_do_not_500(): void
    {
        $this->get('/katalog?q[]=x&cat[]=y')->assertOk();
    }

    public function test_programs_index_sends_cache_header(): void
    {
        $response = $this->getJson('/api/programs');
        $response->assertOk();
        $cc = (string) $response->headers->get('Cache-Control', '');
        $this->assertStringContainsString('max-age=', $cc, 'GET /api/programs harus membawa Cache-Control.');
    }

    // wave-13 POLICY CHANGE: paid tidak bisa cancel mandiri (web+API).
    // Test lama mengharapkan cancelled+seat kembali — dibalik disengaja
    // per instruksi manager Lane5 Bug4 (flash lama berbohong untuk paid).
    public function test_web_cancel_of_paid_registration_releases_seat(): void
    {
        $user = User::factory()->create(['email' => 'batal.paid@gmail.com']);
        $program = Program::create([
            'id' => 'PRG-UJI-BATAL', 'reg_code' => 'PRG-UJI-BATAL', 'title' => 'Program Uji Batal',
            'scheme' => 'mandiri', 'scheme_label' => 'Mandiri', 'scheme_code' => 'MD',
            'cat' => 'data', 'cat_label' => 'Data & BI', 'price' => 100000, 'fee_uji' => 0,
            'fee_latih' => 100000, 'jp' => 8, 'unit_group' => '', 'audience' => 'Umum',
            'outcome' => 'Mampu', 'delivery' => 'Online', 'requirements_json' => [],
            'units_json' => [], 'curriculum_json' => [], 'active' => true,
        ]);
        $program->batches()->create([
            'label' => 'Batch Uji Batal',
            'place' => 'Jakarta',
            'mode' => 'offline',
            'seats' => 4,
            'capacity' => 5,
            'sort_order' => 0,
        ]);
        $reg = Registration::create([
            'reg_code' => 'REG-UJI-BATAL1',
            'user_uid' => $user->uid,
            'program_id' => $program->id,
            'batch_label' => 'Batch Uji Batal',
            'program_title' => 'Program Uji Batal',
            'scheme' => 'mandiri',
            'status' => Registration::STATUS_PAID,
            'batch_place' => 'Kampus Uji',
            'batch_start_date' => '2099-12-14',
            'batch_end_date' => '2099-12-15',
            'full_name' => 'Peserta Uji',
            'email' => 'batal.paid@gmail.com',
            'phone' => '081200000001',
            'phone_norm' => '081200000001',
            'affiliation' => 'Umum',
            'total_price' => 100000,
            'admin_note' => '',
        ]);

        $this->actingAs($user)
            ->from('/akun')
            ->patch('/akun/pendaftaran/'.$reg->reg_code.'/batal')
            ->assertSessionHasErrors('registration');

        // wave-13: status tetap paid, kursi tidak kembali (seats tetap 4).
        $this->assertSame(Registration::STATUS_PAID, $reg->fresh()->status);
        $this->assertSame(4, (int) $program->batches()->first()->seats);
    }
}
