<?php

namespace App\Http\Resources;

use App\Services\VerificationSecurityService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `Certificate` pada src/types/domain.ts.
 */
class CertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var VerificationSecurityService $security */
        $security = app(VerificationSecurityService::class);
        // Data internal (UID penerbit, stempel waktu) hanya untuk admin yang login;
        // endpoint verifikasi publik tidak boleh membocorkannya.
        $isAdmin = $security->isAdminViewer($request);
        $mask = $request->is('api/certificates/*')
            && $request->isMethod('GET')
            && $security->shouldMaskHolder($request);
        $holder = $mask
            ? $security->maskHolderName((string) $this->holder)
            : (string) $this->holder;

        return [
            'certId' => $this->cert_id,
            'holder' => $holder,
            'holderMasked' => $mask,
            'scheme' => $this->scheme,
            'unitGroup' => $this->unit_group,
            'issued' => $this->issued?->format('Y-m-d'),
            'issuedLabel' => $this->issued_label,
            'validLabel' => $this->valid_label,
            // Terstruktur + terhitung: klien bisa fail-closed tanpa mem-parse
            // label berbahasa Indonesia.
            'validUntil' => $this->validUntilDate()?->format('Y-m-d'),
            'expired' => $this->isExpired(),
            'assessor' => $this->assessor,
            'regBnsp' => $this->reg_bnsp,
            'tuk' => $this->tuk,
            'lsp' => $this->lsp,
            'batchLabel' => $this->batch_label,
            'templateVersion' => $this->template_version,
            'status' => $this->status,
            // Cap integritas atas data kredensial (tanpa nama pemegang) —
            // mencegah nama di-brute-force dari hash oleh penonton anonim.
            'digest' => $security->certificateDigestHex($this->resource),
            'batchId' => $this->when($isAdmin, $this->batch_id),
            'registrationCode' => $this->when($isAdmin, $this->registration_code),
            'issuedByUid' => $this->when($isAdmin, $this->issued_by_uid),
            'createdAt' => $this->when($isAdmin, optional($this->created_at)->toJSON()),
            'updatedAt' => $this->when($isAdmin, optional($this->updated_at)->toJSON()),
        ];
    }
}
