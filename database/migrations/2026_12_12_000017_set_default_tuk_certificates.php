<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TODO100 #75 (wave-11): penyeimbang default `certificates.tuk`.
 *
 * Migrasi awal 000007 pernah ber-default 'TUK-2121-067 - ...' lalu diedit
 * di tempat (8e0d956) tanpa ALTER; 000011 hanya me-backfill data, bukan
 * default skema. DB yang sempat menjalankan 000007 versi lama masih
 * ber-default kode TUK lama — INSERT yang mengandalkan default DB akan
 * lolos nilai usang. Migrasi ini menyamakan default + backfill idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('certificates') || ! Schema::hasColumn('certificates', 'tuk')) {
            return;
        }

        Schema::table('certificates', function (Blueprint $table): void {
            $table->string('tuk', 140)->default('PT Dharma Masagi Indonesia')->change();
        });

        DB::table('certificates')
            ->where('tuk', 'like', 'TUK-2121-067%')
            ->update(['tuk' => 'PT Dharma Masagi Indonesia']);
    }

    public function down(): void
    {
        // Sengaja kosong: tidak mengembalikan kode TUK lama (pola sama 000011).
    }
};
