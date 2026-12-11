<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wave-14 Lane 7 (verifikasi MariaDB nyata): kolom program terlalu sempit
 * untuk nilai sah — strict mode menolak dengan 1406.
 *
 * - programs.scheme string(16) -> 32: skema administratif ("Data Science
 *   Specialist") dan label program kustom; katalog lama pun bisa >16.
 * - registrations.scheme string(16) -> 32: salinan dari programs.scheme
 *   yang sama.
 * - programs.reg_code string(6) -> 16: slug kode program mengikuti id
 *   (string 64) — "PRG-UJI-BATAL" 12 char sudah sah sebagai id.
 *
 * Lebar hanya digeletarkan; tidak ada truncation arah sebaliknya.
 * down(): mempersempit — GAGAL di strict bila ada nilai melebihi lebar lama
 * (aman: data prod seed saat ini max 7/2 char, lihat seed-programs.json).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('programs') && Schema::hasColumn('programs', 'scheme')) {
            Schema::table('programs', function (Blueprint $table): void {
                $table->string('scheme', 32)->change();
            });
        }

        if (Schema::hasTable('programs') && Schema::hasColumn('programs', 'reg_code')) {
            Schema::table('programs', function (Blueprint $table): void {
                $table->string('reg_code', 16)->change();
            });
        }

        if (Schema::hasTable('registrations') && Schema::hasColumn('registrations', 'scheme')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->string('scheme', 32)->change();
            });

            // PERBAIKAN wave-13 (000018): ->change() di SQLite me-rebuild
            // tabel dan doctrine/dbal menulis ulang indeks parsial 000014
            // sebagai unique penuh. Buat ulang definisi persis 000014.
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('DROP INDEX IF EXISTS uniq_reg_active_email');
                DB::statement(
                    "CREATE UNIQUE INDEX IF NOT EXISTS uniq_reg_active_email"
                    ." ON registrations (program_id, batch_label, LOWER(email))"
                    ." WHERE status IN ('pending', 'confirmed', 'paid')"
                );
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('registrations') && Schema::hasColumn('registrations', 'scheme')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->string('scheme', 16)->change();
            });
        }

        if (Schema::hasTable('programs') && Schema::hasColumn('programs', 'reg_code')) {
            Schema::table('programs', function (Blueprint $table): void {
                $table->string('reg_code', 6)->change();
            });
        }

        if (Schema::hasTable('programs') && Schema::hasColumn('programs', 'scheme')) {
            Schema::table('programs', function (Blueprint $table): void {
                $table->string('scheme', 16)->change();
            });
        }
    }
};
