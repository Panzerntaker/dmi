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
use Symfony\Component\HttpFoundation\StreamedResponse;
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

        return view('admin.registrations', [
            'registrations' => $this->filteredRegistrations($status, $q)
                ->paginate(20)
                ->withQueryString(),
            'status' => $status,
            'q' => $q,
            'statuses' => Registration::STATUSES,
        ]);
    }

    /**
     * Ekspor CSV pendaftaran sesuai filter aktif (GET /admin/pendaftaran/ekspor).
     */
    public function exportRegistrations(Request $request): StreamedResponse
    {
        $status = trim((string) $request->query('status', ''));
        $q = trim((string) $request->query('q', ''));

        $rows = $this->filteredRegistrations($status, $q)->orderByDesc('created_at')->cursor();

        $filename = 'pendaftaran-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            // BOM agar Excel membaca UTF-8 (huruf beraksen & tanda rupiah) dengan benar.
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Kode Registrasi', 'Tanggal Daftar', 'Nama Peserta', 'Email', 'WhatsApp',
                'Afiliasi', 'Program', 'Skema', 'Batch', 'Lokasi', 'Biaya (IDR)',
                'Status', 'Catatan Admin', 'User UID',
            ]);

            foreach ($rows as $registration) {
                fputcsv($out, array_map($this->csvCell(...), [
                    $registration->reg_code,
                    $registration->created_at?->format('Y-m-d H:i'),
                    $registration->full_name,
                    $registration->email,
                    $registration->phone,
                    $registration->affiliation,
                    $registration->program_title,
                    strtoupper((string) $registration->scheme),
                    $registration->batch_label,
                    $registration->batch_place,
                    (int) $registration->total_price,
                    $registration->status,
                    $registration->admin_note,
                    $registration->user_uid,
                ]));
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Registration>
     */
    private function filteredRegistrations(string $status, string $q): \Illuminate\Database\Eloquent\Builder
    {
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

        return $query;
    }

    public function updateRegistration(Request $request, string $regCode): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Registration::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var \App\Services\SeatQuotaService $seats */
        $seats = app(\App\Services\SeatQuotaService::class);

        $registration = \Illuminate\Support\Facades\DB::transaction(function () use ($regCode, $data, $seats): Registration {
            $registration = Registration::query()->whereKey($regCode)->lockForUpdate()->firstOrFail();
            $previousStatus = $registration->status;

            $registration->status = $data['status'];
            $registration->admin_note = trim((string) ($data['admin_note'] ?? ''));
            $registration->save();

            // Menyamakan perilaku panel web dengan API: cancel mengembalikan kursi, reaktivasi mengklaim ulang.
            $seats->syncForStatusTransition(
                $registration->program_id,
                $registration->batch_label,
                $previousStatus,
                $registration->status,
            );

            return $registration;
        });

        return back()->with('status', 'Pendaftaran '.$registration->reg_code.' diperbarui menjadi '.$data['status'].'.');
    }

    /**
     * Cegah spreadsheet formula injection saat CSV dibuka di Excel/Calc.
     */
    private function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        if ($text !== '' && preg_match('/^(?:[\t\r]| *[=+\-@])/', $text) === 1) {
            return "'".$text;
        }

        return $text;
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

    /**
     * Tambah program baru dari panel admin (form Blade).
     */
    public function storeProgram(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9-]*$/', Rule::unique('programs', 'id')],
            'reg_code' => ['required', 'string', 'max:6'],
            'title' => ['required', 'string', 'max:140'],
            'scheme' => ['required', Rule::in(['bnsp', 'mandiri'])],
            'cat' => ['required', Rule::in(['data', 'rpl', 'bisnis'])],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_uji' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'fee_latih' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'jp' => ['required', 'integer', 'min:1', 'max:1000'],
            'unit_group' => ['nullable', 'string', 'max:40'],
            'audience' => ['required', 'string', 'max:2000'],
            'outcome' => ['required', 'string', 'max:2000'],
            'delivery' => ['required', 'string', 'max:400'],
            'active' => ['nullable', 'boolean'],
        ]);

        $schemeLabel = $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri';
        $catLabel = ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']];

        Program::create([
            'id' => $data['id'],
            'reg_code' => strtoupper($data['reg_code']),
            'title' => $data['title'],
            'scheme' => $data['scheme'],
            'scheme_label' => $schemeLabel,
            'scheme_code' => 'SKKNI TIK - Skema '.$data['title'],
            'cat' => $data['cat'],
            'cat_label' => $catLabel,
            'price' => (int) $data['price'],
            'fee_uji' => (int) ($data['fee_uji'] ?? 0),
            'fee_latih' => (int) ($data['fee_latih'] ?? 0),
            'jp' => (int) $data['jp'],
            'unit_group' => (string) ($data['unit_group'] ?? ''),
            'audience' => $data['audience'],
            'outcome' => $data['outcome'],
            'delivery' => $data['delivery'],
            'requirements_json' => [],
            'units_json' => [],
            'curriculum_json' => [],
            'active' => (bool) ($data['active'] ?? false),
        ]);

        return redirect()
            ->route('admin.programs')
            ->with('status', 'Program "'.$data['title'].'" ditambahkan.');
    }

    public function updateProgram(Request $request, string $id): RedirectResponse
    {
        $program = Program::query()->findOrFail($id);

        // Payload lengkap (form edit) vs payload cepat (harga & status saja).
        if ($request->boolean('full')) {
            $data = $request->validate([
                'title' => ['required', 'string', 'max:140'],
                'reg_code' => ['required', 'string', 'max:6'],
                'scheme' => ['required', Rule::in(['bnsp', 'mandiri'])],
                'cat' => ['required', Rule::in(['data', 'rpl', 'bisnis'])],
                'price' => ['required', 'integer', 'min:0', 'max:100000000'],
                'fee_uji' => ['nullable', 'integer', 'min:0', 'max:100000000'],
                'fee_latih' => ['nullable', 'integer', 'min:0', 'max:100000000'],
                'jp' => ['required', 'integer', 'min:1', 'max:1000'],
                'unit_group' => ['nullable', 'string', 'max:40'],
                'audience' => ['required', 'string', 'max:2000'],
                'outcome' => ['required', 'string', 'max:2000'],
                'delivery' => ['required', 'string', 'max:400'],
                'active' => ['nullable', 'boolean'],
            ]);

            $program->fill([
                'title' => $data['title'],
                'reg_code' => strtoupper($data['reg_code']),
                'scheme' => $data['scheme'],
                'scheme_label' => $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri',
                'cat' => $data['cat'],
                'cat_label' => ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']],
                'price' => (int) $data['price'],
                'fee_uji' => (int) ($data['fee_uji'] ?? 0),
                'fee_latih' => (int) ($data['fee_latih'] ?? 0),
                'jp' => (int) $data['jp'],
                'unit_group' => (string) ($data['unit_group'] ?? ''),
                'audience' => $data['audience'],
                'outcome' => $data['outcome'],
                'delivery' => $data['delivery'],
                'active' => (bool) ($data['active'] ?? false),
            ])->save();

            return back()->with('status', 'Program '.$program->title.' diperbarui.');
        }

        $data = $request->validate([
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_uji' => ['required', 'integer', 'min:0', 'max:100000000'],
            'fee_latih' => ['required', 'integer', 'min:0', 'max:100000000'],
            'active' => ['nullable', 'boolean'],
        ]);

        $program->fill([
            'price' => (int) $data['price'],
            'fee_uji' => (int) $data['fee_uji'],
            'fee_latih' => (int) $data['fee_latih'],
            'active' => (bool) ($data['active'] ?? false),
        ])->save();

        return back()->with('status', 'Program '.$program->title.' diperbarui.');
    }

    /**
     * Toggle status tayang program tanpa membuka form penuh.
     */
    public function toggleProgram(string $id): RedirectResponse
    {
        $program = Program::query()->findOrFail($id);
        $program->active = ! $program->active;
        $program->save();

        return back()->with(
            'status',
            'Program '.$program->title.' '.($program->active ? 'diaktifkan' : 'dinonaktifkan').'.'
        );
    }
}
