<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentikasi Sanctum OPSIONAL.
 *
 * `auth:sanctum` menolak permintaan tanpa token; middleware ini hanya mengisi
 * user bila Bearer token valid, dan membiarkan guest lewat. Dipakai pada endpoint
 * publik yang perilakunya berubah untuk pengguna login (pendaftaran peserta):
 * guest tetap boleh mendaftar, tetapi bila token valid dikirim, pendaftaran
 * harus tertaut ke uid pemilik token.
 *
 * Token tidak valid TIDAK membuat permintaan gagal — perilakunya sama dengan
 * guest, sehingga endpoint tetap bisa dipakai tanpa login.
 */
class OptionalSanctumAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            $token = PersonalAccessToken::findToken($bearer);

            // SATU sumber kebenaran expiry dengan Guard vendor Sanctum
            // (Guard::isValidAccessToken): batas global `sanctum.expiration`
            // dari `created_at` BERLAKU di sini juga, bukan hanya `expires_at`
            // eksplisit. Tanpa cek ini token global-expired (mis. >7 hari)
            // ditolak 401 di semua endpoint `auth:sanctum` tetapi tetap
            // menautkan POST /api/registrations (OPFOR80-04). Token expired
            // (global maupun eksplisit) = diperlakukan sebagai guest.
            $expiration = config('sanctum.expiration');
            $withinGlobalExpiry = ! $expiration
                || ($token !== null
                    && $token->created_at !== null
                    && $token->created_at->gt(now()->subMinutes($expiration)));

            // Hanya token yang belum kedaluwarsa dan milik user aktif.
            $tokenable = $token?->tokenable;
            $notDisabled = ! ($tokenable instanceof \App\Models\User && $tokenable->isDisabled());

            if ($token !== null
                && $withinGlobalExpiry
                && (! $token->expires_at || $token->expires_at->isFuture())
                && $tokenable !== null
                && $notDisabled) {
                // wave-17 H1-T7: tempel token seperti Guard vendor agar
                // currentAccessToken()/tokenCan() konsisten di handler.
                $request->setUserResolver(static fn () => $token->tokenable->withAccessToken($token));
                auth()->setUser($token->tokenable->withAccessToken($token));
            }
        }

        return $next($request);
    }
}
