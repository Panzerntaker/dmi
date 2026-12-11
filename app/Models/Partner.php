<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Institusi mitra penyelenggara uji kompetensi dan CBT.
 */
class Partner extends Model
{
    public const CACHE_KEY = 'dmi:partners:v1';

    public const COLLABORATION_KINDS = [
        'Kolaborasi Uji Kompetensi',
        'Aplikasi Ujian (CBT)',
        'Kolaborasi Pengembangan Aplikasi CBT',
        'Kolaborasi Akademik & Uji',
        'Mitra Industri & Vokasi',
        'Mitra Industri / Beasiswa',
        'Mitra Sertifikasi & Magang',
        'Badan Nasional',
    ];

    protected $table = 'partners';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'no',
        'name',
        'short_code',
        'kind',
        'logo_url',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (): void {
            Cache::forget(self::CACHE_KEY);
            app()->forgetInstance('dmi.resolved_config');
        };

        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * Daftar mitra ter-cache untuk publik & header/stats agar bebas query berulang.
     *
     * @return array<int, array{id:string,no:string,shortCode:string,name:string,scope:string,logo:?string}>
     */
    public static function cachedPublicList(): array
    {
        try {
            $partners = Cache::rememberForever(self::CACHE_KEY, static function (): array {
                return self::query()
                    ->orderBy('sort_order')
                    ->orderBy('no')
                    ->get()
                    ->map(static fn (self $p): array => [
                        'id' => $p->id,
                        'no' => $p->no,
                        'shortCode' => $p->short_code,
                        'name' => $p->name,
                        'scope' => $p->kind,
                        'logo' => $p->logo_url,
                    ])
                    ->all();
            });

            if ($partners !== []) {
                return $partners;
            }
        } catch (\Throwable) {
            // Abaikan bila tabel partners belum dimigrasikan pada boot awal.
        }

        return config('dmi.partners', []);
    }

    /**
     * Hasilkan kode monogram singkat otomatis bila input kosong (mis. "SMK Telkom" -> "SMKTEL").
     */
    public static function autoShortCode(string $name): string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];
        $words = array_values(array_filter($words, static fn (string $w): bool => $w !== ''));

        if ($words === []) {
            return 'MITRA';
        }

        if (count($words) === 1) {
            return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $words[0]) ?: 'MITRA', 0, 6));
        }

        $first = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $words[0]) ?: '');
        $second = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $words[1]) ?: '');

        if ($first === 'SMK' || $first === 'SMP' || $first === 'SMA') {
            return substr($first.substr($second, 0, 3), 0, 8);
        }

        $initials = '';
        foreach ($words as $w) {
            $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $w) ?: '');
            if ($clean !== '') {
                $initials .= $clean[0];
            }
        }

        return substr($initials ?: 'MITRA', 0, 8);
    }

    /**
     * Buat entri mitra baru dengan penomoran dan slug ID unik (dipakai bersama oleh Web & API).
     *
     * @param  array{name: string, shortCode?: ?string, kind?: ?string, logoUrl?: ?string}  $input
     */
    public static function createFromInput(array $input): self
    {
        $name = trim($input['name']);
        $shortCode = strtoupper(trim((string) ($input['shortCode'] ?? '')));
        if ($shortCode === '') {
            $shortCode = self::autoShortCode($name);
        }

        $baseId = Str::slug($shortCode ?: $name) ?: 'mitra';
        $id = $baseId;
        $suffix = 2;
        while (self::query()->whereKey($id)->exists()) {
            $id = $baseId.'-'.$suffix++;
        }

        $nextSort = ((int) self::query()->max('sort_order')) + 1;
        // wave-17 H4-H4: count()+1 menduplikasi `no` setelah delete;
        // max+1 sejajar $nextSort di atas.
        $nextNo = str_pad((string) (((int) self::query()->max('no')) + 1), 2, '0', STR_PAD_LEFT);

        return self::create([
            'id' => $id,
            'no' => $nextNo,
            'name' => $name,
            'short_code' => $shortCode,
            'kind' => trim((string) ($input['kind'] ?? '')) ?: self::COLLABORATION_KINDS[0],
            'logo_url' => filled($input['logoUrl'] ?? null) ? trim((string) $input['logoUrl']) : null,
            'sort_order' => $nextSort,
        ]);
    }
}
