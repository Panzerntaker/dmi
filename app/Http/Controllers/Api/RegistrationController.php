<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegistrationResource;
use App\Models\Program;
use App\Models\Registration;
use App\Services\BatchScheduleService;
use App\Services\IdentifierService;
use App\Services\ProgramPricingService;
use App\Services\SeatQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
            'programId' => ['required', 'string', 'max:64', 'exists:programs,id'],
            'batchIndex' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'phone' => ['required', 'string', 'min:8', 'max:20', 'regex:/^[0-9+()\-\s]+$/'],
            'affiliation' => ['required', Rule::in(Registration::AFFILIATIONS)],
        ]);

        $authUser = $request->user();
        $program = Program::query()->findOrFail($data['programId']);

        if (! $program->active) {
            return response()->json([
                'message' => 'Program ini sedang tidak dibuka untuk pendaftaran.',
                'errors' => ['programId' => ['Program ini sedang tidak dibuka untuk pendaftaran.']],
            ], 422);
        }

        $batchIndex = (int) ($data['batchIndex'] ?? 0);

        /** @var Registration $registration */
        $registration = DB::transaction(function () use ($data, $authUser, $program, $batchIndex): Registration {
            $batch = $this->seats->resolveBatch($program->id, $batchIndex);

            // Kunci baris batch lalu klaim kursi sebelum menulis pendaftaran.
            $this->seats->claimSeat($batch);

            $regCode = $this->uniqueRegistrationCode($program->reg_code);
            $batchDates = $this->schedule->resolveBatchDates($batch);

            return Registration::create([
                'reg_code' => $regCode,
                'user_uid' => $authUser?->uid ?? '',
                'program_id' => $program->id,
                'program_title' => $program->title,
                'scheme' => $program->scheme,
                'batch_label' => $batch?->label ?? 'Jadwal Menyusul',
                'batch_place' => $batch?->place ?? 'Lab TUK Bantargebang',
                'batch_start_date' => $batchDates['startDate'] ?? null,
                'batch_end_date' => $batchDates['endDate'] ?? null,
                'full_name' => trim((string) $data['name']),
                'email' => strtolower(trim((string) $data['email'])),
                'phone' => trim((string) $data['phone']),
                'affiliation' => $data['affiliation'],
                'total_price' => $this->pricing->computeTotalPrice($program),
                'status' => Registration::STATUS_PENDING,
                'admin_note' => '',
            ]);
        });

        return response()->json(new RegistrationResource($registration), 201);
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

        DB::transaction(function () use ($registration): void {
            $registration->forceFill(['status' => Registration::STATUS_CANCELLED])->save();
            $this->seats->releaseSeats($registration->program_id, $registration->batch_label);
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
