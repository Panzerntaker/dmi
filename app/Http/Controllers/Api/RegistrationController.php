<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegistrationResource;
use App\Models\Program;
use App\Models\Registration;
use App\Rules\EmailDomainResolves;
use App\Rules\NotDisposableEmail;
use App\Services\BatchScheduleService;
use App\Services\IdentifierService;
use App\Services\ProgramPricingService;
use App\Services\SeatQuotaService;
use App\Support\DbRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pendaftaran peserta.
 *
 * Aturan keamanan (tidak boleh dilonggarkan):
 * - `totalPrice` SELALU dihitung ulang di server (ProgramPricingService).
 * - `status` awal SELALU "pending" (diabaikan dari body).
 * - `userId` SELALU dari user token, bukan dari body.
 * - `regCode` SELALU dibuat di server.
 * - Kursi diklaim dalam transaksi + row lock (SeatQuotaService).
 */
class RegistrationController extends Controller
{
    public function __construct(
        private readonly ProgramPricingService $pricing,
        private readonly SeatQuotaService $seats,
        private readonly IdentifierService $ids,
        private readonly BatchScheduleService $schedule,
    ) {
    }

    /**
     * POST /api/registrations (publik atau auth) -> Registration
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Hanya program yang AKTIF yang boleh didaftari; `exists` saja akan
            // menerima program nonaktif yang id-nya masih ada di DB.
            'programId' => [
                'required', 'string', 'max:64',
                Rule::exists('programs', 'id')->where('active', true),
            ],
            'batchIndex' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', new NotDisposableEmail, new EmailDomainResolves],
            'phone' => ['required', 'string', 'min:8', 'max:20', 'regex:/^[0-9+()\-\s]+$/'],
            'affiliation' => ['required', Rule::in(Registration::AFFILIATIONS)],
            'consent' => ['accepted'],
        ], [
            'consent.accepted' => 'Persetujuan pemrosesan data wajib dicentang.',
        ]);

        $authUser = $request->user();
        $program = Program::query()->findOrFail($data['programId']);
        $email = strtolower(trim((string) $data['email']));
        $batchIndex = (int) ($data['batchIndex'] ?? 0);

        // Idempotency: tombol submit ganda / retry jaringan mengirim header yang
        // sama dan harus mendapat hasil yang sama, bukan dua pendaftaran.
        $idempotencyKey = $this->idempotencyKey($request);
        if ($idempotencyKey !== null) {
            $cached = Cache::get($idempotencyKey);
            if (is_array($cached)) {
                return response()->json($cached, 201);
            }
        }

        /** @var Registration $registration */
        try {
        // Ulangi bila SQLite sedang memegang kunci tulis (dua pendaftar
        // bersamaan). Transaksi diulang utuh, jadi kursi percobaan gagal
        // sudah dikembalikan lebih dulu.
        $registration = DbRetry::run(fn () => DB::transaction(function () use ($data, $authUser, $program, $batchIndex, $email, $request): Registration {
            $batch = $this->seats->resolveBatch($program->id, $batchIndex);
            $batchLabel = $batch?->label ?? 'Jadwal Menyusul';

            // Tolak pendaftaran ganda: satu email tidak boleh memegang dua kursi
            // pada program+batch yang sama selama salah satunya masih aktif.
            $duplicate = Registration::query()
                ->where('program_id', $program->id)
                ->where('batch_label', $batchLabel)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->whereIn('status', Registration::HOLDING_STATUSES)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'email' => 'Email ini sudah terdaftar pada jadwal tersebut. Cek email konfirmasi atau hubungi admisi.',
                ]);
            }

            // Batasi berapa banyak kursi yang bisa DIPESAN dari satu IP pada
            // batch yang sama. Tanpa ini, hold berbatas waktu menjadi senjata:
            // cukup beberapa IP untuk mengunci seluruh kuota selama satu jam.
            $ipHash = sha1((string) $request->ip());
            $holdsFromIp = Registration::query()
                ->where('program_id', $program->id)
                ->where('batch_label', $batchLabel)
                ->where('consent_ip_hash', $ipHash)
                ->whereIn('status', Registration::HOLDING_STATUSES)
                ->count();

            if ($holdsFromIp >= max(1, (int) config('dmi.max_holds_per_ip_batch', 1))) {
                throw ValidationException::withMessages([
                    'email' => 'Sudah ada pendaftaran aktif untuk jadwal ini dari koneksi Anda. Selesaikan atau batalkan dulu sebelum mendaftar lagi.',
                ]);
            }

            // Kunci baris batch lalu klaim kursi sebelum menulis pendaftaran.
            // Kursi TIDAK permanen: `hold_expires_at` membuatnya kembali sendiri
            // bila peserta tidak menyelesaikan pembayaran.
            $this->seats->claimSeat($batch);

            $regCode = $this->uniqueRegistrationCode($program->reg_code);
            $batchDates = $this->schedule->resolveBatchDates($batch);

            return Registration::create([
                'reg_code' => $regCode,
                'user_uid' => $authUser?->uid ?? '',
                'program_id' => $program->id,
                'program_title' => $program->title,
                'scheme' => $program->scheme,
                'batch_label' => $batchLabel,
                'batch_place' => $batch?->place ?? 'Lab TUK Bantargebang',
                'batch_start_date' => $batchDates['startDate'] ?? null,
                'batch_end_date' => $batchDates['endDate'] ?? null,
                'full_name' => trim((string) $data['name']),
                'email' => $email,
                'phone' => trim((string) $data['phone']),
                'affiliation' => $data['affiliation'],
                'total_price' => $this->pricing->computeTotalPrice($program),
                'status' => Registration::STATUS_PENDING,
                'hold_expires_at' => $this->seats->holdExpiryFromNow(),
                'consent_at' => now(),
                // IP disimpan sebagai hash: cukup untuk pembuktian PDP, tidak
                // menyimpan alamat mentah peserta.
                'consent_ip_hash' => sha1((string) $request->ip()),
                'admin_note' => '',
            ]);
        }));
        } catch (QueryException $e) {
            // Indeks unik parsial `uniq_reg_active_email` menolak duplikat yang
            // lolos pengecekan aplikasi karena dua permintaan bersamaan.
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'email' => 'Email ini sudah terdaftar pada jadwal tersebut. Cek email konfirmasi atau hubungi admisi.',
            ]);
        }

        $payload = (new RegistrationResource($registration))->resolve();

        if ($idempotencyKey !== null) {
            Cache::put($idempotencyKey, $payload, now()->addDay());
        }

        return response()->json($payload, 201);
    }

    /**
     * Kunci cache idempotensi dari header `Idempotency-Key`.
     *
     * Dibatasi per user (atau per IP untuk tamu) supaya satu klien tidak bisa
     * menebak/menimpa kunci milik klien lain.
     */
    private function idempotencyKey(Request $request): ?string
    {
        $raw = $request->header('Idempotency-Key');
        if (! is_string($raw)) {
            return null;
        }

        $clean = trim($raw);
        if ($clean === '' || strlen($clean) > 128) {
            return null;
        }

        $scope = $request->user()?->uid ?? ('ip:'.$request->ip());

        return 'dmi:reg:idem:'.sha1($scope.'|'.$clean);
    }

    /**
     * GET /api/registrations/me (auth) -> Registration[]
     */
    public function mine(Request $request): JsonResponse
    {
        $registrations = Registration::query()
            ->where('user_uid', $request->user()->uid)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(RegistrationResource::collection($registrations));
    }

    /**
     * PATCH /api/registrations/{regCode}/cancel (auth, hanya pemilik) -> Registration
     */
    public function cancel(Request $request, string $regCode): JsonResponse
    {
        $user = $request->user();

        $registration = Registration::query()->where('reg_code', $regCode)->firstOrFail();

        if ($registration->user_uid === '' || $registration->user_uid !== $user->uid) {
            return response()->json([
                'message' => 'Pendaftaran ini tidak terhubung dengan akun Anda.',
                'errors' => ['regCode' => ['Pendaftaran ini tidak terhubung dengan akun Anda.']],
            ], 403);
        }

        if ($registration->status === Registration::STATUS_CANCELLED) {
            return response()->json(new RegistrationResource($registration));
        }

        // Pembatalan WAJIB memeriksa ulang status di dalam transaksi dengan
        // lockForUpdate(). Tanpa itu, dua request bersamaan sama-sama melihat
        // status 'pending' lalu sama-sama memanggil releaseSeats() -> kursi
        // kembali dua kali (lost update pada kuota batch).
        DB::transaction(function () use ($registration): void {
            $locked = Registration::query()
                ->whereKey($registration->reg_code)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === Registration::STATUS_CANCELLED) {
                return;
            }

            $locked->forceFill(['status' => Registration::STATUS_CANCELLED])->save();
            $this->seats->releaseSeats($locked->program_id, $locked->batch_label);
        });

        return response()->json(new RegistrationResource($registration->refresh()));
    }

    /**
     * GET /api/registrations (admin) -> Registration[]
     */
    public function index(): JsonResponse
    {
        $registrations = Registration::query()->orderByDesc('created_at')->get();

        return response()->json(RegistrationResource::collection($registrations));
    }

    /**
     * PATCH /api/registrations/{regCode} (admin) — body { status, adminNote, batchLabel?, batchPlace?, batchStartDate?, batchEndDate? } -> Registration
     */
    public function updateByAdmin(Request $request, string $regCode): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(Registration::STATUSES)],
            'adminNote' => ['sometimes', 'nullable', 'string', 'max:500'],
            'batchLabel' => ['sometimes', 'string', 'max:100'],
            'batchPlace' => ['sometimes', 'string', 'max:100'],
            'batchStartDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'batchEndDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $registration = Registration::query()->where('reg_code', $regCode)->firstOrFail();
        $previousStatus = $registration->status;
        $previousBatchLabel = $registration->batch_label;

        DB::transaction(function () use ($registration, $data, $previousStatus, $previousBatchLabel): void {
            if (array_key_exists('status', $data)) {
                $registration->status = $data['status'];
            }
            if (array_key_exists('adminNote', $data)) {
                $registration->admin_note = (string) ($data['adminNote'] ?? '');
            }

            $batchChanged = array_key_exists('batchLabel', $data) && trim($data['batchLabel']) !== $previousBatchLabel;
            if (array_key_exists('batchLabel', $data)) {
                $registration->batch_label = trim($data['batchLabel']);
            }
            if (array_key_exists('batchPlace', $data)) {
                $registration->batch_place = trim($data['batchPlace']);
            }
            if (array_key_exists('batchStartDate', $data)) {
                $registration->batch_start_date = $data['batchStartDate'];
            } elseif ($batchChanged) {
                $parsed = $this->schedule->parseBatchLabelDates($registration->batch_label);
                $registration->batch_start_date = $parsed['startDate'] ?? null;
                $registration->batch_end_date = $parsed['endDate'] ?? null;
            }
            if (array_key_exists('batchEndDate', $data)) {
                $registration->batch_end_date = $data['batchEndDate'];
            }

            $registration->save();

            if ($batchChanged && $registration->status !== Registration::STATUS_CANCELLED) {
                if ($previousStatus !== Registration::STATUS_CANCELLED) {
                    $this->seats->releaseSeats($registration->program_id, $previousBatchLabel);
                }
                $newBatch = \App\Models\ProgramBatch::query()
                    ->where('program_id', $registration->program_id)
                    ->where('label', $registration->batch_label)
                    ->first();
                $this->seats->claimSeat($newBatch);
            } else {
                // Pembatalan oleh admin mengembalikan kursi; reaktivasi dari cancelled mengklaim ulang.
                $this->seats->syncForStatusTransition(
                    $registration->program_id,
                    $registration->batch_label,
                    $previousStatus,
                    $registration->status,
                );
            }
        });

        return response()->json(new RegistrationResource($registration->refresh()));
    }

    private function uniqueRegistrationCode(string $programRegCode): string
    {
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $candidate = $this->ids->makeRegistrationCode($programRegCode);
            if (! Registration::query()->whereKey($candidate)->exists()) {
                return $candidate;
            }
        }

        return $this->ids->makeRegistrationCode($programRegCode).'-'.strtoupper(bin2hex(random_bytes(2)));
    }
}
