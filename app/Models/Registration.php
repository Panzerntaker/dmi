<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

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
    /**
     * Bentuk kanonik nomor telepon: digit saja, awalan 62 -> 0.
     * Dipakai untuk deduplikasi sehingga "+62 812-3456" dan "08123456"
     * dianggap nomor yang sama.
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        }

        return substr($digits, 0, 20);
    }

    public const HOLDING_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_CONFIRMED,
        self::STATUS_PAID,
    ];

    public const AFFILIATIONS = ['Pelajar/Mahasiswa', 'Umum', 'Perusahaan'];

    /** Nama indeks unik yang menjaga satu email = satu kursi aktif (lihat migrasi 2026_12_11_000014). */
    public const ACTIVE_EMAIL_INDEX = 'uniq_reg_active_email';

    /**
     * Apakah exception ini berasal dari pelanggaran indeks unik email aktif?
     *
     * Pesan berbeda per mesin:
     *  - SQLite : `UNIQUE constraint failed: index 'uniq_reg_active_email'`
     *  - MySQL  : `Duplicate entry '...' for key 'registrations.uniq_reg_active_email'`
     *  - MariaDB: `Duplicate entry '...' for key 'uniq_reg_active_email'`
     *
     * Sengaja mencocokkan NAMA INDEKS, bukan kode 1062 secara umum, agar
     * tabrakan primary key `reg_code` tidak salah dilaporkan sebagai duplikat email.
     */
    public static function isDuplicateActiveEmail(QueryException $e): bool
    {
        return str_contains($e->getMessage(), self::ACTIVE_EMAIL_INDEX);
    }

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
        'phone_norm',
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
