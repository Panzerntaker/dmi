<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `AdminRecord` pada src/types/domain.ts.
 */
class AdminResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uid' => $this->uid,
            'email' => $this->email,
            'label' => $this->label,
            'addedBy' => $this->added_by,
            'createdAt' => optional($this->created_at)->toJSON(),
        ];
    }
}
