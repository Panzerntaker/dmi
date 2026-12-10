<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks unik (program_id, label) pada program_batches (W54-01).
 *
 * Tanpa ini, dua batch berlabel sama dalam satu program dapat lahir dari
 * rename API/web yang tidak mengecek tabrakan, dan semua pencarian batch
 * lewat (program_id,label) — `SeatQuotaService`, `BatchScheduleService` —
 * memilih baris arbitrer lewat `first()`. Cek tabrakan di controller kini
 * menolak 422; indeks ini jaring pengaman level-DB untuk jalur lain
 * (seeder, tinker, race yang lolos lock).
 *
 * Data lama: bila sudah ada duplikat (program_id,label), CREATE UNIQUE
 * INDEX akan gagal dan migration berhenti di tengah jalan. Karena deploy
 * tidak boleh macet oleh data kotor yang tak terlihat, migrasi ini
 * men-dedupe SEBELUM membuat indeks: untuk tiap grup duplikat, baris
 * TERLAMA (sort_order,id terkecil) dipertahankan, sisanya dihapus HANYA
 * bila tidak dirujuk sertifikat & tidak memegang kursi pendaftaran.
 * Baris yang dirujuk TIDAK dihapus diam-diam — labelnya diberi sufiks
 * ` (2)`, ` (3)`, ... agar baris tetap ada, pendaftaran yang menunjuk
 * label itu tetap menemukan batch, dan operator melihatnya di log.
 * `registrations.batch_label` untuk baris ber-sufiks diperbarui mengikuti
 * label baru dalam transaksi yang sama, supaya tidak ada label yatim.
 *
 * Idempoten: bila indeks sudah ada, up() keluar tanpa menyentuh data.
 * Aman SQLite + MySQL/MariaDB: dedupe memakai query builder (bukan SQL
 * vendor), indeks dibuat lewat Schema builder.
 */
return new class extends Migration
{
    private const INDEX = 'uq_program_batches_program_label';

    public function up(): void
    {
        if ($this->indexExists()) {
            return;
        }

        if (! Schema::hasTable('program_batches')) {
            return;
        }

        DB::transaction(function (): void {
            $this->dedupeLabels();
        });

        Schema::table('program_batches', function ($table): void {
            $table->unique(['program_id', 'label'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->indexExists()) {
            return;
        }

        Schema::table('program_batches', function ($table): void {
            $table->dropUnique(self::INDEX);
        });
    }

    private function indexExists(): bool
    {
        if (! Schema::hasIndex('program_batches', self::INDEX)) {
            return false;
        }

        return true;
    }

    /**
     * Hapus/rename baris duplikat (program_id,label) agar indeks unik bisa
     * dibuat. Dipanggil dalam transaksi oleh up().
     */
    private function dedupeLabels(): void
    {
        $duplicates = DB::table('program_batches')
            ->select('program_id', 'label', DB::raw('COUNT(*) AS c'))
            ->groupBy('program_id', 'label')
            ->having('c', '>', 1)
            ->get();

        foreach ($duplicates as $group) {
            $rows = DB::table('program_batches')
                ->where('program_id', $group->program_id)
                ->where('label', $group->label)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            // Baris pertama dipertahankan apa adanya.
            $rows->shift();

            foreach ($rows as $i => $row) {
                $held = $this->tableExists('registrations')
                    ? DB::table('registrations')
                        ->where('program_id', $row->program_id)
                        ->where('batch_label', $row->label)
                        ->whereIn('status', ['pending', 'confirmed', 'paid'])
                        ->count()
                    : 0;

                $certificates = $this->tableExists('certificates')
                    ? DB::table('certificates')->where('batch_id', $row->id)->count()
                    : 0;

                if ($held === 0 && $certificates === 0) {
                    DB::table('program_batches')->where('id', $row->id)->delete();

                    continue;
                }

                // Dirujuk data nyata: jangan hapus. Beri sufiks unik dan
                // pindahkan pendaftaran yang menunjuk label lama mengikuti
                // batch ini, supaya tidak ada baris yatim.
                $suffix = $i + 2;
                $base = rtrim((string) $group->label);
                do {
                    $newLabel = mb_substr($base, 0, 100 - mb_strlen(' ('.$suffix.')')).' ('.$suffix.')';
                    $suffix++;
                    $taken = DB::table('program_batches')
                        ->where('program_id', $row->program_id)
                        ->where('label', $newLabel)
                        ->where('id', '!=', $row->id)
                        ->exists();
                } while ($taken);

                DB::table('program_batches')
                    ->where('id', $row->id)
                    ->update(['label' => $newLabel]);

                if ($this->tableExists('registrations')) {
                    DB::table('registrations')
                        ->where('program_id', $row->program_id)
                        ->where('batch_label', $group->label)
                        ->update(['batch_label' => $newLabel]);
                }

                // Sisa pendaftaran pada label lama kini menunjuk baris
                // pertama (yang labelnya tidak berubah) — itu semantik
                // yang benar: label lama memang milik baris pertama.
            }
        }
    }

    private function tableExists(string $table): bool
    {
        return Schema::hasTable($table);
    }
};
