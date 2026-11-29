<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('program_batches') && ! Schema::hasColumn('program_batches', 'start_date')) {
            Schema::table('program_batches', function (Blueprint $table): void {
                $table->string('start_date', 10)->nullable()->after('label');
                $table->string('end_date', 10)->nullable()->after('start_date');
            });
        }

        if (Schema::hasTable('registrations') && ! Schema::hasColumn('registrations', 'batch_start_date')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->string('batch_start_date', 10)->nullable()->after('batch_place');
                $table->string('batch_end_date', 10)->nullable()->after('batch_start_date');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('registrations') && Schema::hasColumn('registrations', 'batch_start_date')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->dropColumn(['batch_start_date', 'batch_end_date']);
            });
        }

        if (Schema::hasTable('program_batches') && Schema::hasColumn('program_batches', 'start_date')) {
            Schema::table('program_batches', function (Blueprint $table): void {
                $table->dropColumn(['start_date', 'end_date']);
            });
        }
    }
};
