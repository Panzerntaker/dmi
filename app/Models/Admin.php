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
        'is_super_admin',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_super_admin' => 'boolean',
        ];
    }

    /**
     * Apakah akun ini Super Admin (otoritas penuh atas allowlist admin)?
     *
     * Kontrak untuk controller & view panel:
     *   - WAJIB lolos `grantsAdmin()` (role admin + baris allowlist uid).
     *   - true bila baris allowlist-nya `is_super_admin = true`, uid-nya
     *     `super-admin-bootstrap`, atau uid-nya terdaftar di
     *     `config('dmi.super_admin_uids')` (env SUPER_ADMIN_UIDS).
     *   - Kompatibilitas: bila TIDAK ada Super Admin eksplisit sama sekali
     *     (tidak ada baris ber-flag true dan config tidak menunjuk
     *     baris allowlist yang ada), semua admin allowlisted dianggap Super
     *     Admin. Ini menjaga test lama dan instalasi lama tetap berfungsi;
     *     migrasi 000025 member flag pada admin utama produksi sehingga
     *     fallback mati di instalasi nyata. Baris yatim
     *     `super-admin-bootstrap` SENGAJA tidak dihitung sebagai Super Admin
     *     eksplisit (ia hanya melindungi dirinya sendiri).
     */
    public static function isSuperAdmin(?User $user): bool
    {
        if (! static::grantsAdmin($user)) {
            return false;
        }

        $uid = trim((string) $user->uid);
        if ($uid === '') {
            return false;
        }

        $row = static::query()->where('uid', $uid)->first();
        if ($row === null) {
            return false;
        }

        if ((bool) $row->getAttribute('is_super_admin')) {
            return true;
        }

        $normalized = strtolower($uid);
        if ($normalized === 'super-admin-bootstrap') {
            return true;
        }

        if (in_array($normalized, static::configuredSuperAdminUids(), true)) {
            return true;
        }

        return ! static::hasExplicitSuperAdmin();
    }

    /**
     * @return list<string>
     */
    public static function configuredSuperAdminUids(): array
    {
        $raw = config('dmi.super_admin_uids', []);
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        $uids = [];
        foreach ((array) $raw as $uid) {
            $uid = strtolower(trim((string) $uid));
            if ($uid !== '') {
                $uids[] = $uid;
            }
        }

        return array_values(array_unique($uids));
    }

    /**
     * Ada Super Admin eksplisit di DB (flag true) atau config yang benar-benar
     * menunjuk akun admin aktif? Baris yatim (uid tanpa users admin aktif)
     * tidak dihitung, demikian pula bari yatim bootstrap. Tanpa akun nyata
     * yang bisa memakai hak ini, fallback tetap dianggap belum ada Super
     * Admin agar seluruh allowlist tidak terkunci.
     */
    public static function hasExplicitSuperAdmin(): bool
    {
        $activeAdminUids = User::query()
            ->where('role', User::ROLE_ADMIN)
            ->whereNull('disabled_at')
            ->select('uid');

        if (static::query()->where('is_super_admin', true)->whereIn('uid', $activeAdminUids)->exists()) {
            return true;
        }

        $configured = static::configuredSuperAdminUids();
        if ($configured === []) {
            return false;
        }

        foreach (static::query()->whereIn('uid', $activeAdminUids)->pluck('uid') as $uid) {
            if (in_array(strtolower(trim((string) $uid)), $configured, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apakah baris allowlist secara eksplisit dilindungi sebagai Super Admin
     * (flag, uid bootstrap, atau uid di config)? Dipakai view/guard pencabutan.
     * Sengaja tidak memakai fallback "belum ada Super Admin": baris biasa tetap
     * dapat dicabut selama Super Admin eksplisit sudah ada.
     */
    public static function isExplicitSuperAdminRow(self $row): bool
    {
        $uid = strtolower(trim((string) $row->uid));

        if ($uid === '') {
            return false;
        }

        return $uid === 'super-admin-bootstrap'
            || (bool) $row->getAttribute('is_super_admin')
            || in_array($uid, static::configuredSuperAdminUids(), true);
    }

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
