<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S-01: hierarki Super Admin yang nyata.
 *
 * Menambah flag `is_super_admin` pada allowlist `admins`, lalu menandai admin
 * utama yang sudah ada. Hanya baris yang benar-benar memiliki akun
 * `users.role = admin` aktif yang dihitung; baris yatim (uid tanpa akun,
 * termasuk `super-admin-bootstrap` yatim) TIDAK boleh mengisi flag karena
 * akan mematikan fallback untuk semua admin nyata. Urutan:
 *   1. baris berlabel 'Super Admin Utama' (case-insensitive) yang akunnya ada;
 *   2. uid `super-admin-bootstrap` yang akunnya ada;
 *   3. bila masih belum ada Super Admin eksplisit, baris admin paling awal
 *      (created_at, id) yang akunnya ada — supaya akun operator utama
 *      instalasi live tetap terlindungi setelah upgrade.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('admins', 'is_super_admin')) {
            Schema::table('admins', function (Blueprint $table): void {
                $table->boolean('is_super_admin')->default(false);
            });
        }

        // Akun admin aktif yang uid-nya terdaftar di allowlist.
        $activeAdminUids = DB::table('users')
            ->where('role', 'admin')
            ->whereNull('disabled_at')
            ->whereIn('uid', DB::table('admins')->select('uid'))
            ->pluck('uid')
            ->all();

        if ($activeAdminUids === []) {
            return;
        }

        $flagged = false;

        // 1) Semua baris berlabel 'Super Admin Utama' (case-insensitive).
        $primaryIds = DB::table('admins')
            ->whereRaw('LOWER(label) = ?', ['super admin utama'])
            ->whereIn('uid', $activeAdminUids)
            ->pluck('id');
        if ($primaryIds->isNotEmpty()) {
            DB::table('admins')->whereIn('id', $primaryIds)->update(['is_super_admin' => true]);
            $flagged = true;
        }

        // 2) Baris uid super-admin-bootstrap yang punya akun nyata.
        $bootstrapIds = DB::table('admins')
            ->whereRaw('LOWER(uid) = ?', ['super-admin-bootstrap'])
            ->whereIn('uid', $activeAdminUids)
            ->pluck('id');
        if ($bootstrapIds->isNotEmpty()) {
            DB::table('admins')->whereIn('id', $bootstrapIds)->update(['is_super_admin' => true]);
            $flagged = true;
        }

        // 3) Belum ada Super Admin sama sekali: lindungi admin paling awal
        //    (created_at, id) yang punya akun admin aktif.
        if (! $flagged) {
            $earliest = DB::table('admins')
                ->whereIn('uid', $activeAdminUids)
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if ($earliest !== null) {
                DB::table('admins')->where('id', $earliest->id)->update(['is_super_admin' => true]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('admins', 'is_super_admin')) {
            Schema::table('admins', function (Blueprint $table): void {
                $table->dropColumn('is_super_admin');
            });
        }
    }
};
