<?php

namespace App\Services;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alokasi kuota kursi batch secara atomik.
 *
 * Rantai pengamanan:
 * 1. `lockForUpdate()` (row lock) di dalam transaksi memaksa pendaftar bersamaan mengantre.
 * 2. Dekrementasi memakai klausa bersyarat `seats > 0` sehingga tidak bisa negatif.
 * 3. Bila 0 baris terpengaruh -> lempar ValidationException (HTTP 422) dan transaksi di-rollback.
 */
class SeatQuotaService
{
    /**
     * Pilih batch yang diminta; fallback ke batch pertama, lalu ke placeholder bila program belum punya batch.
     */
    public function resolveBatch(string $programId, int $batchIndex): ?ProgramBatch
    {
        return ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->get($batchIndex)
            ?? ProgramBatch::query()
                ->where('program_id', $programId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();
    }

    /**
     * Klaim satu kursi. WAJIB dipanggil di dalam DB::transaction() milik pemanggil.
     */
    public function claimSeat(?ProgramBatch $batch): void
    {
        if ($batch === null) {
            return;
        }

        $locked = ProgramBatch::query()->whereKey($batch->getKey())->lockForUpdate()->first();

        if ($locked === null || (int) $locked->seats <= 0) {
            throw ValidationException::withMessages([
                'batchIndex' => 'Kuota kursi untuk jadwal yang dipilih sudah habis. Silakan pilih jadwal lain.',
            ]);
        }

        $affected = DB::table('program_batches')
            ->where('id', $locked->getKey())
            ->where('seats', '>', 0)
            ->update(['seats' => DB::raw('seats - 1'), 'updated_at' => now()]);

        if ($affected === 0) {
            throw ValidationException::withMessages([
                'batchIndex' => 'Kuota kursi untuk jadwal yang dipilih sudah habis. Silakan pilih jadwal lain.',
            ]);
        }

        Program::flushPublicCache($locked->program_id);
    }

    /**
     * Kembalikan kursi saat pendaftaran dibatalkan.
     */
    public function releaseSeats(string $programId, string $batchLabel): void
    {
        if ($batchLabel === '') {
            return;
        }

        // lockForUpdate() menyamakan disiplin penguncian dengan claimSeat():
        // pembatalan dan pendaftaran bersamaan tidak boleh saling menimpa
        // hitungan kuota (read-modify-write tanpa lock = lost update).
        $batch = ProgramBatch::query()
            ->where('program_id', $programId)
            ->where('label', $batchLabel)
            ->lockForUpdate()
            ->first();

        if ($batch === null) {
            return;
        }

        DB::table('program_batches')
            ->where('id', $batch->getKey())
            ->update(['seats' => DB::raw('seats + 1'), 'updated_at' => now()]);

        Program::flushPublicCache($programId);
    }

    /**
     * Sinkronkan kuota kursi ketika status pendaftaran berubah ke/dari cancelled.
     * WAJIB dipanggil di dalam DB::transaction().
     */
    public function syncForStatusTransition(
        string $programId,
        string $batchLabel,
        string $previousStatus,
        string $newStatus,
    ): void {
        if ($previousStatus !== Registration::STATUS_CANCELLED
            && $newStatus === Registration::STATUS_CANCELLED) {
            $this->releaseSeats($programId, $batchLabel);
        } elseif ($previousStatus === Registration::STATUS_CANCELLED
            && $newStatus !== Registration::STATUS_CANCELLED) {
            $batch = ProgramBatch::query()
                ->where('program_id', $programId)
                ->where('label', $batchLabel)
                ->first();
            $this->claimSeat($batch);
        }
    }
}
