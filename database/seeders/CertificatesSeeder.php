<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sumber data sertifikat: database/seed-data/seed-certificates.json
 * (hasil ekstraksi 1:1 dari registry bawaan).
 */
class CertificatesSeeder extends Seeder
{
    use \Database\Seeders\Concerns\GuardsProductionSeed;

    public function run(): void
    {
        if (! $this->seedAllowedHere()) {
            return;
        }

        foreach (self::certificates() as $cert) {
            // `status`, `issued_by_uid`, dan `created_at` hanya diisi saat
            // INSERT. Dulu ketiganya ikut ditulis pada update, sehingga setiap
            // `db:seed --force` mengaktifkan kembali sertifikat yang sudah
            // dicabut (masalah kepatuhan: sertifikat tercabut tampil valid di
            // halaman verifikasi publik) dan menimpa waktu terbit aslinya.
            $payload = [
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
                'updated_at' => now(),
            ];

            $exists = DB::table('certificates')->where('cert_id', $cert['certId'])->exists();
            if (! $exists) {
                $payload['status'] = $cert['status'];
                $payload['issued_by_uid'] = $cert['issuedByUid'];
                $payload['created_at'] = now();
            }

            DB::table('certificates')->updateOrInsert(['cert_id' => $cert['certId']], $payload);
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
