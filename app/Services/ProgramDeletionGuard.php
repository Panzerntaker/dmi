<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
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
 * tidak ada pendaftaran berstatus memegang kursi (pending/confirmed/paid) dan
 * tidak ada sertifikat yang menunjuk batch program itu. Sertifikat tanpa
 * batch_id (NULL) tidak dihitung — ia tidak lagi merujuk apa pun.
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
        $holdingRegistrations = Registration::query()
            ->where('program_id', $program->id)
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->count();

        $batchIds = ProgramBatch::query()
            ->where('program_id', $program->id)
            ->pluck('id')
            ->all();

        $certificates = $batchIds === []
            ? 0
            : Certificate::query()->whereIn('batch_id', $batchIds)->count();

        return [
            'registrations' => $holdingRegistrations,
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
        DB::transaction(function () use ($program): void {
            // Batch dihapus eksplisit: cascadeOnDelete SQLite hanya aktif bila
            // PRAGMA foreign_keys=ON, dan kita tidak mau bergantung pada itu.
            $program->batches()->delete();
            $program->delete();
        });

        Program::flushPublicCache($program->id);
    }
}
