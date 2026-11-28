<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Sertifikat terbit untuk verifikasi publik berbasis SHA-256 digest.
 */
class Certificate extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_REVOKED];

    public const DEFAULT_TUK = 'TUK-2121-067 - PT Dharma Masagi Indonesia';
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
        'status',
        'issued_by_uid',
    ];

    protected function casts(): array
    {
        return [
            'issued' => 'date:Y-m-d',
        ];
    }
}
