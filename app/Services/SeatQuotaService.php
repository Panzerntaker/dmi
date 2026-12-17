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
     * Seluruh batch satu program dalam urutan tampil (indeks = batchIndex).
     *
     * @return \Illuminate\Support\Collection<int, ProgramBatch>
     */
    public function batchesFor(string $programId): \Illuminate\Support\Collection
    {
        return ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Pilih batch yang diminta; fallback ke batch pertama, lalu ke placeholder bila program belum punya batch.
     */
    public function resolveBatch(string $programId, int $batchIndex): ?ProgramBatch
    {
        $batches = $this->batchesFor($programId);

        // Program tanpa batch memakai placeholder "Jadwal Menyusul".
        if ($batches->isEmpty()) {
            return null;
        }

        $batch = $batches->get($batchIndex);

        // Dulu indeks di luar rentang diam-diam jatuh ke batch PERTAMA —
        // pendaftar masuk kohort yang tidak dipilihnya. RegistrationIntakeService
        // sudah memvalidasi lebih dulu, tetapi fallback senyap di lapisan kuota
        // ini akan mengulang bug yang sama untuk pemanggil baru.
        if ($batch === null) {
            throw ValidationException::withMessages([
                'batchIndex' => 'Jadwal yang dipilih tidak tersedia. Program ini memiliki '.$batches->count()
                    .' jadwal (indeks 0 sampai '.($batches->count() - 1).').',
            ]);
        }

        return $batch;
    }

    /**
     * Versi resolveBatch untuk intake: baca batch dengan locking read (bukan
     * consistent read) agar tidak menciptakan snapshot REPEATABLE READ sebelum
     * baris program/user dikunci. Semua batch program dikunci deterministik.
     */
    public function resolveBatchForUpdate(string $programId, int $batchIndex): ?ProgramBatch
    {
        $batches = ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($batches->isEmpty()) {
            return null;
        }

        $batch = $batches->get($batchIndex);
        if ($batch === null) {
            throw ValidationException::withMessages([
                'batchIndex' => 'Jadwal yang dipilih tidak tersedia. Program ini memiliki '.$batches->count()
                    .' jadwal (indeks 0 sampai '.($batches->count() - 1).').',
            ]);
        }

        return $batch;
    }

    /**
     * Kunci baris batch untuk menserialisasi cek+insert intake (OPFOR102-01).
     *
     * WAJIB dipanggil di dalam DB::transaction() milik pemanggil, SEBELUM cek
     * aplikasi (duplikat email/phone, batas hold per IP) dan sebelum klaim
     * kursi. lockForUpdate di dalam transaksi pemanggil membuat transaksi
     * pendaftaran bersamaan mengantre pada baris batch yang sama, sehingga
     * cek count-then-act mereka membaca baris yang sudah ter-commit — bukan
     * snapshot REPEATABLE READ pra-commit yang sama. Re-lock di claimSeat()
     * dalam transaksi yang sama adalah no-op (lock sudah dipegang). Batch
     * null tidak punya baris untuk dikunci.
     */
    public function lockBatchRow(?ProgramBatch $batch): void
    {
        if ($batch === null) {
            return;
        }

        ProgramBatch::query()->whereKey($batch->getKey())->lockForUpdate()->first();
    }

    /**
     * MARIA-P1-5: kunci baris batch berdasarkan label, untuk jalur yang
     * semula registrasi->batch (admin update, cancel peserta, expire).
     * Urutan kanonik SEMUA jalur tulis kursi = batch dulu, registrasi
     * kemudian — sama persis dengan intake (lockBatchRow). Tanpa ini
     * intake (batch->insert registrasi) vs admin (registrasi->batch)
     * bisa deadlock 1213 di InnoDB.
     *
     * WAJIB di dalam transaksi pemanggil, sebelum lockForUpdate registrasi.
     */
    public function lockBatchByLabel(string $programId, string $batchLabel): void
    {
        if ($batchLabel === '') {
            return;
        }
        ProgramBatch::query()
            ->where('program_id', $programId)
            ->where('label', $batchLabel)
            ->lockForUpdate()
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
     * Masa tenggang hold kursi (menit) sebelum dikembalikan otomatis.
     *
     * Pendaftar anonim memegang kursi selama ini. Tanpa batas, email palsu
     * cukup sekali POST untuk menghabiskan kuota batch secara permanen.
     */
    public function holdMinutes(): int
    {
        return max(5, (int) config('dmi.registration_hold_minutes', 60));
    }

    public function holdExpiryFromNow(): \Illuminate\Support\Carbon
    {
        return now()->addMinutes($this->holdMinutes());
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

        // Jangan pernah melewati kapasitas asli. Tanpa batas ini, pelepasan
        // yang tidak berpasangan dengan klaim membuat batch "menciptakan"
        // kursi baru (pernah terjadi: 22 -> 25).
        // wave-18 L2 (disaring): capacity 0 = "tidak ditetapkan"
        // (default migrasi 000016), bukan kuota nol. Plafon keras
        // seats < capacity hanya bila capacity > 0 ditetapkan;
        // batch legacy tanpa capacity tetap melepas kursi.
        if ((int) $batch->capacity > 0) {
            DB::table('program_batches')
                ->where('id', $batch->getKey())
                ->where('capacity', '>', 0)
                ->whereRaw('seats < capacity')
                ->update(['seats' => DB::raw('seats + 1'), 'updated_at' => now()]);
        } else {
            DB::table('program_batches')
                ->where('id', $batch->getKey())
                ->update(['seats' => DB::raw('seats + 1'), 'updated_at' => now()]);
        }

        Program::flushPublicCache($programId);
    }

    /**
     * Sinkronkan kuota kursi ketika status pendaftaran berubah.
     * WAJIB dipanggil di dalam DB::transaction().
     *
     * Pelepasan kursi hanya terjadi bila status SEBELUMNYA memang memegang
     * kursi (pending/confirmed/paid). Sebelumnya aturannya "previous != cancelled"
     * sehingga transisi expired -> cancelled melepas kursi untuk kedua kalinya:
     * scheduler sudah mengembalikan kursi saat menandai expired, lalu pembatalan
     * menambah satu kursi hantu (TEMUAN: CANCEL-EXPIRED-DOUBLE-RELEASE).
     */
    public function syncForStatusTransition(
        string $programId,
        string $batchLabel,
        string $previousStatus,
        string $newStatus,
    ): void {
        $heldBefore = in_array($previousStatus, Registration::HOLDING_STATUSES, true);
        $heldAfter = in_array($newStatus, Registration::HOLDING_STATUSES, true);

        if ($heldBefore && ! $heldAfter) {
            $this->releaseSeats($programId, $batchLabel);
        } elseif (! $heldBefore && $heldAfter) {
            $batch = ProgramBatch::query()
                ->where('program_id', $programId)
                ->where('label', $batchLabel)
                ->first();

            // W27-C-01: transisi masuk HOLDING tanpa batch = drift diam-diam
            // (baris holding tanpa kursi terpotong, seats+held != capacity).
            // Batch kosong (label '') memang sah untuk program placeholder
            // "Jadwal Menyusul" — hanya label terisi yang wajib ketemu.
            $isPlaceholder = trim($batchLabel) === '' || trim($batchLabel) === 'Jadwal Menyusul';
            if ($batch === null && ! $isPlaceholder) {
                throw ValidationException::withMessages([
                    'status' => 'Jadwal batch tidak ditemukan untuk pendaftaran ini. Perbarui jadwal terlebih dahulu.',
                ]);
            }

            $this->claimSeat($batch);
        }
    }
}
