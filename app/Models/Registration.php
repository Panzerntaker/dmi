<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pendaftaran peserta. `reg_code` adalah primary key bisnis (dipakai frontend & admin).
 */
class Registration extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';
    /** Hold kursi kedaluwarsa sebelum dibayar/dikonfirmasi. */
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_CONFIRMED,
        self::STATUS_PAID,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    /** Status yang masih memegang kursi (kuota dianggap terpakai). */
    public const HOLDING_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_CONFIRMED,
        self::STATUS_PAID,
    ];

    public const AFFILIATIONS = ['Pelajar/Mahasiswa', 'Umum', 'Perusahaan'];

    protected $table = 'registrations';

    protected $primaryKey = 'reg_code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'reg_code',
        'user_uid',
        'program_id',
        'program_title',
        'scheme',
        'batch_label',
        'batch_place',
        'batch_start_date',
        'batch_end_date',
        'full_name',
        'email',
        'phone',
        'affiliation',
        'total_price',
        'status',
        'admin_note',
        'hold_expires_at',
        'consent_at',
        'consent_ip_hash',
    ];

    protected function casts(): array
    {
        return [
            'total_price' => 'integer',
            'hold_expires_at' => 'datetime',
            'consent_at' => 'datetime',
        ];
    }
}
