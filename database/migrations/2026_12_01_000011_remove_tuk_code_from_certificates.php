<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('certificates')) {
            return;
        }

        DB::table('certificates')
            ->where('tuk', 'like', 'TUK-2121-067%')
            ->update(['tuk' => 'PT Dharma Masagi Indonesia']);
    }

    public function down(): void
    {
        // Tidak mengembalikan kode TUK lama sesuai arahan LSP.
    }
};
