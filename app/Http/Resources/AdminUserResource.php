<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak JSON ringkas akun peserta untuk admin API (`/api/users`).
 */
class AdminUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uid' => (string) $this->uid,
            'email' => (string) $this->email,
            'displayName' => (string) $this->display_name,
            'role' => (string) $this->role,
            'emailVerified' => $this->email_verified_at !== null,
            'disabled' => $this->disabled_at !== null,
            'disabledAt' => $this->disabled_at?->toIso8601String(),
            'disabledReason' => (string) $this->disabled_reason,
            'registrationsCount' => (int) ($this->registrations_count ?? 0),
            'paidRegistrationsCount' => (int) ($this->paid_registrations_count ?? 0),
            'holdingRegistrationsCount' => (int) ($this->holding_registrations_count ?? 0),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
