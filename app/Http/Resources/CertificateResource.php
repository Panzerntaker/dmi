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
        // Data internal (UID penerbit, stempel waktu) hanya untuk admin yang login;
        // endpoint verifikasi publik tidak boleh membocorkannya.
        $isAdmin = $request->user() !== null && $request->user()->isAdmin();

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
            'issuedByUid' => $this->when($isAdmin, $this->issued_by_uid),
            'createdAt' => $this->when($isAdmin, optional($this->created_at)->toJSON()),
            'updatedAt' => $this->when($isAdmin, optional($this->updated_at)->toJSON()),
        ];
    }
}
