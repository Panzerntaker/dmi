<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Certificate;
use App\Models\Inquiry;
use App\Models\Partner;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use App\Services\IdentifierService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
                'certificates' => Certificate::query()->where('status', Certificate::STATUS_ACTIVE)->count(),
                'certificates_total' => Certificate::query()->count(),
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

        $statusCounts = Registration::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $programUnits = Program::query()->pluck('unit_group', 'id')->all();

        return view('admin.registrations', [
            'registrations' => $this->filteredRegistrations($status, $q)
                ->orderByDesc('created_at')
                ->paginate(20)
                ->withQueryString(),
            'status' => $status,
            'q' => $q,
            'statuses' => Registration::STATUSES,
            'statusCounts' => [
                'all' => array_sum($statusCounts),
                'pending' => (int) ($statusCounts[Registration::STATUS_PENDING] ?? 0),
                'confirmed' => (int) ($statusCounts[Registration::STATUS_CONFIRMED] ?? 0),
                'paid' => (int) ($statusCounts[Registration::STATUS_PAID] ?? 0),
                'cancelled' => (int) ($statusCounts[Registration::STATUS_CANCELLED] ?? 0),
            ],
            'programUnits' => $programUnits,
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
        $programs = Program::query()->orderBy('title')->get();

        $prefillHolder = trim((string) $request->query('holder', ''));
        $prefillScheme = trim((string) $request->query('scheme', ''));
        $prefillUnitGroup = trim((string) $request->query('unitGroup', ''));

        $defaultProgram = $programs->firstWhere('title', $prefillScheme)
            ?? $programs->firstWhere('scheme', 'bnsp')
            ?? $programs->first();

        $schemeValue = $prefillScheme !== '' ? $prefillScheme : (string) ($defaultProgram?->title ?? 'Business Intelligence Analyst');
        $unitGroupValue = $prefillUnitGroup !== '' ? $prefillUnitGroup : (string) ($defaultProgram?->unit_group ?? 'J.62DMI00');
        $regCode = (string) ($defaultProgram?->reg_code ?? 'BI');

        $suggestedCertId = $this->ids->makeCertificateId(
            $regCode,
            null,
            Certificate::query()->count() + 1,
        );

        $teamAssessors = collect(config('dmi.team', []))
            ->filter(fn (array $member): bool => stripos((string) ($member['role'] ?? ''), 'Asesor') !== false)
            ->pluck('name');

        $dbAssessors = Certificate::query()
            ->select('assessor')
            ->distinct()
            ->pluck('assessor');

        $assessorOptions = $teamAssessors
            ->merge($dbAssessors)
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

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
            'programs' => $programs,
            'q' => $q,
            'suggestedCertId' => $suggestedCertId,
            'prefill' => [
                'holder' => $prefillHolder,
                'scheme' => $schemeValue,
                'unitGroup' => $unitGroupValue,
                'issued' => now()->toDateString(),
                'regBnsp' => 'MET.000.002121.2023',
            ],
            'assessorOptions' => $assessorOptions,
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

        $inquiryStatusCounts = Inquiry::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return view('admin.inquiries', [
            'inquiries' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'statuses' => Inquiry::STATUSES,
            'status' => $status,
            'inquiryCounts' => [
                'all' => array_sum($inquiryStatusCounts),
                'new' => (int) ($inquiryStatusCounts[Inquiry::STATUS_NEW] ?? 0),
                'in_progress' => (int) ($inquiryStatusCounts[Inquiry::STATUS_IN_PROGRESS] ?? 0),
                'resolved' => (int) ($inquiryStatusCounts[Inquiry::STATUS_RESOLVED] ?? 0),
            ],
            'admins' => Admin::query()->orderBy('created_at')->get(),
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

    public function storeAdmin(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'label' => ['required', 'string', 'max:120'],
            'uid' => ['nullable', 'string', 'max:128'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null && empty(trim((string) ($data['uid'] ?? '')))) {
            throw ValidationException::withMessages([
                'email' => 'Email belum terdaftar sebagai akun pengguna. Minta pengguna mendaftar di /masuk terlebih dahulu atau isi UID.',
            ]);
        }

        $uid = $user?->uid ?: trim((string) $data['uid']);

        if (Admin::query()->where('email', $email)->orWhere('uid', $uid)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Akun ini sudah terdaftar dalam allowlist administrator.',
            ]);
        }

        DB::transaction(function () use ($uid, $email, $data, $request, $user): void {
            Admin::create([
                'uid' => $uid,
                'email' => $email,
                'label' => trim((string) $data['label']),
                'added_by' => (string) ($request->user()?->email ?: $request->user()?->uid),
            ]);

            if ($user !== null) {
                $user->forceFill(['role' => User::ROLE_ADMIN])->save();
            }
        });

        return back()->with('status', 'Administrator '.$email.' ditambahkan ke daftar akses.');
    }

    public function destroyAdmin(Request $request, string $uid): RedirectResponse
    {
        $current = $request->user();

        if ($uid === 'super-admin-bootstrap' || ($current !== null && $current->uid === $uid)) {
            return back()->withErrors([
                'admin' => 'Anda tidak dapat mencabut akses administrator utama atau akun Anda sendiri.',
            ]);
        }

        $admin = Admin::query()->where('uid', $uid)->firstOrFail();

        DB::transaction(function () use ($admin, $current): void {
            $admin->delete();

            $user = User::query()->where('uid', $admin->uid)->orWhere('email', $admin->email)->first();
            if ($user !== null && ($current === null || $user->getKey() !== $current->getKey())) {
                $user->forceFill(['role' => User::ROLE_MEMBER])->save();
                $user->tokens()->delete();
            }
        });

        return back()->with('status', 'Akses admin '.$admin->email.' dicabut.');
    }

    public function programs(): View
    {
        return view('admin.programs', [
            'programs' => Program::query()->with('batches')->withCount('batches')->orderBy('title')->get(),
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
            'batch_label' => ['nullable', 'string', 'max:120'],
            'batch_place' => ['nullable', 'string', 'max:120'],
            'batch_seats' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $schemeLabel = $data['scheme'] === 'bnsp' ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri';
        $catLabel = ['data' => 'Data & BI', 'rpl' => 'Rekayasa Perangkat Lunak', 'bisnis' => 'Bisnis & Manajemen'][$data['cat']];

        $program = Program::create([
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

        if (! empty($data['batch_label']) && ! empty($data['batch_place'])) {
            $program->batches()->create([
                'label' => trim((string) $data['batch_label']),
                'mode' => 'offline',
                'place' => trim((string) $data['batch_place']),
                'seats' => (int) ($data['batch_seats'] ?? 15),
                'sort_order' => 0,
            ]);
        }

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
                'batch_label' => ['nullable', 'string', 'max:120'],
                'batch_place' => ['nullable', 'string', 'max:120'],
                'batch_seats' => ['nullable', 'integer', 'min:0', 'max:1000'],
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

            if (! empty($data['batch_label']) && ! empty($data['batch_place'])) {
                $firstBatch = $program->batches()->first();
                $batchPayload = [
                    'label' => trim((string) $data['batch_label']),
                    'place' => trim((string) $data['batch_place']),
                    'seats' => (int) ($data['batch_seats'] ?? 15),
                ];
                if ($firstBatch !== null) {
                    $firstBatch->fill($batchPayload)->save();
                } else {
                    $program->batches()->create($batchPayload + ['mode' => 'offline', 'sort_order' => 0]);
                }
            }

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

    public function destroyProgram(string $id): RedirectResponse
    {
        $program = Program::query()->findOrFail($id);

        if (Registration::query()->where('program_id', $program->id)->exists()) {
            return back()->withErrors([
                'program' => 'Program "'.$program->title.'" sudah memiliki pendaftar dan tidak bisa dihapus. Nonaktifkan saja agar tidak tampil di katalog.',
            ]);
        }

        $title = $program->title;
        $program->batches()->delete();
        $program->delete();

        return back()->with('status', 'Program "'.$title.'" dihapus dari katalog.');
    }

    public function partners(): View
    {
        return view('admin.partners', [
            'partners' => Partner::query()->orderBy('sort_order')->orderBy('no')->get(),
            'kinds' => Partner::COLLABORATION_KINDS,
        ]);
    }

    public function storePartner(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:140'],
            'shortCode' => ['nullable', 'string', 'max:24'],
            'kind' => ['nullable', 'string', 'max:120'],
            'logoUrl' => ['nullable', 'string', 'max:500', 'regex:/^(https?:\/\/|\/images\/)/i'],
        ], [
            'logoUrl.regex' => 'URL logo harus diawali http://, https://, atau /images/.',
        ]);

        $partner = Partner::createFromInput($data);

        return back()->with('status', 'Mitra "'.$partner->name.'" ditambahkan.');
    }

    public function destroyPartner(string $id): RedirectResponse
    {
        $partner = Partner::query()->findOrFail($id);
        $name = $partner->name;
        $partner->delete();

        return back()->with('status', 'Mitra "'.$name.'" dihapus dari daftar.');
    }
}
