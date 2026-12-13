<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Inquiry;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave28ListPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email' => 'admin.page28@example.com']);
    }

    public function test_registration_list_paginates_default_and_caps_per_page(): void
    {
        $admin = $this->admin();
        for ($i = 0; $i < 105; $i++) {
            $row = Registration::query()->create([
                'reg_code' => 'DMI-REG-202612-BI-PAGE'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'program_id' => 'bi-analyst',
                'program_title' => 'Business Intelligence Analyst',
                'scheme' => 'reguler',
                'batch_label' => 'Jadwal Menyusul',
                'full_name' => 'Peserta Page'.$i,
                'batch_place' => 'Lab Uji',
                'total_price' => 0,
                'email' => 'page-reg-'.$i.'@example.com',
                'phone' => '081234567890',
                'phone_norm' => '08123456789'.$i,
                'affiliation' => 'Umum',
                'status' => Registration::STATUS_EXPIRED,
                'created_at' => now()->addSeconds($i),
                'updated_at' => now(),
            ]);
            $row->forceFill(['created_at' => now()->addSeconds($i)])->saveQuietly();
        }

        $this->actingAs($admin, 'sanctum')->getJson('/api/registrations')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonPath('meta.total', 105)
            ->assertJsonCount(100, 'data');

        $this->actingAs($admin, 'sanctum')->getJson('/api/registrations?per_page=100000')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 500)
            ->assertJsonCount(105, 'data');

        $desc = $this->actingAs($admin, 'sanctum')->getJson('/api/registrations?per_page=3&page=1')
            ->assertOk()
            ->json('data');
        $this->assertSame('DMI-REG-202612-BI-PAGE104', $desc[0]['regCode']);
        $this->assertSame('DMI-REG-202612-BI-PAGE103', $desc[1]['regCode']);
    }

    public function test_certificate_list_paginates_default_and_caps_per_page(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->getJson('/api/certificates')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonCount(2, 'data');

        $this->actingAs($admin, 'sanctum')->getJson('/api/certificates?per_page=100000')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 500)
            ->assertJsonCount(2, 'data');

        $certs = $this->actingAs($admin, 'sanctum')->getJson('/api/certificates?per_page=1&page=1')
            ->assertOk()
            ->json('data');
        $this->assertSame(Certificate::query()->orderByDesc('issued')->orderByDesc('created_at')->firstOrFail()->cert_id, $certs[0]['certId']);
    }

    public function test_inquiry_list_paginates_default_and_caps_per_page(): void
    {
        $admin = $this->admin();
        for ($i = 0; $i < 105; $i++) {
            $row = Inquiry::query()->create([
                'id' => 'inq_page28_'.$i,
                'full_name' => 'Pemesan '.$i,
                'email' => 'page-inq-'.$i.'@example.com',
                'topic' => 'Sertifikasi Kompetensi BNSP',
                'message' => 'Pesan pagination wave28 nomor '.$i.'.',
                'status' => Inquiry::STATUS_NEW,
                'created_at' => now()->addSeconds($i),
                'updated_at' => now(),
            ]);
            $row->forceFill(['created_at' => now()->addSeconds($i)])->saveQuietly();
        }

        $this->actingAs($admin, 'sanctum')->getJson('/api/inquiries')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonPath('meta.total', 105)
            ->assertJsonCount(100, 'data');

        $this->actingAs($admin, 'sanctum')->getJson('/api/inquiries?per_page=100000')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 500)
            ->assertJsonCount(105, 'data');

        $desc = $this->actingAs($admin, 'sanctum')->getJson('/api/inquiries?per_page=3&page=1')
            ->assertOk()
            ->json('data');
        $this->assertSame('inq_page28_104', $desc[0]['id']);
    }
}
