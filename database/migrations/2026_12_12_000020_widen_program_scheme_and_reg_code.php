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
            // wave-15: sama seperti 000018 — ->change() registrations di
            // SQLite me-rebuild tabel dan DBAL gagal membuat ulang indeks
            // parsial sebagai unique penuh pada data nyata. Lebar varchar
            // tidak ditegakkan SQLite; lewati di sana, jalankan di MariaDB.
            if (DB::getDriverName() !== 'sqlite') {
                Schema::table('registrations', function (Blueprint $table): void {
                    $table->string('scheme', 32)->change();
                });
            }
        }
    }

    public function down(): void
    {
        // MARIA-P2-2: preflight CHAR_LENGTH sebelum mempersempit (lihat 000018).
        if (DB::getDriverName() !== 'sqlite') {
            if (Schema::hasTable('registrations') && Schema::hasColumn('registrations', 'scheme')) {
                $over = DB::table('registrations')->whereRaw('CHAR_LENGTH(scheme) > 16')->count();
                if ($over > 0) {
                    throw new \RuntimeException("Rollback 000020 ditolak: {$over} registrations.scheme melebihi 16 karakter.");
                }
            }
            if (Schema::hasTable('programs')) {
                $overS = DB::table('programs')->whereRaw('CHAR_LENGTH(scheme) > 16')->count();
                $overR = DB::table('programs')->whereRaw('CHAR_LENGTH(reg_code) > 6')->count();
                if ($overS > 0 || $overR > 0) {
                    throw new \RuntimeException("Rollback 000020 ditolak: programs.scheme>16 ({$overS}) / reg_code>6 ({$overR}).");
                }
            }
        }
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
