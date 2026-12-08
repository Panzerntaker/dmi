<?php

namespace App\Services;

use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use App\Support\DbRetry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya jalur pembuatan pendaftaran.
 *
 * Sebelumnya logika ini hidup dua kali — `Web\RegistrationController::store()`
 * dan `Api\RegistrationController::store()` — dengan 61 blok 6-baris identik.
 * Akibatnya setiap aturan harus ditambal di dua tempat, dan perbaikan yang
 * hanya masuk ke satu jalur membuat web dan API berperilaku berbeda.
 *
 * Transport (redirect HTML vs JSON) tetap urusan controller; di sini hanya
 * aturan domain: program aktif, duplikat email, batas hold per IP, klaim kursi,
 * kode registrasi, tanggal batch, dan pemetaan pelanggaran indeks unik menjadi
 * ValidationException.
 */
final class RegistrationIntakeService
{
    /** Batas percobaan membuat kode registrasi unik sebelum menambah sufiks acak. */
    private const CODE_ATTEMPTS = 12;

    public function __construct(
        private readonly ProgramPricingService $pricing,
        private readonly SeatQuotaService $seats,
        private readonly IdentifierService $ids,
        private readonly BatchScheduleService $schedule,
    ) {}

    /**
     * @param  array{name:string,email:string,phone:string,affiliation:string}  $input
     *
     * @throws ValidationException
     */
    public function register(
        Program $program,
        int $batchIndex,
        array $input,
        ?User $user = null,
        ?string $ip = null,
    ): Registration {
        $this->assertProgramOpen($program);

        $email = strtolower(trim((string) $input['email']));
        $ipHash = self::ipHash($ip);

        // SQLite menahan penulis kedua lewat busy_timeout, tetapi kunci masih
        // bisa hilang di bawah burst. Transaksi diulang utuh, jadi klaim kursi
        // yang gagal tidak menyisakan kursi terpotong.
        try {
            return DbRetry::run(fn (): Registration => DB::transaction(
                fn (): Registration => $this->persist($program, $batchIndex, $input, $email, $user, $ipHash)
            ));
        } catch (QueryException $e) {
            // Indeks unik parsial `uniq_reg_active_email` menolak duplikat yang
            // lolos pengecekan aplikasi (dua permintaan benar-benar bersamaan).
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw self::duplicateEmailError();
        }
    }

    /**
     * Hash IP untuk bukti consent dan pembatasan hold per koneksi.
     *
     * Catatan: sha1 tanpa kunci masih dapat dibalik untuk ruang IPv4. Perbaikan
     * ke HMAC-APP_KEY sengaja dipisah agar data consent lama tidak bercampur
     * format dalam satu rilis.
     */
    public static function ipHash(?string $ip): string
    {
        return sha1((string) $ip);
    }

    private function persist(
        Program $program,
        int $batchIndex,
        array $input,
        string $email,
        ?User $user,
        string $ipHash,
    ): Registration {
        $batch = $this->seats->resolveBatch($program->id, $batchIndex);
        $batchLabel = $batch?->label ?? 'Jadwal Menyusul';

        $this->assertNoActiveDuplicate($program, $batchLabel, $email);
        $this->assertIpHoldAllowance($program, $batchLabel, $ipHash);

        // Kunci baris batch lalu klaim kursi sebelum menulis pendaftaran.
        // Kursi hanya DIPESAN: `hold_expires_at` mengembalikannya otomatis
        // bila peserta tidak menyelesaikan pembayaran.
        $this->seats->claimSeat($batch);

        $batchDates = $this->schedule->resolveBatchDates($batch);

        return Registration::create([
            'reg_code' => $this->uniqueRegistrationCode($program->reg_code),
            'user_uid' => (string) ($user?->uid ?? ''),
            'program_id' => $program->id,
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batchLabel,
            'batch_place' => $batch?->place ?? 'Lab TUK Bantargebang',
            'batch_start_date' => $batchDates['startDate'] ?? null,
            'batch_end_date' => $batchDates['endDate'] ?? null,
            'full_name' => trim((string) $input['name']),
            'email' => $email,
            'phone' => trim((string) $input['phone']),
            'affiliation' => $input['affiliation'],
            'total_price' => $this->pricing->computeTotalPrice($program),
            'status' => Registration::STATUS_PENDING,
            'hold_expires_at' => $this->seats->holdExpiryFromNow(),
            'consent_at' => now(),
            'consent_ip_hash' => $ipHash,
            'admin_note' => '',
        ]);
    }

    private function assertProgramOpen(Program $program): void
    {
        if (! $program->active) {
            throw ValidationException::withMessages([
                'programId' => 'Program ini sedang tidak dibuka untuk pendaftaran.',
            ]);
        }
    }

    /**
     * Satu email tidak boleh memegang dua kursi pada program+batch yang sama.
     */
    private function assertNoActiveDuplicate(Program $program, string $batchLabel, string $email): void
    {
        $duplicate = Registration::query()
            ->where('program_id', $program->id)
            ->where('batch_label', $batchLabel)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->exists();

        if ($duplicate) {
            throw self::duplicateEmailError();
        }
    }

    /**
     * Batasi berapa banyak kursi yang bisa DIPESAN dari satu koneksi pada batch
     * yang sama. Tanpa ini, hold berbatas waktu menjadi senjata: cukup beberapa
     * IP untuk mengunci seluruh kuota selama satu jam.
     */
    private function assertIpHoldAllowance(Program $program, string $batchLabel, string $ipHash): void
    {
        $held = Registration::query()
            ->where('program_id', $program->id)
            ->where('batch_label', $batchLabel)
            ->where('consent_ip_hash', $ipHash)
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->count();

        if ($held >= max(1, (int) config('dmi.max_holds_per_ip_batch', 1))) {
            throw ValidationException::withMessages([
                'email' => 'Sudah ada pendaftaran aktif untuk jadwal ini dari koneksi Anda. Selesaikan atau batalkan dulu sebelum mendaftar lagi.',
            ]);
        }
    }

    private static function duplicateEmailError(): ValidationException
    {
        return ValidationException::withMessages([
            'email' => 'Email ini sudah terdaftar pada jadwal tersebut. Cek email konfirmasi atau hubungi admisi.',
        ]);
    }

    private function uniqueRegistrationCode(string $programRegCode): string
    {
        for ($attempt = 0; $attempt < self::CODE_ATTEMPTS; $attempt++) {
            $candidate = $this->ids->makeRegistrationCode($programRegCode);

            if (! Registration::query()->whereKey($candidate)->exists()) {
                return $candidate;
            }
        }

        return $this->ids->makeRegistrationCode($programRegCode).'-'.strtoupper(bin2hex(random_bytes(2)));
    }
}
