<?php

namespace Database\Seeders;

use App\Models\Partner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seed institusi mitra bawaan dari config('dmi.partners').
 */
class PartnersSeeder extends Seeder
{
    use \Database\Seeders\Concerns\GuardsProductionSeed;

    public function run(): void
    {
        if (! $this->seedAllowedHere()) {
            return;
        }

        $partners = config('dmi.partners', []);

        foreach (array_values($partners) as $index => $partner) {
            $id = Str::slug((string) ($partner['shortCode'] ?? $partner['name'] ?? 'mitra-'.($index + 1)));

            $existsPartner = DB::table('partners')->where('id', $id)->exists();
            $partnerPayload = [
                    'no' => (string) ($partner['no'] ?? str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)),
                    'name' => (string) $partner['name'],
                    'short_code' => (string) $partner['shortCode'],
                    'kind' => (string) ($partner['scope'] ?? 'Kolaborasi Uji Kompetensi'),
                    'logo_url' => $partner['logo'] ?: null,
                    'sort_order' => $index,
                    'updated_at' => now(),
                ];
            if (! $existsPartner) {
                $partnerPayload['created_at'] = now();
            }
            DB::table('partners')->updateOrInsert(['id' => $id], $partnerPayload);
        }

        Cache::forget(Partner::CACHE_KEY);
        app()->forgetInstance('dmi.resolved_config');
    }
}
