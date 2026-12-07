<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Sertifikat terbit untuk verifikasi publik berbasis SHA-256 digest.
 */
class Certificate extends Model
{
    public const CACHE_SAMPLES_KEY = 'dmi:public:cert_samples:v1';

    public const CURRENT_TEMPLATE_VERSION = 'v1.0';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_REVOKED];

    public const DEFAULT_TUK = 'PT Dharma Masagi Indonesia';
    public const DEFAULT_LSP = 'LSP Media Informatika (BNSP-LSP-2121-ID)';

    protected $table = 'certificates';

    protected $primaryKey = 'cert_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'cert_id',
        'holder',
        'scheme',
        'unit_group',
        'issued',
        'issued_label',
        'valid_label',
        'assessor',
        'reg_bnsp',
        'tuk',
        'lsp',
        'batch_label',
        'batch_id',
        'registration_code',
        'template_version',
        'status',
        'issued_by_uid',
    ];

    protected function casts(): array
    {
        return [
            'issued' => 'date:Y-m-d',
            'batch_id' => 'integer',
        ];
    }

    /** @return BelongsTo<ProgramBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProgramBatch::class, 'batch_id', 'id');
    }

    /** @return BelongsTo<Registration, $this> */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'registration_code', 'reg_code');
    }

    protected static function booted(): void
    {
        $flush = static function (): void {
            Cache::forget(self::CACHE_SAMPLES_KEY);
        };

        static::saved($flush);
        static::deleted($flush);
    }
}
