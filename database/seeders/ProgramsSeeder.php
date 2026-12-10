<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sumber data program: database/seed-data/seed-programs.json.
 *
 * Nilai di bawah dicerminkan 1:1 dari berkas JSON tersebut agar katalog publik
 * tidak berubah saat data dipindahkan dari seed lokal ke database Laravel.
 * Format tiap entri memakai key camelCase yang sama dengan ProgramResource.
 */
class ProgramsSeeder extends Seeder
{
    use \Database\Seeders\Concerns\GuardsProductionSeed;

    public function run(): void
    {
        if (! $this->seedAllowedHere()) {
            return;
        }

        $programs = self::programs();

        foreach ($programs as $program) {
            $batches = $program['batches'] ?? [];
            unset($program['batches']);

            DB::table('programs')->updateOrInsert(
                ['id' => $program['id']],
                [
                    'reg_code' => $program['regCode'],
                    'title' => $program['title'],
                    'scheme' => $program['scheme'],
                    'scheme_label' => $program['schemeLabel'],
                    'scheme_code' => $program['schemeCode'],
                    'cat' => $program['cat'],
                    'cat_label' => $program['catLabel'],
                    'price' => (int) $program['price'],
                    'fee_uji' => (int) ($program['feeUji'] ?? 0),
                    'fee_latih' => (int) ($program['feeLatih'] ?? 0),
                    'jp' => (int) $program['jp'],
                    'unit_group' => $program['unitGroup'] ?? '',
                    'audience' => $program['audience'],
                    'outcome' => $program['outcome'],
                    'delivery' => $program['delivery'],
                    'requirements_json' => json_encode(array_values($program['req'] ?? []), JSON_UNESCAPED_UNICODE),
                    'units_json' => json_encode(array_values($program['units'] ?? []), JSON_UNESCAPED_UNICODE),
                    'curriculum_json' => json_encode(array_values($program['curriculum'] ?? []), JSON_UNESCAPED_UNICODE),
                    'active' => (bool) ($program['active'] ?? true),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            // Batch: updateOrInsert per (program_id,label), TANPA delete().
            //
            // Versi lama menghapus seluruh batch lalu insert ulang dengan id
            // baru. Karena `certificates.batch_id` memakai FK nullOnDelete,...
            // setiap deploy memutus sertifikat dari batch-nya; dan `seats`
            // diisi angka seed sehingga kuota membengkak di atas jumlah
            // pendaftar nyata.
            //
            // `seats`/`capacity` hanya ditulis saat baris BARU. Untuk baris
            // yang sudah ada, hanya metadata jadwal yang diperbarui.
            foreach (array_values($batches) as $index => $batch) {
                $exists = DB::table('program_batches')
                    ->where('program_id', $program['id'])
                    ->where('label', $batch['label'])
                    ->exists();

                $payload = [
                    'mode' => $batch['mode'],
                    'place' => $batch['place'],
                    'sort_order' => $index,
                    'updated_at' => now(),
                ];

                if (! $exists) {
                    $payload['seats'] = (int) $batch['seats'];
                    $payload['capacity'] = (int) $batch['seats'];
                    $payload['created_at'] = now();
                }

                DB::table('program_batches')->updateOrInsert(
                    ['program_id' => $program['id'], 'label' => $batch['label']],
                    $payload
                );
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function programs(): array
    {
        $path = base_path('database/seed-data/seed-programs.json');

        if (! is_file($path)) {
            throw new \RuntimeException("Seed program tidak ditemukan: {$path}");
        }

        /** @var list<array<string, mixed>> $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * Placeholder uid dipakai bila seeder dijalankan tanpa akun admin.
     */
    public static function fallbackUid(): string
    {
        return 'seed-dmi';
    }

    /**
     * Kode registrasi program berbasis inisial judul (dipakai sertifikat).
     */
    public static function regCodeFor(string $programId): string
    {
        foreach (self::programs() as $program) {
            if (($program['id'] ?? null) === $programId) {
                return (string) $program['regCode'];
            }
        }

        return Str::upper(Str::substr($programId, 0, 2));
    }
}
