<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kontrak: `AuthUser` pada src/types/domain.ts.
 */
class AuthUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uid' => $this->uid,
            'email' => $this->email,
            'displayName' => $this->display_name,
            'role' => $this->role,
            'emailVerified' => $this->email_verified_at !== null,
        ];
    }
}
