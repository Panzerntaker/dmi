<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\ProgramBatch;
use App\Models\Registration;
use Database\Seeders\CertificatesSeeder;
use Database\Seeders\ProgramsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H2: seeder produksi tidak boleh menimpa data operasional.
 *
 * DEPLOY.md memerintahkan `migrate --force --seed` sementara dokumentasi yang
 * sama menyatakan seed aman dijalankan ulang. Kenyataannya:
 *   - CertificatesSeeder menulis `status`, sehingga sertifikat yang DICABUT
 *     kembali `active` dan tampil valid di halaman verifikasi publik;
 *   - ProgramsSeeder menghapus batch lalu insert ulang: id berubah sehingga
 *     `certificates.batch_id` menjadi NULL, dan `seats` diisi angka seed
 *     sehingga kuota membengkak di atas jumlah pendaftar nyata.
 */
class SeederIdempotenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProgramsSeeder::class);
    }

    public function test_reseeding_does_not_reactivate_a_revoked_certificate(): void
    {
        $this->seed(CertificatesSeeder::class);

        $cert = Certificate::query()->orderBy('cert_id')->firstOrFail();
        $cert->forceFill(['status' => Certificate::STATUS_REVOKED])->save();
        $revokedAt = $cert->fresh()->created_at;

        $this->seed(CertificatesSeeder::class);

        $this->assertSame(
            Certificate::STATUS_REVOKED,
            $cert->fresh()->status,
            'Sertifikat yang dicabut hidup lagi setelah seed ulang.'
        );
        $this->assertSame(
            (string) $revokedAt,
            (string) $cert->fresh()->created_at,
            'created_at sertifikat tertimpa seed.'
        );
    }

    public function test_reseeding_keeps_batch_ids_so_certificates_keep_their_link(): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->firstOrFail();

        $certificate = Certificate::create([
            'cert_id' => 'DMI-BNSP-2026-BI-5555-SEEDCHK',
            'holder' => 'Pemegang Uji',
            'scheme' => 'Business Intelligence Analyst',
            'unit_group' => 'J.620100',
            'issued' => '2026-11-01',
            'issued_label' => '1 November 2026',
            'valid_label' => '1 November 2029',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'MET.000.004921 2022',
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => 'seed-test',
            'batch_id' => $batch->id,
            'batch_label' => $batch->label,
        ]);

        $this->seed(ProgramsSeeder::class);

        $this->assertSame($batch->id, $certificate->fresh()->batch_id, 'Seed ulang memutus batch_id sertifikat.');
    }

    public function test_reseeding_does_not_reset_seats_of_a_batch_with_registrations(): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->firstOrFail();
        $batch->forceFill(['seats' => 1, 'capacity' => 11])->save();

        Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-SEEDKEEP',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Seed',
            'email' => 'seed.keep@example.com',
            'phone' => '081200000020',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_CONFIRMED,
        ]);

        $this->seed(ProgramsSeeder::class);

        $fresh = ProgramBatch::query()->where('program_id', 'bi-analyst')->where('label', $batch->label)->firstOrFail();
        $this->assertSame(1, $fresh->seats, 'Seed menimpa sisa kursi batch yang punya pendaftar.');
        $this->assertSame(11, $fresh->capacity, 'Seed menimpa capacity batch yang punya pendaftar.');
    }

    public function test_reseeding_twice_is_stable(): void
    {
        $countAfterFirst = ProgramBatch::query()->count();
        $idsAfterFirst = ProgramBatch::query()->orderBy('id')->pluck('id')->all();

        $this->seed(ProgramsSeeder::class);

        $this->assertSame($countAfterFirst, ProgramBatch::query()->count());
        $this->assertSame($idsAfterFirst, ProgramBatch::query()->orderBy('id')->pluck('id')->all());
    }
}
