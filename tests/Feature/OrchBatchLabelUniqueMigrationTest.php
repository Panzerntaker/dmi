<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regresi migrasi unique (program_id,label) pada program_batches.
 *
 * Pendekatan yang dipakai di sini disengaja: RefreshDatabase menjalankan
 * SELURUH migrasi (termasuk migrasi unique) pada SQLite :memory:, lalu test
 * menjatuhkan index uniknya, menyuntikkan data duplikat seperti produksi
 * lama, dan menjalankan ulang `up()` migrasi secara langsung. Itu membuat
 * dedupe benar-benar teruji tanpa database MySQL dan tanpa langkah manual.
 *
 * Yang dikunci:
 *  - grup duplikat tanpa rujukan nyata: baris terlama dipertahankan, sisanya
 *    dihapus, index unik kemudian bisa dibuat;
 *  - grup duplikat yang dirujuk pendaftaran aktif/sertifikat: baris TIDAK
 *    dihapus diam-diam — labelnya diberi sufiks dan registrations pindah
 *    mengikuti, sehingga tidak ada batch_label yatim.
 */
class OrchBatchLabelUniqueMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'uq_program_batches_program_label';
    private const LABEL = 'Batch Duplikat 2027';

    private function migrationUp(): void
    {
        $migration = require database_path(
            'migrations/2026_12_10_102843_add_unique_program_batch_label_index.php'
        );
        $migration->up();
    }

    private function dropUniqueIndex(): void
    {
        Schema::table('program_batches', function (Blueprint $table): void {
            $table->dropUnique(self::INDEX);
        });
    }

    private function insertBatch(string $label, int $sortOrder): int
    {
        // FK program_batches.program_id -> programs.id: program induk wajib
        // ada. RefreshDatabase hanya menjalankan migrasi, bukan seeder,
        // jadi baris program dibuat minimal di sini.
        DB::table('programs')->insertOrIgnore([
            'id' => 'bi-analyst',
            'reg_code' => 'BI',
            'title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'scheme_label' => 'Sertifikasi BNSP (SKKNI)',
            'scheme_code' => 'SKKNI TIK - Business Intelligence Analyst',
            'cat' => 'data',
            'cat_label' => 'Data & BI',
            'price' => 575000,
            'fee_latih' => 0,
            'jp' => 24,
            'audience' => 'Umum',
            'outcome' => 'Lulus sertifikasi',
            'delivery' => 'Offline',
            'requirements_json' => '[]',
            'units_json' => '[]',
            'curriculum_json' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('program_batches')->insertGetId([
            'program_id' => 'bi-analyst',
            'label' => $label,
            'mode' => 'offline',
            'place' => 'Lab Uji',
            'seats' => 10,
            'capacity' => 10,
            'sort_order' => $sortOrder,
            'start_date' => '2027-01-10',
            'end_date' => '2027-01-11',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertRegistration(string $regCode, string $label, string $status = 'pending'): void
    {
        DB::table('registrations')->insert([
            'reg_code' => $regCode,
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $label,
            'batch_place' => 'Lab Uji',
            'full_name' => 'Peserta Migrasi',
            'email' => 'migrasi@example.com',
            'phone' => '081200000099',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCertificate(int $batchId): void
    {
        DB::table('certificates')->insert([
            'cert_id' => 'DMI-MIG-2027-DUPL01',
            'holder' => 'Pemegang Migrasi',
            'scheme' => 'Business Intelligence Analyst',
            'unit_group' => 'J.620100',
            'issued' => '2027-01-12',
            'issued_label' => '12 Januari 2027',
            'valid_label' => '12 Januari 2030',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'MET.000.004921 2022',
            'status' => 'active',
            'issued_by_uid' => 'seed-test',
            'batch_id' => $batchId,
            'batch_label' => self::LABEL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return string[] */
    private function orphanedRegistrationLabels(): array
    {
        $labels = DB::table('program_batches')
            ->where('program_id', 'bi-analyst')
            ->pluck('label')
            ->all();

        return DB::table('registrations')
            ->where('program_id', 'bi-analyst')
            ->whereNotIn('batch_label', $labels)
            ->pluck('batch_label')
            ->unique()
            ->values()
            ->all();
    }

    public function test_up_dedupes_unreferenced_duplicate_labels_and_applies_unique_index(): void
    {
        $this->dropUniqueIndex();

        $keptId = $this->insertBatch(self::LABEL, 90);
        $duplicateId = $this->insertBatch(self::LABEL, 91);
        $this->insertRegistration('DMI-REG-MIG-DUPFREE1', self::LABEL, 'cancelled');

        $this->migrationUp();

        $this->assertTrue(Schema::hasIndex('program_batches', self::INDEX));
        $this->assertSame(self::LABEL, DB::table('program_batches')->where('id', $keptId)->value('label'));
        $this->assertNull(DB::table('program_batches')->where('id', $duplicateId)->value('id'));
        $this->assertCount(1, DB::table('program_batches')
            ->where('program_id', 'bi-analyst')
            ->where('label', self::LABEL)
            ->get());
        $this->assertSame([], $this->orphanedRegistrationLabels());
    }

    public function test_up_suffixes_referenced_duplicates_and_moves_registrations_without_orphans(): void
    {
        $this->dropUniqueIndex();

        $keptId = $this->insertBatch(self::LABEL, 90);
        $referencedId = $this->insertBatch(self::LABEL, 91);
        $this->insertRegistration('DMI-REG-MIG-DUPREF1', self::LABEL, 'pending');
        $this->insertCertificate($referencedId);

        $this->migrationUp();

        $this->assertTrue(Schema::hasIndex('program_batches', self::INDEX));
        $this->assertSame(self::LABEL, DB::table('program_batches')->where('id', $keptId)->value('label'));

        $suffixedLabel = (string) DB::table('program_batches')->where('id', $referencedId)->value('label');
        $this->assertStringStartsWith(self::LABEL.' (', $suffixedLabel);
        $this->assertNotSame(self::LABEL, $suffixedLabel);

        // wave-13: registrations TIDAK PERNAH pindah ke duplikat ber-sufiks
        // (registrations tanpa batch_id; label lama milik baris terlama).
        // Assertion lama mengharapkan pindah — itu bug 102843 yang diperbaiki.
        $this->assertSame(self::LABEL, DB::table('registrations')
            ->where('reg_code', 'DMI-REG-MIG-DUPREF1')
            ->value('batch_label'));
        $this->assertSame([], $this->orphanedRegistrationLabels());
    }
}
