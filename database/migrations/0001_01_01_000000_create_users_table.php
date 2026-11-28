<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users + auth plumbing.
 *
 * Portabel untuk MySQL 8.0 / MariaDB 10.6+ / SQLite:
 * - Tidak memakai ENUM native (dipakai string + validasi aplikasi) karena SQLite tidak mendukung ENUM.
 * - Kolom `uid` adalah identitas publik yang dipakai frontend (`AuthUser.uid`), terpisah dari PK auto-increment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 128)->unique();
            $table->string('display_name', 120);
            $table->string('email', 160)->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role', 16)->default('member');
            $table->string('photo_url', 500)->default('');
            $table->rememberToken();
            $table->timestamps();

            $table->index('role', 'idx_users_role');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email', 160)->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
