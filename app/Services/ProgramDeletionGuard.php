<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Support\DbRetry;
use Illuminate\Support\Facades\DB;

/**
 * Penjaga penghapusan program.
 *
 * `registrations.program_id` TIDAK punya foreign key (hanya index), sedangkan
 * `program_batches.program_id` memakai cascadeOnDelete dan
 * `certificates.batch_id` memakai nullOnDelete. Tanpa penjaga, menghapus satu
 * program:
 *   - meninggalkan baris pendaftaran yatim (tidak bisa dibuka dari panel,
 *     tetapi tetap muncul di ekspor CSV dan tetap memakan kuota email unik),
 *   - memutus batch dari sertifikat yang sudah terbit (batch_id -> NULL),
 *   - menghapus batch yang masih dipegang pendaftaran aktif.
 *
 * Karena itu penghapusan hanya diizinkan bila program benar-benar kosong:
 * tidak ada pendaftaran (status APA PUN — pending/confirmed/paid/expired/
 * cancelled) dan tidak ada sertifikat yang menunjuk batch program itu.
 * Sertifikat tanpa batch_id (NULL) tidak dihitung — ia tidak lagi merujuk
 * apa pun.
 *
 * TODO100 #37 (OPFOR121): penjaga lama hanya menghitung HOLDING, sehingga
 * program dengan registrasi expired/cancelled saja terhapus dan baris-baris
 * itu menjadi yatim (program_id tanpa FK). Semua status kini memblokir.
 *
 * Dipakai bersama oleh jalur API (DELETE /api/programs/{id}) dan jalur web
 * (/admin/program/{id}) supaya keduanya menolak pada kondisi yang sama.
 */
class ProgramDeletionGuard
{
    /**
     * @return array{registrations: int, certificates: int}
     */
    public function blockers(Program $program): array
    {
        $registrations = Registration::query()
            ->where('program_id', $program->id)
            ->count();

        $batchIds = ProgramBatch::query()
            ->where('program_id', $program->id)
            ->pluck('id')
            ->all();

        $certificates = $batchIds === []
            ? 0
            : Certificate::query()->whereIn('batch_id', $batchIds)->count();

        return [
            'registrations' => $registrations,
            'certificates' => $certificates,
        ];
    }

    public function canDelete(Program $program): bool
    {
        $blockers = $this->blockers($program);

        return $blockers['registrations'] === 0 && $blockers['certificates'] === 0;
    }

    /**
     * Hapus program beserta batch-nya. Pemanggil WAJIB memeriksa canDelete()
     * lebih dulu; method ini tidak memeriksa ulang supaya pemeriksaan dan
     * penghapusan bisa berada dalam satu transaksi.
     */
    public function delete(Program $program): void
    {
        DbRetry::run(fn () => DB::transaction(function () use ($program): void {
            // wave-13 TOCTOU: periksa ulang di dalam transaksi dengan lock.
            // canDelete() pemanggil bisa basi (registrasi masuk di antaranya).
            // W33-BE-02: kunci batch program DULU (urut id), baru program —
            // urutan kanonik batch→program yang sama dengan intake, supaya
            // intake yang memegang batch tidak menunggu program yang kita
            // pegang sambil kita menunggu batch-nya (siklus AB-BA).
            ProgramBatch::query()
                ->where('program_id', $program->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $locked = Program::query()->whereKey($program->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            if (! $this->canDelete($locked)) {
                throw new \RuntimeException('Program tidak dapat dihapus: data terkait muncul bersamaan.');
            }
            // Batch dihapus eksplisit: cascadeOnDelete SQLite hanya aktif bila
            // PRAGMA foreign_keys=ON, dan kita tidak mau bergantung pada itu.
            $locked->batches()->delete();
            $locked->delete();
        }));

        Program::flushPublicCache($program->id);
    }
}
