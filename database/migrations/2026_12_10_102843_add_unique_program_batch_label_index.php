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
 * bila tidak dirujuk sertifikat — registrations TANPA batch_id, hanya
 * (program_id,batch_label), jadi pendaftaran pada label duplikat secara
 * definisi milik baris terlama dan TIDAK PERNAH dipindah (wave-13).
 * Baris yang dirujuk sertifikat TIDAK dihapus — labelnya diberi sufiks
 * ` (2)`, ` (3)`, ... dan snapshot `certificates.batch_label` diselaraskan.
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

        // P2-8: dedupe + preflight residual SEBELUM DDL, dalam urutan yang
        // aman untuk DDL autocommit MariaDB.
        //
        // Bentuk lama: dedupe di COMMIT lebih dulu, CREATE UNIQUE INDEX di
        // luar transaksi. Bila CREATE UNIQUE INDEX gagal (mis. duplikat baru
        // masuk di antara COMMIT dan ALTER, atau sisa duplikat tak
        // terdedupe), baris yang sudah dihapus/di-rename TIDAK kembali —
        // migrasi gagal dengan data sudah termutasi (TERBUKTI di repro:
        // 1062 setelah dedupe commit).
        //
        // Kenapa tidak semua dalam satu DB::transaction: ALTER TABLE MariaDB
        // melakukan implicit commit SEBELUM DDL dieksekusi, sehingga
        // PDO::commit() setelah Schema::table melempar "There is no active
        // transaction" dan migrasi gagal persis di jalur suksesnya
        // (TERBUKTI di repro). Transaksi tidak bisa menahan DDL MariaDB.
        //
        // Yang benar-benar bisa dijanjikan di MariaDB: (1) preflight throw
        // SEBELUM DDL apa pun — sisa duplikat terdeteksi tanpa mutasi yang
        // tak bisa diulang (dedupe idempoten; rerun = no-op lalu throw lagi);
        // (2) jendela balapan menyusut dari "seluruh ALTER" menjadi nol
        // statement di antara preflight lolos dan ALTER mulai — ALTER itu
        // sendiri mengambil metadata lock yang memblokir INSERT duplikat
        // baru selama indeks dibangun. Di SQLite DDL ikut transaksional,
        // jadi satu transaksi penuh (dedupe+preflight+CREATE) tetap dipakai
        // dan rollback benar-benar memulihkan baris.
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::transaction(function (): void {
                $this->dedupeLabels();
                $this->assertNoDuplicateLabels();

                Schema::table('program_batches', function ($table): void {
                    $table->unique(['program_id', 'label'], self::INDEX);
                });
            });

            return;
        }

        DB::transaction(function (): void {
            $this->dedupeLabels();
        });

        $this->assertNoDuplicateLabels();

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
     * Preflight P2-8: melempar SEBELUM CREATE UNIQUE INDEX bila masih ada
     * duplikat (program_id,label). Tanpa ini, kegagalan 1062 terjadi SETELAH
     * dedupe commit — migrasi gagal dengan data sudah termutasi. Dengan ini,
     * kegagalan terdeteksi lebih dulu dan rerun migrasi aman (dedupe sudah
     * no-op; throw yang sama, tanpa DDL setengah jalan).
     */
    private function assertNoDuplicateLabels(): void
    {
        $residual = DB::table('program_batches')
            ->select('program_id', 'label', DB::raw('COUNT(*) AS c'))
            ->groupBy('program_id', 'label')
            ->having('c', '>', 1)
            ->get();

        if ($residual->isNotEmpty()) {
            throw new RuntimeException(
                'Rollback 102843: masih ada duplikat (program_id,label) setelah dedupe: '
                .$residual->map(fn ($g) => $g->program_id.'|'.$g->label.' x'.$g->c)->implode(', ')
                .'; CREATE UNIQUE INDEX dibatalkan SEBELUM DDL.'
            );
        }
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
                $certificates = $this->tableExists('certificates')
                    ? DB::table('certificates')->where('batch_id', $row->id)->count()
                    : 0;

                if ($certificates === 0) {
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

                // JANGAN pindahkan registrations: tidak ada registrations.batch_id,
                // hanya (program_id,batch_label). Label lama milik baris pertama
                // (terlama); memindahkannya = 100% pendaftar pindah ke duplikat.
                // Registrations tetap pada label baris pertama — tanpa yatim.
                if ($this->tableExists('certificates') && Schema::hasColumn('certificates', 'batch_label')) {
                    DB::table('certificates')->where('batch_id', $row->id)->update(['batch_label' => $newLabel]);
                }
            }
        }
    }

    private function tableExists(string $table): bool
    {
        return Schema::hasTable($table);
    }
};
