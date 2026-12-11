<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak JSON: `Program`.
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
            // Tanggal batch sering hanya hidup di label ("14-15 Nov 2026"),
            // kolom start_date/end_date kosong. Tanpa tanggal terstruktur klien
            // tidak bisa menyaring kohort lampau, dan server pun tidak bisa
            // menolaknya. `closed` menandai batch yang sudah selesai dan
            // dihitung oleh ProgramBatch::isFinished() — sumber yang sama dengan
            // yang dipakai Blade.
            'batches' => $this->whenLoaded('batches', function (): array {
                $schedule = app(\App\Services\BatchScheduleService::class);

                return $this->batches->map(function ($batch) use ($schedule): array {
                    $dates = $schedule->resolveBatchDates($batch) ?? [];

                    return [
                        'id' => $batch->id,
                        'label' => $batch->label,
                        'startDate' => $dates['startDate'] ?? null,
                        'endDate' => $dates['endDate'] ?? null,
                        'mode' => $batch->mode,
                        'place' => $batch->place,
                        'seats' => (int) $batch->seats,
                        'capacity' => (int) ($batch->capacity ?? 0),
                        'closed' => $batch->isFinished(),
                    ];
                })->values()->all();
            }, []),
            'active' => (bool) $this->active,
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }
}
