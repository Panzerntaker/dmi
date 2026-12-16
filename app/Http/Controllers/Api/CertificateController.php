<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CertificateResource;
use App\Models\Certificate;
use App\Services\CertificateBundleService;
use App\Services\IdentifierService;
use App\Services\VerificationSecurityService;
use App\Support\DbRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Registry sertifikat terbit + verifikasi publik.
 *
 * Keamanan: `issuedByUid` SELALU dari user admin yang login, bukan dari body.
 * Label tanggal (issuedLabel/validLabel) dihitung server agar tidak dapat dipalsukan klien.
 */
class CertificateController extends Controller
{
    public function __construct(
        private readonly IdentifierService $ids,
        private readonly VerificationSecurityService $security,
        private readonly CertificateBundleService $bundles,
    ) {
    }

    /**
     * GET /api/certificates/{certId} (publik) -> Certificate
     */
    public function show(Request $request, string $certId): JsonResponse
    {
        $isAdmin = $this->security->isAdminViewer($request);
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if (! $isAdmin && $this->security->requiresChallengeForId($ip, $certId)) {
            if (! $this->security->verifyChallenge($request, $certId)) {
                $turnstileConfigured = $this->security->isTurnstileConfigured();
                // Jangan bocorkan konfigurasi deployment atau penghitung
                // internal ke publik; cukup flag yang dibutuhkan klien.
                $payload = [
                    'message' => 'Verifikasi keamanan diperlukan setelah beberapa pencarian sertifikat dari koneksi Anda.',
                    'turnstileRequired' => true,
                    'turnstileConfigured' => $turnstileConfigured,
                ];

                if ($turnstileConfigured) {
                    $payload['siteKey'] = $this->security->turnstileSiteKey();

                    return response()->json($payload, 422);
                }

                $payload['challenge'] = $this->security->makeFallbackChallenge($ip, $certId);

                return response()->json($payload, 429)->header('Retry-After', '60');
            }

            $this->security->clearMisses($ip);
        }

        $certificate = Certificate::query()->where('cert_id', $this->normalizeId($certId))->first();

        if ($certificate === null) {
            $misses = $isAdmin ? 0 : $this->security->recordLookup($ip);
            $turnstileRequired = ! $isAdmin && $this->security->requiresChallenge($ip);
            $turnstileConfigured = $this->security->isTurnstileConfigured();
            $payload = [
                'message' => 'Sertifikat tidak ditemukan.',
                'turnstileRequired' => $turnstileRequired,
                'turnstileConfigured' => $turnstileConfigured,
            ];

            if ($turnstileRequired) {
                if ($turnstileConfigured) {
                    $payload['siteKey'] = $this->security->turnstileSiteKey();
                } else {
                    $payload['challenge'] = $this->security->makeFallbackChallenge($ip, $certId);
                }
            }

            return response()->json($payload, 404);
        }

        // Lookup yang BERHASIL juga menaikkan penghitung (lihat SiteController).
        if (! $isAdmin) {
            $this->security->recordLookup($ip, true);
        }

        return response()->json(new CertificateResource($certificate));
    }

    /**
     * GET /api/certificates (admin) -> Certificate[]
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(500, max(1, (int) $request->input('per_page', 100)));

        $certificates = Certificate::query()->orderByDesc('issued')->orderByDesc('created_at')->orderByDesc('cert_id')->paginate($perPage);

        return CertificateResource::collection($certificates);
    }

    /**
     * POST /api/certificates (admin) -> Certificate
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Divalidasi setelah normalisasi huruf besar (frontend boleh mengirim huruf kecil).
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

        $certId = $this->normalizeId($data['certId']);

        if (preg_match(IdentifierService::certificateIdPattern(), $certId) !== 1) {
            throw ValidationException::withMessages([
                'certId' => 'Format ID sertifikat harus DMI-BNSP-YYYY-XX-NNNN-XXXXXXXX.',
            ]);
        }

        $meta = $this->bundles->resolveIssueMetadata(
            isset($data['batchId']) ? (int) $data['batchId'] : null,
            $data['batchLabel'] ?? null,
            $data['registrationCode'] ?? null,
        );

        $certificate = DbRetry::run(fn (): Certificate => DB::transaction(function () use ($data, $certId, $request, $meta): Certificate {
            $existing = Certificate::query()->whereKey($certId)->lockForUpdate()->first();

            if ($existing !== null) {
                // Terbit ulang id yang sama: perbarui data, pertahankan status & pembuat asli.
                $existing->fill([
                    'holder' => trim($data['holder']),
                    'scheme' => trim($data['scheme']),
                    'unit_group' => trim($data['unitGroup']),
                    'issued' => $data['issued'],
                    'issued_label' => $this->ids->formatIndonesianDate($data['issued']),
                    'valid_label' => $this->ids->formatIndonesianDate($this->ids->addYearsIso($data['issued'], 3)),
                    'assessor' => trim($data['assessor']),
                    'reg_bnsp' => trim($data['regBnsp']),
                    'tuk' => Certificate::DEFAULT_TUK,
                    'lsp' => Certificate::DEFAULT_LSP,
                ] + $meta)->save();

                return $existing;
            }

            return Certificate::create([
                'cert_id' => $certId,
                'holder' => trim($data['holder']),
                'scheme' => trim($data['scheme']),
                'unit_group' => trim($data['unitGroup']),
                'issued' => $data['issued'],
                'issued_label' => $this->ids->formatIndonesianDate($data['issued']),
                'valid_label' => $this->ids->formatIndonesianDate($this->ids->addYearsIso($data['issued'], 3)),
                'assessor' => trim($data['assessor']),
                'reg_bnsp' => trim($data['regBnsp']),
                'tuk' => Certificate::DEFAULT_TUK,
                'lsp' => Certificate::DEFAULT_LSP,
                'status' => Certificate::STATUS_ACTIVE,
                'issued_by_uid' => (string) $request->user()->uid,
            ] + $meta);
        }));

        return response()->json(new CertificateResource($certificate->refresh()), 201);
    }

    /**
     * PATCH /api/certificates/{certId} (admin) — body { status } -> Certificate
     */
    public function update(Request $request, string $certId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Certificate::STATUSES)],
        ]);

        $normalizedId = $this->normalizeId($certId);
        $certificate = DbRetry::run(fn (): Certificate => DB::transaction(function () use ($normalizedId, $data): Certificate {
            $locked = Certificate::query()->where('cert_id', $normalizedId)->lockForUpdate()->firstOrFail();
            $locked->status = $data['status'];
            $locked->save();

            return $locked;
        }));

        return response()->json(new CertificateResource($certificate));
    }

    private function normalizeId(string $certId): string
    {
        return strtoupper(trim($certId));
    }
}
