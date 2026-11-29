<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `Registration` pada src/types/domain.ts.
 */
class RegistrationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'regCode' => $this->reg_code,
            'userId' => (string) $this->user_uid,
            'programId' => $this->program_id,
            'programTitle' => $this->program_title,
            'scheme' => $this->scheme,
            'batchLabel' => $this->batch_label,
            'batchPlace' => $this->batch_place,
            'batchStartDate' => $this->batch_start_date,
            'batchEndDate' => $this->batch_end_date,
            'name' => $this->full_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'affiliation' => $this->affiliation,
            'totalPrice' => (int) $this->total_price,
            'status' => $this->status,
            'adminNote' => $this->admin_note,
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }
}
