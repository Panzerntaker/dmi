<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pesan kontak admisi dari halaman publik.
 */
class Inquiry extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [self::STATUS_NEW, self::STATUS_IN_PROGRESS, self::STATUS_RESOLVED];

    protected $table = 'inquiries';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'full_name',
        'email',
        'topic',
        'message',
        'status',
    ];
}
