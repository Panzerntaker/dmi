<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Program;
use App\Models\Registration;
use App\Services\IdentifierService;
use App\Services\ProgramPricingService;
use App\Services\SeatQuotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pendaftaran program dari formulir HTML biasa (bukan JSON API).
 *
 * Harga selalu dihitung ulang di server lewat ProgramPricingService; nilai
 * yang dikirim peramban tidak pernah dipercaya.
 */
class RegistrationController extends Controller
{
    public function __construct(
        private readonly IdentifierService $ids,
        private readonly ProgramPricingService $pricing,
        private readonly SeatQuotaService $seats,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'programId' => ['required', 'string', 'max:64', 'exists:programs,id'],
            'batchIndex' => ['nullable', 'integer', 'min:0', 'max:50'],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'phone' => ['required', 'string', 'min:8', 'max:20', 'regex:/^[0-9+()\-\s]+$/'],
            'affiliation' => ['required', Rule::in(Registration::AFFILIATIONS)],
            'consent' => ['accepted'],
        ], [
            'consent.accepted' => 'Persetujuan pemrosesan data wajib dicentang.',
        ]);

        $program = Program::query()->findOrFail($data['programId']);

        if (! $program->active) {
            throw ValidationException::withMessages([
                'programId' => 'Program ini sedang tidak dibuka untuk pendaftaran.',
            ]);
        }

        $batchIndex = (int) ($data['batchIndex'] ?? 0);
        $batch = $this->seats->resolveBatch($program->id, $batchIndex);

        $registration = Registration::create([
            'reg_code' => $this->ids->makeRegistrationCode($program->reg_code),
            'user_uid' => (string) ($request->user()?->uid ?? ''),
            'program_id' => $program->id,
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batch?->label ?? 'Jadwal Menyusul',
            'batch_place' => $batch?->place ?? 'Lab TUK Bantargebang',
            'full_name' => trim((string) $data['name']),
            'email' => strtolower(trim((string) $data['email'])),
            'phone' => trim((string) $data['phone']),
            'affiliation' => $data['affiliation'],
            'total_price' => $this->pricing->computeTotalPrice($program),
            'status' => Registration::STATUS_PENDING,
            'admin_note' => '',
        ]);

        $this->seats->claimSeat($batch);

        return redirect()
            ->route('program', ['program' => $program->id])
            ->with('status', 'Pendaftaran diterima. Kode pendaftaran Anda: '.$registration->reg_code.'. Simpan kode ini untuk konfirmasi ke admisi.')
            ->with('reg_code', $registration->reg_code);
    }
}
