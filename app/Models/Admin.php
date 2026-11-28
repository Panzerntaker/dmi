<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Allowlist akses Panel Admin (kontrak `/api/admins`).
 */
class Admin extends Model
{
    protected $fillable = [
        'uid',
        'email',
        'label',
        'added_by',
    ];
}
