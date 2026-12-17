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
        $email = strtolower(trim((string) $input['email']));
        $ipHash = self::ipHash($ip);

        // Wave-26 keputusan owner: pendaftaran WAJIB punya akun. Route sudah
        // memasang auth; ini pagar kedua bila service dipanggil tanpa login.
        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => 'Pendaftaran wajib menggunakan akun. Masuk atau buat akun terlebih dahulu.',
            ]);
        }

        if ($user->isDisabled()) {
            throw ValidationException::withMessages([
                'email' => 'Akun Anda telah dinonaktifkan oleh administrator.',
            ]);
        }

        // EMAIL-FOREIGN-LINK: akun login WAJIB mendaftar memakai email akunnya
        // sendiri. Tanpa ini, pengguna ber-token bisa membuat baris atas nama
        // email orang lain: kursi tertahan di hold dan email korban terblokir
        // dari pendaftaran, padahal baris itu tercatat milik penyerang.
        if (strtolower(trim((string) $user->email)) !== $email) {
            throw ValidationException::withMessages([
                'email' => 'Email pendaftaran harus sesuai dengan email akun Anda.',
            ]);
        }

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
     * Hash IP untuk bukti consent. NAT-HOLD-LOCKOUT (Wave-26) memakai
     * user_uid sebagai kunci hold; hash ini hanya bukti forensik consent.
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
        // Locking read sejak awal: jangan biarkan resolveBatch() biasa membuat
        // snapshot REPEATABLE READ sebelum baris batch/program/user terkunci;
        // cek duplikat/hold di bawah harus membaca data terbaru.
        $batch = $this->seats->resolveBatchForUpdate($program->id, $batchIndex);
        $batchLabel = $batch?->label ?? 'Jadwal Menyusul';
        $phoneNorm = Registration::normalizePhone((string) $input['phone']);

        // OPFOR102-01/-02: serialisasi per batch SEBELUM ketiga cek aplikasi.
        // Dulu lockForUpdate baris batch baru diambil claimSeat() SETELAH cek
        // duplikat-email/phone/IP-hold selesai; di MySQL (REPEATABLE READ)
        // snapshot pra-commit membuat 10 transaksi bersamaan sama-sama membaca
        // count=0 lalu insert berurutan — 7x201 dari satu IP (limit 1) dan
        // 4 baris untuk satu nomor telepon lintas kohort. Mengunci baris batch
        // di awal persist menempatkan cek+insert dalam satu zona kritis yang
        // sama dengan klaim kursi: transaksi berikut menunggu lock, lalu
        // membandingkan terhadap baris yang sudah ter-commit. Tanpa migrasi
        // indeks baru. Batch null (program tanpa batch) tidak punya baris
        // untuk dikunci dan tidak punya kursi yang diperebutkan — lewati.
        $this->seats->lockBatchRow($batch);

        // W29-BE-03: revalidasi dari snapshot terkunci — snapshot pemanggil
        // bisa basi (program dinonaktifkan / batch berakhir setelah dimuat).
        $lockedProgram = Program::query()->whereKey($program->id)->lockForUpdate()->first();
        $this->assertProgramOpen($lockedProgram);
        $this->assertBatchSelectable($program, $batchIndex);

        // W29-BE-01: serial per akun untuk cek lintas-kohort (cap holds &
        // telepon lintas batch tidak lagi bisa lolos dua request paralel).
        $userUidLocked = (string) ($user?->uid ?? '');
        if ($userUidLocked !== '') {
            $lockedUser = User::query()->where('uid', $userUidLocked)->lockForUpdate()->first();
            // Akun bisa dihapus bersamaan (AccountLifecycleService): jangan
            // lanjut insert dengan baris registrations yatim.
            if ($lockedUser === null || $lockedUser->isDisabled()) {
                throw ValidationException::withMessages([
                    'email' => 'Akun tidak ditemukan atau sudah dinonaktifkan. Silakan masuk ulang.',
                ]);
            }
        }

        $this->assertNoActiveDuplicate($program, $batchLabel, $email);
        $this->assertNoActivePhoneDuplicate($program, $phoneNorm);
        // NAT-HOLD-LOCKOUT (Wave-26): kunci hold per user_uid, bukan per IP —
        // dua peserta login di balik NAT/Wi-Fi yang sama tidak lagi saling
        // memblokir. $user dijamin non-null oleh register().
        $userUid = (string) ($user?->uid ?? '');
        $this->assertUserHoldAllowance($program, $batchLabel, $userUid);
        $this->assertUserHoldAllowanceAllCohorts($userUid);
        // EMAIL-SQUAT-BLOCK tertutup oleh kombinasi Wave-26: registrasi wajib
        // akun + email wajib == email akun (register() di atas), sehingga
        // jalur guest pengklaim email orang lain tidak ada lagi.

        // Kunci baris batch lalu klaim kursi sebelum menulis pendaftaran.
        // Kursi hanya DIPESAN: `hold_expires_at` mengembalikannya otomatis
        // bila peserta tidak menyelesaikan pembayaran.
        $this->seats->claimSeat($batch);

        $batchDates = $this->schedule->resolveBatchDates($batch);

        return Registration::create([
            'reg_code' => $this->uniqueRegistrationCode($program->reg_code),
            'user_uid' => (string) ($user?->uid ?? ''),
            'program_id' => $program->id,
            'program_title' => $lockedProgram->title,
            'scheme' => $lockedProgram->scheme,
            'batch_label' => $batchLabel,
            'batch_place' => $batch?->place ?? 'Lab TUK Bantargebang',
            'batch_start_date' => $batchDates['startDate'] ?? null,
            'batch_end_date' => $batchDates['endDate'] ?? null,
            'full_name' => trim((string) $input['name']),
            'email' => $email,
            'phone' => trim((string) $input['phone']),
            'phone_norm' => $phoneNorm,
            'affiliation' => $input['affiliation'],
            'total_price' => $this->pricing->computeTotalPrice($lockedProgram),
            'status' => Registration::STATUS_PENDING,
            'hold_expires_at' => $this->seats->holdExpiryFromNow(),
            'consent_at' => now(),
            'consent_ip_hash' => $ipHash,
            'admin_note' => '',
        ]);
    }

    private function assertProgramOpen(?Program $program): void
    {
        if ($program === null || ! $program->active) {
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
            ->where('email', $email) // MARIA-P2-12: kolasi ci; LOWER() membatalkan index
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->exists();

        if ($duplicate) {
            throw self::duplicateEmailError();
        }
    }

    /**
     * Batasi berapa banyak kursi yang bisa DIPESAN satu akun pada batch
     * yang sama. Kunci per user_uid (NAT-HOLD-LOCKOUT): peserta lain di
     * balik IP/NAT yang sama tidak ikut terblokir.
     */
    private function assertUserHoldAllowance(Program $program, string $batchLabel, string $userUid): void
    {
        if ($userUid === '') {
            return;
        }

        $held = Registration::query()
            ->where('program_id', $program->id)
            ->where('batch_label', $batchLabel)
            ->where('user_uid', $userUid)
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->count();

        if ($held >= max(1, (int) config('dmi.max_holds_per_ip_batch', 1))) {
            throw ValidationException::withMessages([
                'email' => 'Anda sudah memiliki pendaftaran aktif untuk jadwal ini. Selesaikan atau batalkan dulu sebelum mendaftar lagi.',
            ]);
        }
    }

    /**
     * Plafon holds aktif per akun lintas semua kohort (pengganti kunci
     * per-IP SEAT-HOARD-DENIAL; per-(program,batch) saja membiarkan satu
     * akun menahan satu kursi di SETIAP kohort terbuka sekaligus).
     */
    private function assertUserHoldAllowanceAllCohorts(string $userUid): void
    {
        if ($userUid === '') {
            return;
        }

        $cap = (int) config('dmi.max_holds_per_ip_all', 3);
        if ($cap <= 0) {
            return;
        }

        $held = Registration::query()
            ->where('user_uid', $userUid)
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->count();

        if ($held >= $cap) {
            throw ValidationException::withMessages([
                'email' => 'Anda sudah memiliki pendaftaran aktif pada beberapa jadwal. Selesaikan atau batalkan dulu sebelum mendaftar lagi.',
            ]);
        }
    }

    /**
     * Indeks batch harus benar-benar ada pada program ini, dan batch yang
     * sudah selesai tidak boleh didaftari. Sebelumnya indeks di luar rentang
     * diam-diam dipaksa ke batch pertama sehingga pendaftar masuk kohort yang
     * tidak pernah dipilihnya (dan kursi kohort itu ikut terpotong).
     */
    private function assertBatchSelectable(Program $program, int $batchIndex): void
    {
        $batches = $this->seats->batchesFor($program->id);

        if ($batches->isEmpty()) {
            return;
        }

        if ($batchIndex < 0 || $batchIndex >= $batches->count()) {
            throw ValidationException::withMessages([
                'batchIndex' => 'Jadwal yang dipilih tidak tersedia. Program ini memiliki '.$batches->count()
                    .' jadwal (indeks 0 sampai '.($batches->count() - 1).').',
            ]);
        }

        // Tanggal bisa kosong di kolom dan hanya hidup di label
        // ("14-15 Nov 2026"). BatchScheduleService menormalkan keduanya.
        $dates = $this->schedule->resolveBatchDates($batches->get($batchIndex));
        $endDate = $dates['endDate'] ?? null;

        if ($endDate === null || $endDate === '') {
            return;
        }

        try {
            $ended = \Illuminate\Support\Carbon::parse((string) $endDate, 'Asia/Jakarta')->endOfDay();  // TODO100 #36/#63 wave-11: WIB
        } catch (\Throwable) {
            return;
        }

        if ($ended->isPast()) {
            throw ValidationException::withMessages([
                'batchIndex' => 'Jadwal ini sudah selesai. Silakan pilih jadwal berikutnya.',
            ]);
        }
    }

    /**
     * Satu nomor telepon tidak boleh memegang kursi di beberapa kohort pada
     * program yang sama. Nomor dinormalisasi (digit, 62 -> 0) agar variasi
     * format tidak melewatinya.
     */
    private function assertNoActivePhoneDuplicate(Program $program, string $phoneNorm): void
    {
        if ($phoneNorm === '') {
            throw ValidationException::withMessages([
                'phone' => 'Nomor telepon tidak valid. Masukkan nomor dengan minimal 8 digit angka.',
            ]);
        }

        $duplicate = Registration::query()
            ->where('program_id', $program->id)
            ->where('phone_norm', $phoneNorm)
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'phone' => 'Nomor telepon ini sudah dipakai pada pendaftaran aktif untuk program yang sama.',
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
