<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('no', 8);
            $table->string('name', 140);
            $table->string('short_code', 24);
            $table->string('kind', 120)->default('Kolaborasi Uji Kompetensi');
            $table->string('logo_url', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('sort_order', 'idx_partners_sort');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partners');
    }
};
