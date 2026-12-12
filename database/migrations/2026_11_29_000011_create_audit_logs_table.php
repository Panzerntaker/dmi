<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak audit aksi admin — append-only (tanpa updated_at, tanpa route hapus).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('actor_uid', 64)->nullable()->index();
            $table->string('actor_email', 160)->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('action', 80)->index();
            $table->string('target_type', 40)->nullable();
            $table->string('target_id', 120)->nullable()->index();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('meta')->nullable();
            // W20-P3-MIGRATION-EDIT-DRIFT: useCurrent() DIPERTAHANKAN.
            // Migrasi ini sudah dijalankan di produksi; mengubahnya membuat
            // `migrate:fresh` di verify-mysql berbeda dari skema prod.
            // Jam tetap benar karena setiap penulis mengirim created_at dari
            // PHP (AuditLogger + AuditLog::booted()); default ini tidak pernah
            // terpakai, jadi biarkan definisi aslinya apa adanya.
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
