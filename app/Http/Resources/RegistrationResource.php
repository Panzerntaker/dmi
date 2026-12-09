<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak JSON: `Registration`.
 */
class RegistrationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Catatan admin adalah memo internal (mis. status penagihan, hasil
        // verifikasi berkas). Hanya administrator yang boleh melihatnya;
        // peserta cukup melihat status pendaftarannya sendiri.
        $viewer = $request->user();
        // Gerbang yang sama dengan EnsureAdmin: role admin DAN baris allowlist
        // ber-uid sama. Dulu hanya kolom role, sehingga akun ber-role admin
        // tanpa baris allowlist melihat memo internal (`adminNote`).
        $isAdmin = $viewer instanceof \App\Models\User && \App\Models\Admin::grantsAdmin($viewer);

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
            'adminNote' => $this->when($isAdmin, $this->admin_note),
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }
}
