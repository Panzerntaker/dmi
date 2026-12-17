<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wave-13: perbaikan dedupe 102843 lama. Versi lama memindahkan 100%
 * registrations dari batch terlama ke duplikat ber-sufiks ' (2)'.
 * Repair: registrations pada batch ber-sufiks TANPA sertifikat dikembalikan
 * ke label dasar; batch ber-sufiks yang MEMEGANG sertifikat dibiarkan dan
 * dicatat di log untuk review manual (atribusi ambiguous).
 * PRASYARAT: jalankan query preflight di bawah dan review daftarnya manual
 * sebelum deploy — label ' (2)' buatan admin yang sah akan ikut cocok.
 *   SELECT id, program_id, label FROM program_batches
 *   WHERE label REGEXP ' \\([0-9]+\\)$';
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('program_batches') || ! Schema::hasTable('registrations')) {
            return;
        }

        DB::transaction(function (): void {
            $batches = DB::table('program_batches')->get(['id', 'program_id', 'label', 'capacity', 'seats']);

            foreach ($batches as $row) {
                if (! preg_match('/^(.*) \((\d+)\)$/u', (string) $row->label, $m)) {
                    continue;
                }

                $base = $m[1];
                $kept = DB::table('program_batches')
                    ->where('program_id', $row->program_id)->where('label', $base)->first();
                if ($kept === null) {
                    continue;
                }

                $certs = Schema::hasColumn('certificates', 'batch_id')
                    ? DB::table('certificates')->where('batch_id', $row->id)->count() : 0;
                if ($certs > 0) {
                    logger()->warning('wave13-000019: suffixed batch holds certificates, left for manual review', [
                        'batch_id' => $row->id, 'label' => $row->label, 'certificates' => $certs,
                    ]);
                    continue;
                }

                DB::table('registrations')
                    ->where('program_id', $row->program_id)->where('batch_label', $row->label)
                    ->update(['batch_label' => $base]);

                // Gabung kapasitas DAN sisa kursi ke batch terlama agar tidak
                // hilang saat batch ber-sufiks dihapus (dulu hanya capacity).
                $keptRow = DB::table('program_batches')->where('id', $kept->id)->first(['capacity', 'seats']);
                $mergedSeats = (int) $keptRow->seats + (int) $row->seats;
                $mergedCapacity = (int) $keptRow->capacity + (int) $row->capacity;
                if (Schema::hasColumn('program_batches', 'capacity')) {
                    $mergedCapacity = max($mergedCapacity, $mergedSeats);
                }
                $update = [];
                if (Schema::hasColumn('program_batches', 'capacity')) {
                    $update['capacity'] = $mergedCapacity;
                }
                if (Schema::hasColumn('program_batches', 'seats')) {
                    $update['seats'] = $mergedSeats;
                }
                if ($update !== []) {
                    DB::table('program_batches')->where('id', $kept->id)->update($update);
                }
                DB::table('program_batches')->where('id', $row->id)->delete();
            }
        });
    }

    public function down(): void
    {
        // Sengaja kosong: repair data tidak reversible secara aman (pola 000017).
    }
};
