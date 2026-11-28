<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel `admins` = allowlist akses Panel Admin (kontrak `/api/admins`).
 *
 * `uid` menunjuk ke `users.uid`. Baris di sini memberi hak istimewa admin;
 * menghapus baris mencabut hak tersebut (user tetap ada sebagai member).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 128)->unique();
            $table->string('email', 160)->unique();
            $table->string('label', 120)->default('');
            $table->string('added_by', 160)->default('');
            $table->timestamps();

            $table->index('email', 'idx_admins_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admins');
    }
};
