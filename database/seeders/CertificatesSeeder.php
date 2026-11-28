<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sumber data sertifikat: SEED_CERTIFICATES pada src/data/seedData.ts.
 * Data fixture: database/seed-data/seed-certificates.json (hasil ekstraksi 1:1).
 */
class CertificatesSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::certificates() as $cert) {
            DB::table('certificates')->updateOrInsert(
                ['cert_id' => $cert['certId']],
                [
                    'holder' => $cert['holder'],
                    'scheme' => $cert['scheme'],
                    'unit_group' => $cert['unitGroup'],
                    'issued' => $cert['issued'],
                    'issued_label' => $cert['issuedLabel'],
                    'valid_label' => $cert['validLabel'],
                    'assessor' => $cert['assessor'],
                    'reg_bnsp' => $cert['regBnsp'],
                    'tuk' => $cert['tuk'],
                    'lsp' => $cert['lsp'],
                    'status' => $cert['status'],
                    'issued_by_uid' => $cert['issuedByUid'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function certificates(): array
    {
        $path = base_path('database/seed-data/seed-certificates.json');

        if (! is_file($path)) {
            throw new \RuntimeException("Seed sertifikat tidak ditemukan: {$path}");
        }

        /** @var list<array<string, mixed>> $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
