<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak JSON Mitra Institusi (identik PartnerInstitution di src/types/domain.ts).
 *
 * @mixin \App\Models\Partner
 */
class PartnerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'no' => $this->no,
            'name' => $this->name,
            'shortCode' => $this->short_code,
            'kind' => $this->kind,
            'logoUrl' => $this->logo_url,
        ];
    }
}
