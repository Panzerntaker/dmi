<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Certificate;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrchWave25SiblingTest extends TestCase
{
    use RefreshDatabase;

    private function adminActor(): User
    {
        return User::factory()->admin()->create();
    }

    private function certRow(string $certId, string $issued): Certificate
    {
        $cols = array_flip(Schema::getColumnListing('certificates'));
        $row = [
            'cert_id' => $certId,
            'holder' => 'Peserta W25',
            'scheme' => 'mandiri',
            'status' => Certificate::STATUS_ACTIVE,
            'registration_code' => 'REG-W25',
            'unit_group' => 'J.620100',
            'issued' => $issued,
            'issued_label' => '1 Januari 2026',
            'issued_by_uid' => 'system-test',
            'valid_label' => 'Berlaku 3 tahun',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'REG-UJI',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return Certificate::create(array_intersect_key($row, $cols));
    }

    public function test_web_store_admin_duplicate_uid_is_validation_not_500(): void
    {
        $actor = $this->adminActor();
        $target = User::factory()->admin()->create(['email' => 'target.w25@example.com']);

        $this->actingAs($actor)
            ->post('/admin/akses', ['email' => $target->email, 'label' => 'Duplikat W25', 'current_password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertSame(1, Admin::query()->where('uid', $target->uid)->count());
    }

    public function test_web_store_admin_unique_race_is_caught_as_validation(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Web/AdminAccessController.php'));
        $storePos = strpos($src, 'function storeAdmin');
        $this->assertNotFalse($storePos);
        $method = substr($src, $storePos);
        $this->assertStringContainsString('QueryException', $method, 'storeAdmin web harus menangkap race unique seperti API');
        $this->assertStringContainsString('Duplicate entry', $method);
    }

    public function test_certificate_is_expired_uses_wib_end_of_day(): void
    {
        $cert = $this->certRow('DMI-BNSP-2026-TU-0002-W25BBBB2', '2026-01-01');

        $until = $cert->validUntilDate();
        $this->assertNotNull($until);
        $this->assertSame('2029-01-01', $until->format('Y-m-d'));

        Carbon::setTestNow(Carbon::parse('2029-01-01 17:30:00', 'UTC'));
        try {
            $this->assertTrue($cert->isExpired(), '00:30 WIB tanggal berikutnya: sertifikat seharusnya sudah kedaluwarsa (WIB endOfDay)');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_certificate_not_expired_before_wib_end_of_day(): void
    {
        $cert = $this->certRow('DMI-BNSP-2026-TU-0003-W25CCCC3', '2026-01-01');

        Carbon::setTestNow(Carbon::parse('2029-01-01 16:30:00', 'UTC'));
        try {
            $this->assertFalse($cert->isExpired(), '23:30 WIB di hari yang sama: belum kedaluwarsa');
        } finally {
            Carbon::setTestNow();
        }
    }
}
