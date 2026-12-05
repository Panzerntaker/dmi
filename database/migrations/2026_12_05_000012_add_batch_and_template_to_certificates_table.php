<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('certificates') || Schema::hasColumn('certificates', 'batch_label')) {
            return;
        }

        Schema::table('certificates', function (Blueprint $table): void {
            $table->string('batch_label', 100)->nullable()->after('lsp');
            $table->foreignId('batch_id')
                ->nullable()
                ->after('batch_label')
                ->constrained('program_batches')
                ->nullOnDelete();
            $table->string('registration_code', 40)->nullable()->after('batch_id');
            $table->string('template_version', 24)->nullable()->after('registration_code');

            $table->index('batch_id', 'idx_cert_batch_id');
            $table->index('registration_code', 'idx_cert_reg_code');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('certificates') || ! Schema::hasColumn('certificates', 'batch_label')) {
            return;
        }

        Schema::table('certificates', function (Blueprint $table): void {
            $table->dropIndex('idx_cert_batch_id');
            $table->dropIndex('idx_cert_reg_code');
            $table->dropConstrainedForeignId('batch_id');
            $table->dropColumn(['batch_label', 'registration_code', 'template_version']);
        });
    }
};
