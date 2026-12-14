<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Siklus hidup akun peserta: penonaktifan teraudit (`disabled_at`) oleh admin.
 * Penghapusan/anonimisasi UU PDP tidak butuh soft-delete karena data pendaftaran
 * historis tetap disimpan secara teranonimisasi demi arsip sertifikasi BNSP/LSP.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'disabled_at')) {
                $table->timestamp('disabled_at')->nullable()->after('email_verified_at');
                $table->index('disabled_at', 'idx_users_disabled');
            }
            if (! Schema::hasColumn('users', 'disabled_reason')) {
                $table->string('disabled_reason', 255)->default('')->after('disabled_at');
            }
            if (! Schema::hasColumn('users', 'disabled_by_uid')) {
                $table->string('disabled_by_uid', 128)->nullable()->after('disabled_reason');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasIndex('users', 'idx_users_disabled')) {
                $table->dropIndex('idx_users_disabled');
            }
            if (Schema::hasColumn('users', 'disabled_at')) {
                $table->dropColumn('disabled_at');
            }
            if (Schema::hasColumn('users', 'disabled_reason')) {
                $table->dropColumn('disabled_reason');
            }
            if (Schema::hasColumn('users', 'disabled_by_uid')) {
                $table->dropColumn('disabled_by_uid');
            }
        });
    }
};
