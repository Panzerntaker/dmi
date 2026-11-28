<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registry sertifikat terbit (`Certificate` pada src/types/domain.ts).
 * `issued` = tanggal ISO YYYY-MM-DD; label tanggal Indonesia dihitung di server (CertificateIssuer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificates', function (Blueprint $table) {
            $table->string('cert_id', 32)->primary();
            $table->string('holder', 120);
            $table->string('scheme', 140);
            $table->string('unit_group', 40);
            $table->date('issued');
            $table->string('issued_label', 60);
            $table->string('valid_label', 60);
            $table->string('assessor', 120);
            $table->string('reg_bnsp', 60);
            $table->string('tuk', 140)->default('TUK-2121-067 - PT Dharma Masagi Indonesia');
            $table->string('lsp', 140)->default('LSP Media Informatika (BNSP-LSP-2121-ID)');
            $table->string('status', 16)->default('active');
            $table->string('issued_by_uid', 128);
            $table->timestamps();

            $table->index('status', 'idx_cert_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificates');
    }
};
