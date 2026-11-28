<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `Inquiry` pada src/types/domain.ts.
 */
class InquiryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->full_name,
            'email' => $this->email,
            'topic' => $this->topic,
            'message' => $this->message,
            'status' => $this->status,
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }
}
