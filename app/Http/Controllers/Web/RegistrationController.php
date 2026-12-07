<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Program;
use App\Models\Registration;
use App\Rules\EmailDomainResolves;
use App\Rules\NotDisposableEmail;
use App\Services\BatchScheduleService;
use App\Services\IdentifierService;
use App\Services\ProgramPricingService;
use App\Services\SeatQuotaService;
use App\Support\DbRetry;
use App\Services\WhatsAppService;
use Illuminate\Database\QueryException;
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
        private readonly WhatsAppService $whatsapp,
        private readonly BatchScheduleService $schedule,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'programId' => ['required', 'string', 'max:64', 'exists:programs,id'],
            'batchIndex' => ['nullable', 'integer', 'min:0', 'max:50'],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', new NotDisposableEmail, new EmailDomainResolves],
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
        $authUser = $request->user();
        $email = strtolower(trim((string) $data['email']));

        /** @var Registration $registration */
        try {
        // SQLite: penulis kedua menunggu lewat busy_timeout, tetapi masih bisa
        // gagal bila kunci dipegang lebih lama. Ulangi transaksi utuh.
        $registration = DbRetry::run(fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($data, $authUser, $program, $batchIndex, $email, $request): Registration {
            $batch = $this->seats->resolveBatch($program->id, $batchIndex);
            $batchLabel = $batch?->label ?? 'Jadwal Menyusul';

            // Satu email tidak boleh memegang dua kursi pada program+batch sama.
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

            // Kunci baris batch dan klaim kursi sebelum menyimpan pendaftaran.
            // Kursi hanya DIPESAN: `hold_expires_at` mengembalikannya otomatis
            // bila peserta tidak menyelesaikan pembayaran.
            $this->seats->claimSeat($batch);

            $regCode = $this->uniqueRegistrationCode($program->reg_code);
            $batchDates = $this->schedule->resolveBatchDates($batch);

            return Registration::create([
                'reg_code' => $regCode,
                'user_uid' => (string) ($authUser?->uid ?? ''),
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
                'consent_ip_hash' => sha1((string) $request->ip()),
                'admin_note' => '',
            ]);
        }));
        } catch (QueryException $e) {
            // Indeks unik parsial `uniq_reg_active_email`: dua POST bersamaan
            // dengan email sama hanya boleh menghasilkan satu baris aktif.
            if (! Registration::isDuplicateActiveEmail($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'email' => 'Email ini sudah terdaftar pada jadwal tersebut. Cek email konfirmasi atau hubungi admisi.',
            ]);
        }

        $waUrl = $this->whatsapp->buildRegistrationUrl($registration);

        return redirect()
            ->route('program', ['program' => $program->id])
            ->with('status', 'Pendaftaran diterima. Kode pendaftaran Anda: '.$registration->reg_code.'. Simpan kode ini untuk konfirmasi ke admisi.')
            ->with('reg_code', $registration->reg_code)
            ->with('wa_ping_url', $waUrl)
            ->with('wa_ping_label', 'Kirim Ping Pendaftaran ke WhatsApp Admisi')
            ->with('wa_ping_auto', true);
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
