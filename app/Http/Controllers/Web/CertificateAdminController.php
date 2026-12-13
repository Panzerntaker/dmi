<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Services\AuditLogger;
use App\Support\DbRetry;
use App\Services\CertificateBundleService;
use App\Services\IdentifierService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin web — domain certificate (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class CertificateAdminController extends Controller
{
    public function __construct(
        private readonly IdentifierService $ids,
        private readonly CertificateBundleService $bundles,
        private readonly AuditLogger $audit,
    ) {}

    public function certificates(Request $request): View
    {
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');
        $batchFilter = trim(is_string($request->query('batch')) ? (string) $request->query('batch') : 'all') ?: 'all';
        $programs = Program::query()->orderBy('title')->get();
        $programBatches = ProgramBatch::query()
            ->with('program:id,title')
            ->orderBy('program_id')
            ->orderBy('sort_order')
            ->get();

        $prefillRegCode = strtoupper(trim(is_string($request->query('regCode')) ? (string) $request->query('regCode') : ''));
        $matchedReg = $prefillRegCode !== ''
            ? Registration::query()->whereKey($prefillRegCode)->first()
            : null;

        $prefillHolder = trim(is_string($request->query('holder')) ? (string) $request->query('holder') : ($matchedReg?->full_name ?? ''));
        $prefillScheme = trim(is_string($request->query('scheme')) ? (string) $request->query('scheme') : ($matchedReg?->program_title ?? ''));
        $prefillUnitGroup = trim(is_string($request->query('unitGroup')) ? (string) $request->query('unitGroup') : '');
        $prefillBatchLabel = trim(is_string($request->query('batchLabel')) ? (string) $request->query('batchLabel') : ($matchedReg?->batch_label ?? ''));
        $prefillBatchId = $request->query('batchId') !== null
            ? (int) $request->query('batchId')
            : null;

        if ($prefillBatchId === null && $prefillBatchLabel !== '') {
            $prefillProg = $matchedReg?->program_id
                ?? $programs->firstWhere('title', $prefillScheme)?->id;
            if ($prefillProg) {
                $prefillBatchId = ProgramBatch::query()
                    ->where('program_id', $prefillProg)
                    ->where('label', $prefillBatchLabel)
                    ->value('id');
            }
        }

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

        // TODO100 #95: dulu membaca config('dmi.team') yang tidak ada di
        // config/dmi.php (selalu []) — cabang mati. Opsi asesor murni DB.
        $dbAssessors = Certificate::query()
            ->select('assessor')
            ->distinct()
            ->pluck('assessor');

        $assessorOptions = $dbAssessors
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $query = $this->filteredCertificatesQuery($batchFilter, $q);

        return view('admin.certificates', [
            'certificates' => $query->orderByDesc('created_at')->orderByDesc('cert_id')->paginate(20)->withQueryString(),
            'programs' => $programs,
            'programBatches' => $programBatches,
            'batchFilterOptions' => $this->certificateBatchFilterOptions($programBatches),
            'batchFilter' => $batchFilter,
            'q' => $q,
            'suggestedCertId' => $suggestedCertId,
            'prefill' => [
                'holder' => $prefillHolder,
                'scheme' => $schemeValue,
                'unitGroup' => $unitGroupValue,
                'issued' => now()->toDateString(),
                'regBnsp' => 'MET.000.002121.2023',
                'batchId' => $prefillBatchId,
                'batchLabel' => $prefillBatchLabel,
                'registrationCode' => $prefillRegCode,
            ],
            'assessorOptions' => $assessorOptions,
        ]);
    }

    public function exportCertificateBundle(Request $request): BinaryFileResponse
    {
        $batchFilter = trim(is_string($request->query('batch')) ? (string) $request->query('batch') : 'all') ?: 'all';
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');

        // wave-19 L3-3b: lazy() menuntut urutan unik stabil — cert_id
        // penstabil setelah turunan issued/created_at pemanggil.
        $query = $this->filteredCertificatesQuery($batchFilter, $q)
            ->orderByDesc('issued')
            ->orderByDesc('created_at')
            ->orderByDesc('cert_id');

        $uid = (string) $request->user()?->uid;
        $bundle = $this->bundles->buildZipBundle($query, $batchFilter, $q, $uid);

        Log::info('certificate.exported', [
            'uid' => $uid,
            'ip' => $request->ip(),
            'batch' => $batchFilter,
            'q' => $q,
            'count' => $bundle['count'],
            'filename' => $bundle['filename'],
        ]);

        $this->audit->record('certificate.exported', 'certificate', null, [], [], [
            'batch' => $batchFilter,
            'q' => $q,
            'rows' => $bundle['count'],
            'filename' => $bundle['filename'],
        ]);

        return response()
            ->download($bundle['path'], $bundle['filename'], ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    /**
     * Pratinjau cap integritas untuk formulir admin.
     *
     * Cap v2 = HMAC dengan kunci server atas payload yang memuat nama pemegang,
     * masa berlaku, dan status, sehingga tidak bisa dihitung di peramban.
     * Formulir meminta nilainya ke sini agar yang ditampilkan benar-benar sama
     * dengan yang nanti tercetak.
     */
    public function previewCertificateDigest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'certId' => ['required', 'string', 'max:64'],
            'holder' => ['required', 'string', 'max:160'],
            'scheme' => ['nullable', 'string', 'max:160'],
            'unitGroup' => ['nullable', 'string', 'max:64'],
            'issued' => ['required', 'date_format:Y-m-d'],
            'validLabel' => ['nullable', 'string', 'max:64'],
            'regBnsp' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'in:active,revoked'],
        ]);

        // wave-17 H3-07: samakan dengan jalur store — trim semua field
        // dan hitung valid_label di server dari issued (+3 tahun), bukan
        // mempercayai label klien; kalau tidak, digest preview melenceng.
        $certificate = new Certificate([
            'cert_id' => strtoupper(trim((string) $data['certId'])),
            'holder' => trim((string) $data['holder']),
            'scheme' => trim((string) ($data['scheme'] ?? '')),
            'unit_group' => trim((string) ($data['unitGroup'] ?? '')),
            'valid_label' => $this->ids->formatIndonesianDate($this->ids->addYearsIso((string) $data['issued'], 3)),
            'reg_bnsp' => trim((string) ($data['regBnsp'] ?? '')),
            'status' => (string) ($data['status'] ?? Certificate::STATUS_ACTIVE),
        ]);
        $certificate->issued = Carbon::parse((string) $data['issued'])->toDateString();

        /** @var \App\Services\VerificationSecurityService $security */
        $security = app(\App\Services\VerificationSecurityService::class);
        $hex = $security->certificateDigestHex($certificate);

        return response()->json([
            'digest' => $hex,
            'grouped' => $security->formatGroupedDigest($hex),
            'version' => \App\Services\VerificationSecurityService::DIGEST_VERSION,
        ]);
    }

    public function storeCertificate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'certId' => ['required', 'string', 'max:32'],
            'holder' => ['required', 'string', 'min:2', 'max:120'],
            'scheme' => ['required', 'string', 'max:140'],
            'unitGroup' => ['required', 'string', 'max:40'],
            'issued' => ['required', 'date_format:Y-m-d'],
            'assessor' => ['required', 'string', 'max:120'],
            'regBnsp' => ['required', 'string', 'max:60'],
            'batchId' => ['nullable', 'integer', 'exists:program_batches,id'],
            'batchLabel' => ['nullable', 'string', 'max:100'],
            'registrationCode' => ['nullable', 'string', 'max:40'],
        ]);

        $certId = strtoupper(trim($data['certId']));

        $validator = Validator::make(['certId' => $certId], [
            'certId' => ['regex:'.$this->ids->certificateIdPattern()],
        ], [
            'certId.regex' => 'Format ID sertifikat harus DMI-BNSP-YYYY-XX-NNNN-XXXXXXXX.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $meta = $this->bundles->resolveIssueMetadata(
            isset($data['batchId']) && $data['batchId'] !== '' ? (int) $data['batchId'] : null,
            $data['batchLabel'] ?? null,
            $data['registrationCode'] ?? null,
        );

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
        ] + $meta;

        $isUpdate = DbRetry::run(fn (): bool => DB::transaction(function () use ($certId, $payload, $request): bool {
            $existing = Certificate::query()->whereKey($certId)->lockForUpdate()->first();

            if ($existing !== null) {
                $existing->fill($payload)->save();

                return true;
            }

            Certificate::create($payload + [
                'cert_id' => $certId,
                'status' => Certificate::STATUS_ACTIVE,
                'issued_by_uid' => (string) ($request->user()?->uid ?? ''),
            ]);

            return false;
        }));

        if ($isUpdate) {
            return back()->with('status', 'Sertifikat '.$certId.' diperbarui.');
        }

        return back()->with('status', 'Sertifikat '.$certId.' diterbitkan.');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Certificate>
     */
    private function filteredCertificatesQuery(string $batchFilter, string $q): \Illuminate\Database\Eloquent\Builder
    {
        $query = Certificate::query();

        if ($batchFilter === 'none') {
            $query->whereNull('batch_id')->where(function ($sub): void {
                $sub->whereNull('batch_label')->orWhere('batch_label', '');
            });
        } elseif (str_starts_with($batchFilter, 'batch:')) {
            $batchId = (int) substr($batchFilter, 6);
            if ($batchId > 0) {
                $query->where('batch_id', $batchId);
            }
        } elseif (str_starts_with($batchFilter, 'label:')) {
            $label = substr($batchFilter, 6);
            if ($label !== '') {
                $query->where('batch_label', $label);
            }
        }

        if ($q !== '') {
            $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->whereRaw("cert_id LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("holder LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("scheme LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("batch_label LIKE ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("registration_code LIKE ? ESCAPE '!'", [$needle]);
            });
        }

        return $query;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProgramBatch>  $programBatches
     * @return list<array{key: string, label: string}>
     */
    private function certificateBatchFilterOptions(\Illuminate\Support\Collection $programBatches): array
    {
        $options = [];
        $seenLabels = [];

        foreach ($programBatches as $batch) {
            $progTitle = $batch->program?->title ?? $batch->program_id;
            $options[] = [
                'key' => 'batch:'.$batch->id,
                'label' => $progTitle.' — '.$batch->label,
            ];
            $seenLabels[strtolower(trim((string) $batch->label))] = true;
        }

        $legacyLabels = Certificate::query()
            ->whereNotNull('batch_label')
            ->where('batch_label', '!=', '')
            ->distinct()
            ->orderBy('batch_label')
            ->pluck('batch_label');

        foreach ($legacyLabels as $label) {
            $clean = trim((string) $label);
            if ($clean === '' || isset($seenLabels[strtolower($clean)])) {
                continue;
            }
            $options[] = [
                'key' => 'label:'.$clean,
                'label' => $clean,
            ];
        }

        $hasUntagged = Certificate::query()
            ->whereNull('batch_id')
            ->where(function ($sub): void {
                $sub->whereNull('batch_label')->orWhere('batch_label', '');
            })
            ->exists();

        if ($hasUntagged) {
            $options[] = [
                'key' => 'none',
                'label' => 'Tanpa Batch / Arsip Lama (—)',
            ];
        }

        return $options;
    }

    public function updateCertificate(Request $request, string $certId): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Certificate::STATUSES)],
        ]);

        $normalizedId = strtoupper($certId);
        $certificate = DbRetry::run(fn (): Certificate => DB::transaction(function () use ($normalizedId, $data): Certificate {
            $locked = Certificate::query()->whereKey($normalizedId)->lockForUpdate()->firstOrFail();
            $locked->status = $data['status'];
            $locked->save();

            return $locked;
        }));

        return back()->with('status', 'Status sertifikat '.$certificate->cert_id.' menjadi '.$data['status'].'.');
    }

}