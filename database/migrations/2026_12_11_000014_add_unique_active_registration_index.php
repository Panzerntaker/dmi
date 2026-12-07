<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indeks unik untuk pendaftaran yang MASIH memegang kursi.
 *
 * Pengecekan duplikat di controller berjalan di dalam transaksi, tetapi pada
 * SQLite dua permintaan yang benar-benar bersamaan tetap bisa sama-sama lolos
 * `exists()` sebelum salah satunya menulis — hasilnya dua baris untuk satu
 * email dan dua kursi terpotong. Indeks unik parsial ini menutup jendela itu
 * di level basis data.
 *
 * Parsial (`WHERE status IN ...`) supaya email yang sama boleh mendaftar lagi
 * setelah baris lamanya `cancelled`/`expired`. Ekspresi `LOWER(email)` membuat
 * `Budi@` dan `budi@` dianggap sama.
 *
 * SQLite mendukung indeks ekspresi + parsial (>= 3.9). Instalasi lain
 * dilewati dengan sengaja: MySQL perlu generated column, dan proyek ini
 * di-deploy di SQLite.
 */
return new class extends Migration
{
    private const INDEX = 'uniq_reg_active_email';

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        $statuses = "'pending', 'confirmed', 'paid'";

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS '.self::INDEX
            .' ON registrations (program_id, batch_label, LOWER(email))'
            .' WHERE status IN ('.$statuses.')'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
    }
};
