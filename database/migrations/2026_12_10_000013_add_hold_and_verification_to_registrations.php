<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hold kursi berbatas waktu + kolom kepatuhan PDP.
 *
 * Sebelumnya kursi langsung "terbakar" saat baris pendaftaran dibuat: pendaftar
 * anonim dengan email palsu memotong kuota batch secara permanen. Dengan
 * `hold_expires_at`, kursi hanya dipesan selama masa tenggang lalu dikembalikan
 * otomatis oleh `registrations:expire-holds`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            // Batas waktu kursi dipesan. NULL = tanpa kedaluwarsa (data lama).
            $table->timestamp('hold_expires_at')->nullable()->after('status');
            // Indeks untuk job kedaluwarsa: cari pending yang sudah lewat tanpa full scan.
            $table->index(['status', 'hold_expires_at'], 'idx_reg_hold_expiry');

            // Kepatuhan UU PDP: kapan consent diberikan dan dari mana.
            $table->timestamp('consent_at')->nullable()->after('hold_expires_at');
            $table->string('consent_ip_hash', 64)->default('')->after('consent_at');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropIndex('idx_reg_hold_expiry');
            $table->dropColumn(['hold_expires_at', 'consent_at', 'consent_ip_hash']);
        });
    }
};
