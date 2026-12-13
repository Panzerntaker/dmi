<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Program sertifikasi / pelatihan.
 *
 * Kolom JSON (req, units, curriculum) disimpan sebagai TEXT + cast array agar portabel
 * di MySQL, MariaDB, maupun SQLite.
 */
class Program extends Model
{
    public const CACHE_PROGRAMS_KEY = 'dmi:public:programs:v1';

    public const CACHE_CATEGORIES_KEY = 'dmi:public:categories:v1';

    protected $table = 'programs';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'reg_code',
        'title',
        'scheme',
        'scheme_label',
        'scheme_code',
        'cat',
        'cat_label',
        'price',
        'fee_uji',
        'fee_latih',
        'jp',
        'unit_group',
        'audience',
        'outcome',
        'delivery',
        'requirements_json',
        'units_json',
        'curriculum_json',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'fee_uji' => 'integer',
            'fee_latih' => 'integer',
            'jp' => 'integer',
            'active' => 'boolean',
            'requirements_json' => 'array',
            'units_json' => 'array',
            'curriculum_json' => 'array',
        ];
    }

    /** @return HasMany<ProgramBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(ProgramBatch::class, 'program_id', 'id')->orderBy('sort_order')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public static function flushPublicCache(?string $programId = null): void
    {
        $flush = static function () use ($programId): void {
            Cache::forget(self::CACHE_PROGRAMS_KEY);
            Cache::forget(self::CACHE_CATEGORIES_KEY);
            // W33-BE-08: varian publik API ikut ter-flush setiap mutasi program.
            Cache::forget('dmi:api:programs:public:v1');
            if ($programId !== null && $programId !== '') {
                Cache::forget('dmi:public:program:'.$programId.':v1');
            }
        };

        // W26-C-01: di dalam transaksi, flush harus menunggu commit —
        // rollback sesudah Cache::forget tidak bisa mengembalikan cache,
        // dan pembaca di antaranya mengisi ulang cache dengan nilai
        // pra-rollback (stale sampai TTL). Di luar transaksi callback
        // afterCommit berjalan langsung, jadi cabang ini cukup aman.
        \Illuminate\Support\Facades\DB::afterCommit($flush);
    }

    protected static function booted(): void
    {
        static::saved(static function (self $program): void {
            self::flushPublicCache($program->id);
        });

        static::deleted(static function (self $program): void {
            self::flushPublicCache($program->id);
        });
    }
}
