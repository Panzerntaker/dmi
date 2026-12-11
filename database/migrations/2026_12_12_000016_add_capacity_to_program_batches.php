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
        Schema::table('program_batches', function (Blueprint $table): void {
            $table->unsignedInteger('capacity')->default(0)->after('seats');
        });

        // Kapasitas asli dibaca dari seed (label -> seats awal). Batch buatan
        // admin (tidak ada di seed) memakai seats + pendaftaran aktif.
        $capacities = [];
        $path = database_path('seed-data/seed-programs.json');

        if (is_file($path)) {
            $programs = json_decode((string) file_get_contents($path), true) ?: [];

            foreach ($programs as $program) {
                foreach ($program['batches'] ?? [] as $batch) {
                    $capacities[$program['id'].'|'.($batch['label'] ?? '')] = (int) ($batch['seats'] ?? 0);
                }
            }
        }

        $rows = DB::table('program_batches')->select(['id', 'program_id', 'label', 'seats'])->get();

        foreach ($rows as $row) {
            $active = DB::table('registrations')
                ->where('program_id', $row->program_id)
                ->where('batch_label', $row->label)
                ->whereIn('status', Registration::HOLDING_STATUSES)
                ->count();

            $capacity = $capacities[$row->program_id.'|'.$row->label] ?? ((int) $row->seats + $active);
            $live = (int) $row->seats + $active;
            $seed = $capacities[$row->program_id.'|'.$row->label] ?? null;
            // max(): backfill tidak boleh menyusutkan kapasitas yang sudah
            // dinaikkan admin (seats+active > seed). seats tidak pernah turun.
            $capacity = $seed !== null ? max($seed, $live) : $live;

            DB::table('program_batches')->where('id', $row->id)->update([
                'capacity' => max(0, $capacity),
                'seats' => max(0, $capacity - $active),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('program_batches', function (Blueprint $table): void {
            $table->dropColumn('capacity');
        });
    }
};
