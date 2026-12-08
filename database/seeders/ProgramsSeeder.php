<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sumber data program: SEED_PROGRAMS pada src/data/seedData.ts.
 *
 * Nilai di bawah dicerminkan 1:1 dari file TypeScript tersebut agar katalog publik
 * tidak berubah saat frontend beralih dari mode seed lokal ke API Laravel.
 * Format tiap entri memakai key camelCase yang sama dengan `Program` di domain.ts.
 */
class ProgramsSeeder extends Seeder
{
    public function run(): void
    {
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

            DB::table('program_batches')->where('program_id', $program['id'])->delete();
            foreach (array_values($batches) as $index => $batch) {
                DB::table('program_batches')->insert([
                    'program_id' => $program['id'],
                    'label' => $batch['label'],
                    'mode' => $batch['mode'],
                    'place' => $batch['place'],
                    'seats' => (int) $batch['seats'],
                    'capacity' => (int) $batch['seats'],
                    'sort_order' => $index,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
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
