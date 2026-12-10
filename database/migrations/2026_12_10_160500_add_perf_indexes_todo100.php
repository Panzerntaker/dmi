<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TODO100 #69 (N7): indeks untuk query katalog/admin yang berulang.
 * Non-destruktif; abaikan bila kolom sudah terindeks di instalasi lain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table): void {
            if (! $this->hasIndex('programs', 'idx_programs_title')) {
                $table->index('title', 'idx_programs_title');
            }
        });
        Schema::table('certificates', function (Blueprint $table): void {
            if (! $this->hasIndex('certificates', 'idx_certificates_issued')) {
                $table->index('issued', 'idx_certificates_issued');
            }
            if (! $this->hasIndex('certificates', 'idx_certificates_assessor')) {
                $table->index('assessor', 'idx_certificates_assessor');
            }
        });
    }

    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table): void {
            $table->dropIndex('idx_programs_title');
        });
        Schema::table('certificates', function (Blueprint $table): void {
            $table->dropIndex('idx_certificates_issued');
            $table->dropIndex('idx_certificates_assessor');
        });
    }

    private function hasIndex(string $tableName, string $indexName): bool
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if (($index['name'] ?? null) === $indexName) {
                return true;
            }
        }
        return false;
    }
};
