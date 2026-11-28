<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Inquiry;
use App\Models\Program;
use App\Models\Registration;
use App\Services\IdentifierService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin berbasis form POST/PATCH + session, bukan fetch JSON.
 * Setiap aksi mengembalikan redirect dengan flash status agar aman dari
 * pengiriman ganda (POST/Redirect/GET).
 */
class AdminController extends Controller
{
    public function __construct(private readonly IdentifierService $ids) {}

    public function dashboard(): View
    {
        return view('admin.dashboard', [
            'counts' => [
                'registrations' => Registration::query()->count(),
                'pending' => Registration::query()->where('status', Registration::STATUS_PENDING)->count(),
                'certificates' => Certificate::query()->count(),
                'inquiries' => Inquiry::query()->where('status', Inquiry::STATUS_NEW)->count(),
                'programs' => Program::query()->where('active', true)->count(),
            ],
            'revenue' => (int) Registration::query()
                ->where('status', Registration::STATUS_PAID)
                ->sum('total_price'),
            'latestRegistrations' => Registration::query()->latest('created_at')->limit(6)->get(),
            'latestInquiries' => Inquiry::query()->latest('created_at')->limit(5)->get(),
        ]);
    }

    public function registrations(Request $request): View
    {
        $status = trim((string) $request->query('status', ''));
        $q = trim((string) $request->query('q', ''));

        $query = Registration::query();

        if (in_array($status, Registration::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($q !== '') {
            $needle = '%'.$q.'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('reg_code', 'like', $needle)
                    ->orWhere('full_name', 'like', $needle)
                    ->orWhere('email', 'like', $needle)
                    ->orWhere('program_title', 'like', $needle);
            });
        }

        return view('admin.registrations', [
            'registrations' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'status' => $status,
            'q' => $q,
            'statuses' => Registration::STATUSES,
        ]);
    }

    public function updateRegistration(Request $request, string $regCode): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Registration::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        $registration = Registration::query()->findOrFail($regCode);
        $registration->status = $data['status'];
        $registration->admin_note = trim((string) ($data['admin_note'] ?? ''));
        $registration->save();

        return back()->with('status', 'Pendaftaran '.$registration->reg_code.' diperbarui menjadi '.$data['status'].'.');
    }

    public function certificates(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));

        $query = Certificate::query();

        if ($q !== '') {
            $needle = '%'.$q.'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->where('cert_id', 'like', $needle)
                    ->orWhere('holder', 'like', $needle)
                    ->orWhere('scheme', 'like', $needle);
            });
        }

        return view('admin.certificates', [
            'certificates' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'programs' => Program::query()->orderBy('title')->get(),
            'q' => $q,
        ]);
    }

    public function storeCertificate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'certId' => ['required', 'string', 'max:32'],
            'holder' => ['required', 'string', 'min:2', 'max:120'],
            'scheme' => ['required', 'string', 'max:140'],
            'unitGroup' => ['nullable', 'string', 'max:40'],
            'issued' => ['required', 'date_format:Y-m-d'],
            'assessor' => ['required', 'string', 'max:120'],
            'regBnsp' => ['required', 'string', 'max:60'],
        ]);

        $certId = strtoupper(trim($data['certId']));

        $validator = Validator::make(['certId' => $certId], [
            'certId' => ['regex:/^DMI-BNSP-\d{4}-[A-Z]{2}-\d{4}$/'],
        ], [
            'certId.regex' => 'Format ID sertifikat harus DMI-BNSP-YYYY-XX-0000.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $existing = Certificate::query()->find($certId);

        $payload = [
            'holder' => trim($data['holder']),
            'scheme' => trim($data['scheme']),
            'unit_group' => trim((string) ($data['unitGroup'] ?? '')),
            'issued' => $data['issued'],
            'issued_label' => $this->ids->formatIndonesianDate($data['issued']),
            'valid_label' => $this->ids->formatIndonesianDate($this->ids->addYearsIso($data['issued'], 3)),
            'assessor' => trim($data['assessor']),
            'reg_bnsp' => trim($data['regBnsp']),
            'tuk' => Certificate::DEFAULT_TUK,
            'lsp' => Certificate::DEFAULT_LSP,
        ];

        if ($existing !== null) {
            $existing->fill($payload)->save();

            return back()->with('status', 'Sertifikat '.$certId.' diperbarui.');
        }

        Certificate::create($payload + [
            'cert_id' => $certId,
            'status' => Certificate::STATUS_ACTIVE,
            'issued_by_uid' => (string) $request->user()?->uid,
        ]);

        return back()->with('status', 'Sertifikat '.$certId.' diterbitkan.');
    }

    public function updateCertificate(Request $request, string $certId): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Certificate::STATUSES)],
        ]);

        $certificate = Certificate::query()->findOrFail(strtoupper($certId));
        $certificate->status = $data['status'];
        $certificate->save();

        return back()->with('status', 'Status sertifikat '.$certificate->cert_id.' menjadi '.$data['status'].'.');
    }

    public function inquiries(Request $request): View
    {
        $status = trim((string) $request->query('status', ''));
        $query = Inquiry::query();

        if (in_array($status, Inquiry::STATUSES, true)) {
            $query->where('status', $status);
        }

        return view('admin.inquiries', [
            'inquiries' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'statuses' => Inquiry::STATUSES,
            'status' => $status,
        ]);
    }

    public function updateInquiry(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Inquiry::STATUSES)],
        ]);

        $inquiry = Inquiry::query()->findOrFail($id);
        $inquiry->status = $data['status'];
        $inquiry->save();

        return back()->with('status', 'Pesan '.$inquiry->id.' ditandai '.$data['status'].'.');
    }

    public function programs(): View
    {
        return view('admin.programs', [
            'programs' => Program::query()->withCount('batches')->orderBy('title')->get(),
        ]);
    }

    public function updateProgram(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_uji' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_latih' => ['required', 'integer', 'min:0', 'max:100000000'],
            'active' => ['nullable', 'boolean'],
        ]);

        $program = Program::query()->findOrFail($id);
        $program->fill([
            'price' => (int) $data['price'],
            'fee_uji' => (int) $data['fee_uji'],
            'fee_latih' => (int) $data['fee_latih'],
            'active' => (bool) ($data['active'] ?? false),
        ])->save();

        return back()->with('status', 'Program '.$program->title.' diperbarui.');
    }
}
