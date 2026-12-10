<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TODO100 #16 (OPFOR101-03 residual, OPFOR121): enrolled() memuat SEMUA
 * sertifikat aktif dari seluruh registry pada setiap load hanya untuk
 * menandai peserta di halaman ini (<=500). Query harus di-scope ke
 * peserta yang benar-benar tampil di halaman ini.
 */
class OrchEnrolledCertScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_enrolled_cert_lookup_scoped_to_page_participants(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Admin::create(['uid' => $admin->uid, 'email' => $admin->email, 'role' => 'admin']);

        Program::create([
            'id' => 'prog-scope', 'reg_code' => 'PS', 'title' => 'Program Scope',
            'scheme' => 'mandiri', 'scheme_label' => 'Pelatihan Mandiri',
            'scheme_code' => 'S', 'cat' => 'data', 'cat_label' => 'Data',
            'price' => 100000, 'fee_uji' => 0, 'fee_latih' => 100000, 'jp' => 8,
            'unit_group' => 'J.620100', 'audience' => 'Umum', 'outcome' => 'Mampu',
            'delivery' => 'Online', 'requirements_json' => [], 'units_json' => [],
            'curriculum_json' => [], 'active' => true,
        ]);

        $now = now()->toDateTimeString();
        DB::table('registrations')->insert([
            [
                'reg_code' => 'REG-SCOPE-A', 'user_uid' => '', 'program_id' => 'prog-scope',
                'program_title' => 'Program Scope', 'scheme' => 'mandiri',
                'batch_label' => 'Batch Scope', 'batch_place' => 'Kampus',
                'batch_start_date' => '2099-01-01', 'batch_end_date' => '2099-01-02',
                'full_name' => 'Peserta Sudah Sertifikat', 'email' => 'a@example.com',
                'phone' => '0812', 'phone_norm' => '0812', 'affiliation' => 'Umum',
                'total_price' => 100000, 'status' => 'paid', 'admin_note' => '',
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'reg_code' => 'REG-SCOPE-B', 'user_uid' => '', 'program_id' => 'prog-scope',
                'program_title' => 'Program Scope', 'scheme' => 'mandiri',
                'batch_label' => 'Batch Scope', 'batch_place' => 'Kampus',
                'batch_start_date' => '2099-01-01', 'batch_end_date' => '2099-01-02',
                'full_name' => 'Peserta Belum Sertifikat', 'email' => 'b@example.com',
                'phone' => '0813', 'phone_norm' => '0813', 'affiliation' => 'Umum',
                'total_price' => 100000, 'status' => 'paid', 'admin_note' => '',
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        // Cert aktif peserta A (via registration_code).
        $certCols = \Illuminate\Support\Facades\Schema::getColumnListing('certificates');
        $cert = [
            'cert_id' => 'DMI-BNSP-2099-ID-900001',
            'holder' => 'Peserta Sudah Sertifikat',
            'scheme' => 'mandiri',
            'status' => Certificate::STATUS_ACTIVE,
            'registration_code' => 'REG-SCOPE-A',
            'unit_group' => 'J.620100',
            'issued' => '2099-01-02',
            'issued_label' => '2 Januari 2099',
            'issued_by_uid' => 'system-test',
            'valid_label' => 'Berlaku 3 tahun',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'REG-UJI',
            'created_at' => $now, 'updated_at' => $now,
        ];
        $cert = array_intersect_key($cert, array_flip($certCols));
        DB::table('certificates')->insert($cert);

        // 200 cert aktif orang lain — tidak boleh ikut termuat.
        $others = [];
        for ($i = 1; $i <= 200; $i++) {
            $row = array_intersect_key([
                'cert_id' => sprintf('DMI-BNSP-2099-ID-%06d', 910000 + $i),
                'holder' => 'Orang Lain '.$i,
                'scheme' => 'mandiri',
                'status' => Certificate::STATUS_ACTIVE,
                'registration_code' => 'REG-LAIN-'.$i,
                'unit_group' => 'J.620100',
                'issued' => '2099-01-02',
                'issued_label' => '2 Januari 2099',
                'issued_by_uid' => 'system-test',
                'valid_label' => 'Berlaku 3 tahun',
                'assessor' => 'Asesor Uji',
                'reg_bnsp' => 'REG-UJI',
                'created_at' => $now, 'updated_at' => $now,
            ], array_flip($certCols));
            $others[] = $row;
        }
        DB::table('certificates')->insert($others);

        DB::enableQueryLog();
        $res = $this->actingAs($admin)->get('/admin/enrolled');
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();
        $res->assertSee('REG-SCOPE-A', false);
        $res->assertSee('REG-SCOPE-B', false);

        // Baris cert yang benar-benar diambil dari DB untuk halaman ini.
        $certRowsLoaded = 0;
        foreach ($log as $entry) {
            if (str_contains($entry['query'], '"certificates"') && str_contains(strtolower($entry['query']), 'select')) {
                $certRowsLoaded += 1; // jumlah statement; baris dibatasi via whereIn di bawah
            }
        }
        $this->assertSame(1, $certRowsLoaded, 'Harus ada tepat satu query cert ter-scope per load enrolled');

        // issuedCertKeys/RegCodes yang diteruskan ke view hanya boleh memuat
        // peserta halaman ini — deteksi A tetap benar, orang lain absen.
        $viewData = $res->viewData('issuedCertRegCodes');
        $this->assertIsArray($viewData);
        $this->assertArrayHasKey('REG-SCOPE-A', $viewData, 'Peserta A harus terdeteksi sudah bersertifikat');
        $this->assertArrayNotHasKey('REG-LAIN-1', $viewData, 'Cert di luar halaman tidak boleh ikut termuat');
        $this->assertLessThanOrEqual(1, count($viewData), 'Query cert harus ter-scope ke peserta halaman ini');

        $keyData = $res->viewData('issuedCertKeys');
        $this->assertIsArray($keyData);
        $this->assertLessThanOrEqual(1, count($keyData), 'issuedCertKeys harus ter-scope ke peserta halaman ini');
    }
}
