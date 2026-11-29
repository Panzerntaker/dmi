<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `Program` pada src/types/domain.ts.
 * Seluruh key WAJIB camelCase identik dengan interface TypeScript.
 */
class ProgramResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'regCode' => $this->reg_code,
            'title' => $this->title,
            'scheme' => $this->scheme,
            'schemeLabel' => $this->scheme_label,
            'schemeCode' => $this->scheme_code,
            'cat' => $this->cat,
            'catLabel' => $this->cat_label,
            'price' => (int) $this->price,
            'feeUji' => (int) $this->fee_uji,
            'feeLatih' => (int) $this->fee_latih,
            'jp' => (int) $this->jp,
            'unitGroup' => $this->unit_group,
            'audience' => $this->audience,
            'outcome' => $this->outcome,
            'delivery' => $this->delivery,
            'req' => array_values($this->requirements_json ?? []),
            'units' => array_values($this->units_json ?? []),
            'curriculum' => array_values($this->curriculum_json ?? []),
            'batches' => $this->whenLoaded('batches', fn () => $this->batches->map(fn ($batch) => array_filter([
                'label' => $batch->label,
                'startDate' => $batch->start_date,
                'endDate' => $batch->end_date,
                'mode' => $batch->mode,
                'place' => $batch->place,
                'seats' => (int) $batch->seats,
            ], static fn ($v) => $v !== null))->values()->all(), []),
            'active' => (bool) $this->active,
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }
}
