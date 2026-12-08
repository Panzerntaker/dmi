<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Program sertifikasi & pelatihan (`Program` di app/Models/Program.php).
 *
 * Kolom DOMAIN memakai snake_case di DB lalu dipetakan ke camelCase oleh App\Http\Resources\ProgramResource.
 * Kolom JSON (req/units/curriculum) disimpan sebagai TEXT berisi JSON agar identik di MySQL, MariaDB, dan SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('programs', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('reg_code', 6);
            $table->string('title', 140);
            $table->string('scheme', 16);
            $table->string('scheme_label', 120);
            $table->string('scheme_code', 200);
            $table->string('cat', 16);
            $table->string('cat_label', 80);
            $table->unsignedInteger('price');
            $table->unsignedInteger('fee_uji')->default(0);
            $table->unsignedInteger('fee_latih')->default(0);
            $table->unsignedSmallInteger('jp');
            $table->string('unit_group', 40)->default('');
            $table->text('audience');
            $table->text('outcome');
            $table->string('delivery', 400);
            $table->longText('requirements_json');
            $table->longText('units_json');
            $table->longText('curriculum_json');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['cat', 'scheme', 'active'], 'idx_programs_cat_scheme');
        });

        Schema::create('program_batches', function (Blueprint $table) {
            $table->id();
            $table->string('program_id', 64);
            $table->string('label', 100);
            $table->string('mode', 120);
            $table->string('place', 120);
            $table->unsignedSmallInteger('seats')->default(15);
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('program_id')->references('id')->on('programs')->cascadeOnDelete();
            $table->index(['program_id', 'sort_order'], 'idx_batches_program');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_batches');
        Schema::dropIfExists('programs');
    }
};
