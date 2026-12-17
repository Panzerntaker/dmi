<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S-02: akun admin tidak boleh memakai remember-me 400 hari.
 *
 * Cookie recaller berisi `id|remember_token|hash-sandi`. Mengosongkan
 * `users.remember_token` untuk semua akun admin yang ada saat deploy membuat
 * cookie 400 hari yang sudah terlanjur tersimpan di peramban tidak lagi cocok
 * dengan DB. Login admin berikutnya (AuthController::store) juga memutar token
 * dan menghapus cookie recaller, jadi tidak terbentuk cookie baru.
 *
 * Admin = role `admin` ATAU uid terdaftar di tabel `admins`. Query builder
 * dipakai agar kompatibel SQLite dan MariaDB. Token acak tidak dapat
 * dipulihkan, jadi `down()` sengaja tidak mengisi ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $query = DB::table('users')->where('role', 'admin');

        if (Schema::hasTable('admins')) {
            $query->orWhereIn('uid', DB::table('admins')->select('uid'));
        }

        $query->update(['remember_token' => null]);
    }

    public function down(): void
    {
        // Token remember acak yang sudah dihapus tidak dapat direkonstruksi.
    }
};
