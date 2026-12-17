<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegistrationRequest;
use App\Http\Resources\RegistrationResource;
use App\Models\Program;
use App\Models\Registration;
use App\Services\AuditLogger;
use App\Services\BatchScheduleService;
use App\Services\RegistrationIntakeService;
use App\Services\SeatQuotaService;
use App\Services\VerificationSecurityService;
use App\Support\DbRetry;
use App\Support\MailBudget;
use App\Jobs\SendRegistrationEnrolledEmailJob;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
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
 *
 * Seluruh aturan di atas ditegakkan di RegistrationIntakeService, bukan di sini,
 * supaya jalur web dan API tidak bisa menyimpang. Controller ini hanya menambah
 * hal yang khas HTTP-JSON: idempotensi berbasis header dan bentuk balasan.
 */
class RegistrationController extends Controller
{
    public function __construct(
        private readonly RegistrationIntakeService $intake,
        private readonly SeatQuotaService $seats,
        private readonly BatchScheduleService $schedule,
        private readonly VerificationSecurityService $captcha,
        private readonly MailBudget $mailBudget,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * GET /api/registrations/challenge (auth) — tantangan captcha pendaftaran.
     */
    public function challenge(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return response()->json($this->captcha->makeRegistrationChallenge((string) $user->uid, (string) ($request->ip() ?: '127.0.0.1')));
    }

    /**
     * POST /api/registrations (publik atau auth) -> Registration
     */
    public function store(RegistrationRequest $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            throw ValidationException::withMessages([
                '_challenge' => 'Verifikasi anti-bot tidak valid atau sudah kedaluwarsa. Minta tantangan baru lalu coba lagi.',
            ]);
        }

        $program = Program::query()->findOrFail($request->input('programId'));

        // Idempotency dicek SEBELUM captcha dikonsumsi: retry jaringan sah yang
        // membawa Idempotency-Key sama harus mendapat 201 cached, bukan 422
        // replay (token PoW single-use sudah terbakar di request pertama).
        $idempotencyKey = $this->idempotencyKey($request);
        if ($idempotencyKey !== null) {
            $cached = Cache::get($idempotencyKey);
            if (is_array($cached)) {
                return response()->json($cached, 201);
            }
        }

        if (! $this->captcha->verifyRegistrationChallenge($request, (string) $user->uid)) {
            throw ValidationException::withMessages([
                '_challenge' => 'Verifikasi anti-bot tidak valid atau sudah kedaluwarsa. Minta tantangan baru lalu coba lagi.',
            ]);
        }

        // wave-17 H2-F1: serialisasi kunci+payload identik — tanpa lock,
        // request kedua yang miss cache bersamaan masuk register() lalu
        // ditolak 422 duplikat, melanggar kontrak retry idempotent.
        $idemLock = $idempotencyKey !== null ? Cache::lock($idempotencyKey.':lock', 30) : null;
        if ($idemLock !== null) {
            try {
                $idemLock->block(10);
            } catch (\Throwable) {
                $idemLock = null; // timeout: lanjut tanpa lock
            }
            if ($idemLock !== null) {
                $cached = Cache::get($idempotencyKey);
                if (is_array($cached)) {
                    $idemLock->release();

                    return response()->json($cached, 201);
                }
            }
        }
        try {
            $registration = $this->intake->register(
                program: $program,
                batchIndex: $request->batchIndex(),
                input: $request->intakePayload(),
                user: $request->user(),
                ip: $request->ip(),
            );
        } catch (ValidationException $e) {
            // Token PoW sudah terverifikasi sebelum intake; refund agar
            // retry terkoreksi bisa memakai token sama (sukses tetap klaim).
            $this->captcha->releaseRegistrationChallenge($request);
            throw $e;
        } finally {
            if ($idemLock !== null) {
                $idemLock->release();
            }
        }

        $payload = (new RegistrationResource($registration))->resolve();

        if ($idempotencyKey !== null) {
            // TODO100 #98 (N-08): payload memuat PII — TTL 1 jam cukup untuk
            // retry jaringan/tombol ganda; 24 jam memperpanjang paparan cache.
            Cache::put($idempotencyKey, $payload, now()->addHour());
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

        // Sidik payload ikut masuk kunci. Tanpa ini, dua klien berbeda di balik
        // NAT/CGNAT yang memakai nilai kunci sama akan menerima payload
        // pendaftaran orang lain (nama, email, telepon, regCode) dari cache.
        // Retry yang sah mengirim body identik -> sidik sama -> cache hit.
        $fingerprint = sha1(json_encode([
            'programId' => (string) $request->input('programId'),
            'batchIndex' => (int) $request->input('batchIndex', 0),
            'email' => strtolower(trim((string) $request->input('email'))),
            'phone' => \App\Models\Registration::normalizePhone((string) $request->input('phone')),
            'name' => trim((string) $request->input('name')),
            'affiliation' => (string) $request->input('affiliation'),
        ], JSON_UNESCAPED_UNICODE) ?: '');

        return 'dmi:reg:idem:'.sha1($scope.'|'.$clean.'|'.$fingerprint);
    }

    /**
     * GET /api/registrations/me (auth) -> Registration[]
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $perPage = min(500, max(1, (int) $request->input('per_page', 100)));

        $registrations = Registration::query()
            ->where('user_uid', $request->user()->uid)
            ->orderByDesc('created_at')
            ->orderByDesc('reg_code')
            ->paginate($perPage);

        return RegistrationResource::collection($registrations);
    }

    /**
     * PATCH /api/registrations/{regCode}/cancel (auth, hanya pemilik) -> Registration
     */
    public function cancel(Request $request, string $regCode): JsonResponse
    {
        $user = $request->user();

        $registration = Registration::query()->where('reg_code', $regCode)->firstOrFail();

        // 404 seragam untuk "bukan milik Anda" maupun "tidak ada": membedakan
        // 403 vs 404 membuat regCode bisa dienumerasi (suffix hanya 4 digit).
        if ($registration->user_uid === '' || $registration->user_uid !== $user->uid) {
            return response()->json([
                'message' => 'Sumber daya tidak ditemukan.',
            ], 404);
        }

        if ($registration->status === Registration::STATUS_CANCELLED) {
            return response()->json(new RegistrationResource($registration));
        }

        // wave-13 POLICY CHANGE (paritas web): paid tidak bisa cancel mandiri.
        if ($registration->status === Registration::STATUS_PAID) {
            return response()->json([
                'message' => 'Pendaftaran lunas tidak dapat dibatalkan sendiri. Hubungi admisi/admin.',
            ], 422);
        }

        // Pembatalan WAJIB memeriksa ulang status di dalam transaksi dengan
        // lockForUpdate(). Tanpa itu, dua request bersamaan sama-sama melihat
        // status 'pending' lalu sama-sama memanggil releaseSeats() -> kursi
        // kembali dua kali (lost update pada kuota batch).
        $paidDuringCancel = false;
        DbRetry::run(function () use ($registration, &$paidDuringCancel): void {
            DB::transaction(function () use ($registration, &$paidDuringCancel): void {
                // MARIA-P1-5: batch dulu, baru registrasi (kanonik intake).
                $peek = Registration::query()->whereKey($registration->reg_code)->firstOrFail();
                $this->seats->lockBatchByLabel($peek->program_id, $peek->batch_label);
                $locked = Registration::query()
                    ->whereKey($registration->reg_code)
                    ->lockForUpdate()
                    ->firstOrFail();

                $previousStatus = $locked->status;

                if ($previousStatus === Registration::STATUS_CANCELLED) {
                    return;
                }

                // W28-BE-01: recheck paid di dalam lock — admin bisa saja
                // menetapkan paid antara peek luar dan lock ini.
                if ($previousStatus === Registration::STATUS_PAID) {
                    $paidDuringCancel = true;
                    return;
                }

                $locked->forceFill(['status' => Registration::STATUS_CANCELLED])->save();

            // Jangan panggil releaseSeats() langsung: baris yang sudah `expired`
            // kursinya sudah dikembalikan scheduler, jadi pembatalan di sini
            // hanya mengubah status. syncForStatusTransition() memeriksa apakah
            // status sebelumnya benar-benar memegang kursi.
            $this->seats->syncForStatusTransition(
                $locked->program_id,
                $locked->batch_label,
                $previousStatus,
                Registration::STATUS_CANCELLED,
            );
            });
        });

        if ($paidDuringCancel) {
            return response()->json([
                'message' => 'Pendaftaran lunas tidak dapat dibatalkan sendiri. Hubungi admisi/admin.',
            ], 422);
        }

        return response()->json(new RegistrationResource($registration->refresh()));
    }

    /**
     * GET /api/registrations (admin) -> Registration[]
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(500, max(1, (int) $request->input('per_page', 100)));

        $registrations = Registration::query()->orderByDesc('created_at')->orderByDesc('reg_code')->paginate($perPage);

        return RegistrationResource::collection($registrations);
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

        Registration::query()->where('reg_code', $regCode)->firstOrFail();

        $previousStatusForMail = '';
        $previousNoteForAudit = '';
        $becameEnrolled = false;
        // Seluruh pembacaan status + akuntansi kursi terjadi DI DALAM transaksi
        // dengan lockForUpdate(). Dulu status dibaca di luar transaksi tanpa
        // lock, sehingga dua admin yang memperbarui baris yang sama bersamaan
        // sama-sama melihat status lama dan sama-sama melepas/mengklaim kursi
        // (lost update pada kuota). Jalur cancel sudah seperti ini sejak
        // perbaikan CANCEL-EXPIRED-DOUBLE-RELEASE; jalur PATCH belum.
        // W26-C-02: reaktivasi/pindah batch admin bisa menabrak
        // uniq_reg_active_email — seragamkan ke 422 seperti intake.
        try {
            $registration = DbRetry::run(function () use ($data, $regCode, &$previousStatusForMail, &$previousNoteForAudit): Registration {
            return DB::transaction(function () use ($data, $regCode, &$previousStatusForMail, &$previousNoteForAudit): Registration {
            // MARIA-P1-5: batch dulu (batch lama + tujuan bila pindah), baru registrasi.
            $peek = Registration::query()->whereKey($regCode)->firstOrFail();
            $this->lockTwoBatchesCanonical(
                $peek->program_id,
                (string) $peek->batch_label,
                array_key_exists('batchLabel', $data) ? trim((string) $data['batchLabel']) : null,
            );
            /** @var Registration $locked */
            $locked = Registration::query()->whereKey($regCode)->lockForUpdate()->firstOrFail();

            $previousStatus = $locked->status;
            $previousNoteForAudit = (string) $locked->admin_note;
            $previousBatchLabel = $locked->batch_label;

            if (array_key_exists('status', $data)) {
                $locked->status = $data['status'];
            }
            if (array_key_exists('adminNote', $data)) {
                $locked->admin_note = (string) ($data['adminNote'] ?? '');
            }

            $batchChanged = array_key_exists('batchLabel', $data)
                && trim((string) $data['batchLabel']) !== $previousBatchLabel;

            /** @var \App\Models\ProgramBatch|null $newBatch */
            $newBatch = null;

            if (array_key_exists('batchLabel', $data)) {
                $newLabel = trim((string) $data['batchLabel']);

                // Label batch WAJIB ada pada program yang sama. Tanpa ini,
                // `releaseSeats()` sudah menambah kursi batch lama sementara
                // `claimSeat(null)` diam-diam tidak melakukan apa pun: peserta
                // menunjuk batch yang tidak ada dan kuota lama ikut bocor.
                $newBatch = \App\Models\ProgramBatch::query()
                    ->where('program_id', $locked->program_id)
                    ->where('label', $newLabel)
                    ->first();

                if ($newBatch === null) {
                    throw ValidationException::withMessages([
                        'batchLabel' => 'Batch "'.$newLabel.'" tidak ada pada program ini.',
                    ]);
                }

                $locked->batch_label = $newBatch->label;
            }

            if (array_key_exists('batchPlace', $data)) {
                $locked->batch_place = trim((string) $data['batchPlace']);
            } elseif ($batchChanged && $newBatch !== null) {
                $locked->batch_place = $newBatch->place;
            }

            if (array_key_exists('batchStartDate', $data)) {
                $locked->batch_start_date = $data['batchStartDate'];
                // wave-17 H2-F2: start baru tanpa end eksplisit wajib ambil
                // end dari batch tujuan — end lama bisa mendahului start baru.
                if ($batchChanged && $newBatch !== null && ! array_key_exists('batchEndDate', $data)) {
                    $dates = $this->schedule->resolveBatchDates($newBatch);
                    $locked->batch_end_date = $dates['endDate'] ?? null;
                }
            } elseif ($batchChanged && $newBatch !== null) {
                $dates = $this->schedule->resolveBatchDates($newBatch);
                $locked->batch_start_date = $dates['startDate'] ?? null;
                $locked->batch_end_date = $dates['endDate'] ?? null;
            }
            if (array_key_exists('batchEndDate', $data)) {
                $locked->batch_end_date = $data['batchEndDate'];
            }

            // wave-17 H2-F4: pindah batch saat pending me-refresh hold —
            // tanpa ini baris pindahan langsung kedaluwarsa dari hold lama.
            if ($batchChanged && $locked->status === Registration::STATUS_PENDING) {
                $locked->hold_expires_at = $this->seats->holdExpiryFromNow();
            }

            // Reaktivasi cancelled/expired/paid -> pending wajib memberi hold
            // baru; kalau tidak, scheduler langsung meng-expire baris yang
            // baru saja diklaim kursinya.
            if ($locked->status === Registration::STATUS_PENDING && $previousStatus !== Registration::STATUS_PENDING) {
                $locked->hold_expires_at = $this->seats->holdExpiryFromNow();
            }

            $locked->save();

            $previousStatusForMail = $previousStatus;

            $heldBefore = in_array($previousStatus, Registration::HOLDING_STATUSES, true);
            $heldAfter = in_array($locked->status, Registration::HOLDING_STATUSES, true);

            if ($batchChanged) {
                // Pindah batch: lepas kursi batch LAMA hanya bila baris itu
                // benar-benar memegang kursi, lalu klaim kursi batch BARU hanya
                // bila status masih memegang kursi.
                //
                // Dulu kondisinya `!= CANCELLED`, sehingga baris `expired`
                // (kursinya sudah dikembalikan scheduler) ikut me-release kursi
                // batch lama — kursi hantu — sekaligus mengklaim kursi batch
                // baru yang tidak akan pernah dilepas karena statusnya tetap
                // `expired`. Kelas bug yang sama dengan
                // CANCEL-EXPIRED-DOUBLE-RELEASE, di jalur yang belum ditutup.
                if ($heldBefore) {
                    $this->seats->releaseSeats($locked->program_id, $previousBatchLabel);
                }
                if ($heldAfter) {
                    $this->seats->claimSeat($newBatch);
                }
            } else {
                // Pembatalan oleh admin mengembalikan kursi; reaktivasi dari cancelled mengklaim ulang.
                $this->seats->syncForStatusTransition(
                    $locked->program_id,
                    $locked->batch_label,
                    $previousStatus,
                    $locked->status,
                );
            }

            return $locked;
            });
        });
        } catch (QueryException $e) {
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'email' => 'Email peserta sudah terdaftar aktif pada jadwal tersebut. Batalkan pendaftaran aktifnya lebih dulu, atau gunakan email lain.',
            ]);
        }

        // W29-BE-09: audit eksplisit paritas web (middleware dedupe via flag).
        $this->audit->record(
            'registration.status_changed',
            'registration',
            $registration->reg_code,
            ['status' => $previousStatusForMail, 'admin_note' => $previousNoteForAudit],
            ['status' => $registration->status, 'admin_note' => (string) $registration->admin_note],
        );

        $becameEnrolled = $registration->status === Registration::STATUS_PAID
            && $previousStatusForMail !== '' && $previousStatusForMail !== Registration::STATUS_PAID;
        if ($becameEnrolled) {
            // Transaksi sudah commit di DbRetry::run di atas; dispatch langsung
            // di sini setara afterCommit dan tetap benar di dalam test yang
            // membungkus transaksi luar (RefreshDatabase).
            SendRegistrationEnrolledEmailJob::dispatchAfterCommit($registration->refresh(), $this->mailBudget);
        }

        return response()->json(new RegistrationResource($registration->refresh()));
    }

    // W29-BE-08: kunci dua batch urut key terkecil dulu cegah AB-BA.
    private function lockTwoBatchesCanonical(string $programId, string $oldLabel, ?string $newLabel): void
    {
        $labels = array_values(array_unique(array_filter([$oldLabel, $newLabel], static fn ($l) => $l !== null && $l !== '')));
        if ($labels === []) {
            return;
        }
        $batches = \App\Models\ProgramBatch::query()
            ->where('program_id', $programId)
            ->whereIn('label', $labels)
            ->orderBy('id')
            ->pluck('label')
            ->all();
        $ordered = array_merge($batches, array_diff($labels, $batches));
        foreach ($ordered as $label) {
            $this->seats->lockBatchByLabel($programId, $label);
        }
    }
}
