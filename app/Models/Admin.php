<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Allowlist akses Panel Admin (kontrak `/api/admins`).
 *
 * Kolom `email` bersifat INFORMASIONAL (label tampilan & riwayat). Otoritas
 * TIDAK PERNAH berasal dari kecocokan email: alamat email bisa didaftarkan
 * siapa pun yang menguasainya lebih dulu, sedangkan `uid` dibuat server dan
 * tidak bisa dipilih saat mendaftar.
 */
class Admin extends Model
{
    protected $fillable = [
        'uid',
        'email',
        'label',
        'added_by',
    ];

    /**
     * Satu-satunya sumber kebenaran otoritas admin.
     *
     * Syarat (keduanya wajib):
     *   1. users.role === 'admin'
     *   2. ada baris `admins` dengan uid === users.uid
     *
     * Pencocokan email sengaja TIDAK dipakai. Dulu gerbang menerima
     * `where('email', ...)->orWhere('uid', ...)`, sehingga akun member yang
     * mendaftar memakai email yang kebetulan ada di `admins` (atau baris
     * `admins` yang emailnya cocok tetapi uid-nya milik orang lain) lolos
     * gerbang selama kolom role-nya `admin`. Kini uid yang menentukan,
     * email hanya ikut dicatat.
     */
    public static function grantsAdmin(?User $user): bool
    {
        if ($user === null || $user->isDisabled() || ! $user->isAdmin()) {
            return false;
        }

        $uid = (string) $user->uid;

        // uid kosong tidak boleh mencocokkan baris `admins` ber-uid kosong.
        if ($uid === '') {
            return false;
        }

        return static::query()->where('uid', $uid)->exists();
    }
}
