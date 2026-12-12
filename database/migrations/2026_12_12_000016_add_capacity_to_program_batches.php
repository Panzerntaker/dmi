<?php

use App\Models\Registration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Kapasitas asli batch, terpisah dari `seats` (sisa kursi).
 *
 * Sebelumnya hanya ada `seats` yang berarti sisa kursi. Setiap rilis/batal
 * menambah/mengurangi angka itu, dan ketika sebuah pelepasan terjadi tanpa
 * klaim yang sepadan (mis. baris uji yang dibuat saat kode server belum sinkron),
 * `seats` bisa melebihi kapasitas asli — batch terlihat punya lebih banyak
 * kursi daripada yang pernah ada. Dengan `capacity`, pelepasan kursi tidak
 * bisa melewati batas asli.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guard hasColumn (P2-9): rerun setelah kegagalan parsial tanpa guard
        // melempar 1060 Duplicate column 'capacity' (ADD COLUMN autocommit).
        // Backfill di bawah idempoten dan hanya menulis capacity.
        if (Schema::hasTable('program_batches') && ! Schema::hasColumn('program_batches', 'capacity')) {
            Schema::table('program_batches', function (Blueprint $table): void {
                $table->unsignedInteger('capacity')->default(0)->after('seats');
            });
        }

        // P2-9 (SEMANTIC): kapasitas dihitung dari state DB (seats + aktif),
        // BUKAN dari seed JSON di disk. Versi lama membaca
        // database/seed-data/seed-programs.json saat migrasi jalan, sehingga
        // hasil backfill bergantung isi repo (bukan DB): batch yang seats-nya
        // sudah diubah admin dilompatkan ke max(seed, live) dan seats ditulis
        // ulang capacity-active (mis. seats=3 aktif=2 seed=11 -> seats=9).
        // seats adalah sisa kursi live per definisi (SeatQuotaService) dan
        // TIDAK disentuh di sini; capacity = seats + active menjamin
        // invariant seats <= capacity tanpa mengarang kursi baru.
        if (! Schema::hasTable('program_batches')) {
            return;
        }

        $rows = DB::table('program_batches')->select(['id', 'program_id', 'label', 'seats'])->get();

        foreach ($rows as $row) {
            $active = Schema::hasTable('registrations')
                ? DB::table('registrations')
                    ->where('program_id', $row->program_id)
                    ->where('batch_label', $row->label)
                    ->whereIn('status', Registration::HOLDING_STATUSES)
                    ->count()
                : 0;

            $capacity = max(0, (int) $row->seats + $active);

            DB::table('program_batches')->where('id', $row->id)->update([
                'capacity' => $capacity,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('program_batches', 'capacity')) {
            Schema::table('program_batches', function (Blueprint $table): void {
                $table->dropColumn('capacity');
            });
        }
    }
};
