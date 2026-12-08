<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pendaftaran peserta (`Registration` di app/Models/Registration.php).
 *
 * `status` dan `affiliation` disimpan sebagai string divalidasi Rule::in agar portabel
 * antara MySQL (ENUM native) dan SQLite (tanpa ENUM).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrations', function (Blueprint $table) {
            $table->string('reg_code', 40)->primary();
            $table->string('user_uid', 128)->default('');
            $table->string('program_id', 64);
            $table->string('program_title', 140);
            $table->string('scheme', 16);
            $table->string('batch_label', 100);
            $table->string('batch_place', 100);
            $table->string('full_name', 120);
            $table->string('email', 160);
            $table->string('phone', 20);
            $table->string('affiliation', 32)->default('Umum');
            $table->unsignedInteger('total_price');
            $table->string('status', 16)->default('pending');
            $table->string('admin_note', 500)->default('');
            $table->timestamps();

            $table->index(['status', 'created_at'], 'idx_reg_status');
            $table->index('user_uid', 'idx_reg_user');
            $table->index('program_id', 'idx_reg_program');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registrations');
    }
};
