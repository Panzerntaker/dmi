<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `Certificate` pada src/types/domain.ts.
 */
class CertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'certId' => $this->cert_id,
            'holder' => $this->holder,
            'scheme' => $this->scheme,
            'unitGroup' => $this->unit_group,
            'issued' => $this->issued?->format('Y-m-d'),
            'issuedLabel' => $this->issued_label,
            'validLabel' => $this->valid_label,
            'assessor' => $this->assessor,
            'regBnsp' => $this->reg_bnsp,
            'tuk' => $this->tuk,
            'lsp' => $this->lsp,
            'status' => $this->status,
            'issuedByUid' => $this->issued_by_uid,
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }
}
