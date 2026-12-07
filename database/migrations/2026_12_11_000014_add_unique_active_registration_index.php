<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks unik untuk pendaftaran yang MASIH memegang kursi.
 *
 * Pengecekan duplikat di controller berjalan di dalam transaksi, tetapi dua
 * permintaan yang benar-benar bersamaan tetap bisa sama-sama lolos `exists()`
 * sebelum salah satunya menulis — hasilnya dua baris untuk satu email dan dua
 * kursi terpotong. Indeks unik ini menutup jendela itu di level basis data.
 *
 * Semantik yang diinginkan adalah indeks unik PARSIAL (hanya baris yang masih
 * memegang kursi), supaya email yang sama boleh mendaftar lagi setelah baris
 * lamanya `cancelled`/`expired`.
 *
 * Implementasi per mesin:
 *  - SQLite  : indeks ekspresi + `WHERE` parsial (native).
 *  - MySQL/MariaDB: generated column `active_email_key` yang bernilai
 *    `LOWER(email)` saat status memegang kursi dan NULL selain itu. Indeks unik
 *    MySQL mengabaikan NULL, sehingga efeknya identik dengan indeks parsial.
 *
 * Sebelumnya MySQL dilewati, yang berarti proteksi ini hilang di produksi
 * begitu VPS memakai MySQL.
 */
return new class extends Migration
{
    private const INDEX = 'uniq_reg_active_email';

    private const GENERATED_COLUMN = 'active_email_key';

    /** Status yang masih memegang kursi (selaras dengan Registration::HOLDING_STATUSES). */
    private const HOLDING = "'pending', 'confirmed', 'paid'";

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS '.self::INDEX
                .' ON registrations (program_id, batch_label, LOWER(email))'
                .' WHERE status IN ('.self::HOLDING.')'
            );

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->createForMySql();

            return;
        }

        // Mesin lain (PostgreSQL/SQL Server) tidak dipakai proyek ini.
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS '.self::INDEX);

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if ($this->mySqlIndexExists()) {
                DB::statement('ALTER TABLE registrations DROP INDEX '.self::INDEX);
            }

            if (Schema::hasColumn('registrations', self::GENERATED_COLUMN)) {
                DB::statement('ALTER TABLE registrations DROP COLUMN '.self::GENERATED_COLUMN);
            }
        }
    }

    private function createForMySql(): void
    {
        if (! Schema::hasColumn('registrations', self::GENERATED_COLUMN)) {
            DB::statement(
                'ALTER TABLE registrations ADD COLUMN '.self::GENERATED_COLUMN
                .' VARCHAR(160) GENERATED ALWAYS AS ('
                .'CASE WHEN status IN ('.self::HOLDING.') THEN LOWER(email) ELSE NULL END'
                .') STORED'
            );
        }

        if (! $this->mySqlIndexExists()) {
            DB::statement(
                'ALTER TABLE registrations ADD UNIQUE INDEX '.self::INDEX
                .' (program_id, batch_label, '.self::GENERATED_COLUMN.')'
            );
        }
    }

    /**
     * `CREATE INDEX IF NOT EXISTS` tidak didukung MySQL 8, jadi keberadaan
     * indeks diperiksa lewat information_schema.
     */
    private function mySqlIndexExists(): bool
    {
        $database = DB::connection()->getDatabaseName();

        $row = DB::selectOne(
            'SELECT 1 AS ada FROM information_schema.statistics'
            .' WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1',
            [$database, 'registrations', self::INDEX]
        );

        return $row !== null;
    }
};
