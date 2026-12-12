<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TODO100 wave-13: penyeimbang lebar kolom vs sumber data nyata (strict mode).
 *
 * - registrations.batch_place 100 -> 120: mengikuti program_batches.place
 *   (varchar 120, validasi admin max:120) yang disalin verbatim ke
 *   registrations.batch_place. Di atas 100 char, INSERT/copy gagal di
 *   MySQL strict (1406) atau terpotong diam-diam di non-strict.
 * - audit_logs.actor_uid 64 -> 128: mengikuti users.uid/admins.uid varchar(128);
 *   AuditLogger menulis uid pengguna apa adanya.
 * - audit_logs.target_id 120 -> 128: target berbentuk uid (maks 128).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('registrations') && Schema::hasColumn('registrations', 'batch_place')) {
            // wave-15 (temuan deploy STB SQLite prod): ->change() di SQLite
            // me-rebuild tabel; DBAL menulis ulang indeks parsial 000014
            // sebagai unique penuh (program_id,batch_label) dan pembuatan
            // indeks itu GAGAL (23000) bila ada >1 baris per batch — data
            // nyata, bukan data uji. Lebar varchar tidak ditegakkan SQLite,
            // jadi widen di SQLite tidak perlu; lewati change() di sana.
            // Di MariaDB/MySQL change() tidak rebuild — tetap dijalankan.
            if (DB::getDriverName() !== 'sqlite') {
                Schema::table('registrations', function (Blueprint $table): void {
                    $table->string('batch_place', 120)->change();
                });
            }
        }

        if (Schema::hasTable('audit_logs') && Schema::hasColumn('audit_logs', 'actor_uid')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->string('actor_uid', 128)->nullable()->change();
            });
        }

        if (Schema::hasTable('audit_logs') && Schema::hasColumn('audit_logs', 'target_id')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->string('target_id', 128)->nullable()->change();
            });
        }
    }


    private function overLength(string $table, string $column, int $limit): int
    {
        $expr = DB::getDriverName() === 'sqlite'
            ? "LENGTH({$column})"
            : "CHAR_LENGTH({$column})";

        return (int) DB::table($table)->whereRaw("{$expr} > {$limit}")->count();
    }

    public function down(): void
    {
        // MARIA-P2-2: preflight sebelum mempersempit. Di strict mode satu
        // baris > lebar lama = 1406 di tengah rollback, DDL autocommit
        // membuat skema setengah jalan. Tolak DULU bila ada data sempit-mu.
        if (Schema::hasTable('registrations')) {
            $over = $this->overLength('registrations', 'batch_place', 100);
            if ($over > 0) {
                throw new \RuntimeException("Rollback 000018 ditolak: {$over} registrations.batch_place melebihi 100 karakter; persempit akan gagal 1406 separuh jalan.");
            }
        }
        if (Schema::hasTable('audit_logs')) {
            $overA = $this->overLength('audit_logs', 'actor_uid', 64);
            $overT = $this->overLength('audit_logs', 'target_id', 120);
            if ($overA > 0 || $overT > 0) {
                throw new \RuntimeException("Rollback 000018 ditolak: audit_logs actor_uid>64 ({$overA}) / target_id>120 ({$overT}) melebihi lebar lama.");
            }
        }
        if (Schema::hasTable('registrations') && Schema::hasColumn('registrations', 'batch_place')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->string('batch_place', 100)->change();
            });
        }

        if (Schema::hasTable('audit_logs') && Schema::hasColumn('audit_logs', 'actor_uid')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->string('actor_uid', 64)->nullable()->change();
            });
        }

        if (Schema::hasTable('audit_logs') && Schema::hasColumn('audit_logs', 'target_id')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->string('target_id', 120)->nullable()->change();
            });
        }
    }
};
