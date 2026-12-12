<?php

use App\Models\Registration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Nomor telepon ternormalisasi untuk deduplikasi.
 *
 * Jalur web sudah menolak satu nomor memegang beberapa kursi pada program yang
 * sama, sedangkan jalur API belum — akibatnya satu nomor bisa menempati kursi
 * di beberapa kohort. Kolom ini menyimpan bentuk kanonik (digit saja, awalan
 * 62 -> 0) supaya perbandingan tidak bisa dikalahkan variasi format.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guard hasColumn/hasIndex (P2-7): ADD COLUMN MariaDB autocommit —
        // gagal di tengah chunk = migrasi belum tercatat dan rerun tanpa guard
        // melempar 1060 Duplicate column sebelum backfill sempat lanjut.
        // Backfill di bawah idempoten (dihitung ulang dari phone), aman diulang.
        if (Schema::hasTable('registrations') && ! Schema::hasColumn('registrations', 'phone_norm')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->string('phone_norm', 20)->default('')->after('phone');
            });
        }

        DB::table('registrations')
            ->select(['reg_code', 'phone'])
            ->orderBy('reg_code')
            ->chunk(200, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('registrations')
                        ->where('reg_code', $row->reg_code)
                        ->update(['phone_norm' => Registration::normalizePhone((string) $row->phone)]);
                }
            });

        if (Schema::hasTable('registrations') && ! Schema::hasIndex('registrations', 'idx_reg_phone_norm')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->index(['program_id', 'phone_norm'], 'idx_reg_phone_norm');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('registrations', 'idx_reg_phone_norm')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->dropIndex('idx_reg_phone_norm');
            });
        }

        if (Schema::hasColumn('registrations', 'phone_norm')) {
            Schema::table('registrations', function (Blueprint $table): void {
                $table->dropColumn('phone_norm');
            });
        }
    }
};
