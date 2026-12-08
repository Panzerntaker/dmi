<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pesan kontak admisi (`Inquiry` di app/Models/Inquiry.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiries', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('full_name', 120);
            $table->string('email', 160);
            $table->string('topic', 100)->default('');
            $table->text('message');
            $table->string('status', 16)->default('new');
            $table->timestamps();

            $table->index(['status', 'created_at'], 'idx_inquiries_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiries');
    }
};
