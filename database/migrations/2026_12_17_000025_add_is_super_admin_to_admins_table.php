<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S-01: hierarki Super Admin yang nyata.
 *
 * Menambah flag `is_super_admin` pada allowlist `admins`, lalu menandai admin
 * utama yang sudah ada. Urutan:
 *   1. baris berlabel 'Super Admin Utama' (case-insensitive);
 *   2. uid `super-admin-bootstrap`;
 *   3. bila masih belum ada Super Admin eksplisit, baris admin paling awal
 *      (created_at, id) — supaya akun operator utama instalasi live tetap
 *      terlindungi setelah upgrade.
 *
 * Baris yatim `super-admin-bootstrap` ikut ditandai agar konsisten dengan
 * kontrak Admin::isSuperAdmin(), tetapi pemilihan fallback "paling awal"
 * hanya jalan bila belum ada yang ditandai.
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

        $flagged = false;

        // 1) Semua baris berlabel 'Super Admin Utama' (case-insensitive).
        $primaryIds = DB::table('admins')
            ->whereRaw('LOWER(label) = ?', ['super admin utama'])
            ->pluck('id');
        if ($primaryIds->isNotEmpty()) {
            DB::table('admins')->whereIn('id', $primaryIds)->update(['is_super_admin' => true]);
            $flagged = true;
        }

        // 2) Baris uid super-admin-bootstrap (termasuk yatim).
        $bootstrapIds = DB::table('admins')
            ->whereRaw('LOWER(uid) = ?', ['super-admin-bootstrap'])
            ->pluck('id');
        if ($bootstrapIds->isNotEmpty()) {
            DB::table('admins')->whereIn('id', $bootstrapIds)->update(['is_super_admin' => true]);
            $flagged = true;
        }

        // 3) Belum ada Super Admin sama sekali: lindungi admin paling awal
        //    (created_at, id) agar operator utama instalasi live tetap aman.
        if (! $flagged) {
            $earliest = DB::table('admins')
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
