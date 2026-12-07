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

            // Hanya token yang belum kedaluwarsa dan milik user aktif.
            if ($token !== null
                && (! $token->expires_at || $token->expires_at->isFuture())
                && $token->tokenable !== null) {
                $request->setUserResolver(static fn () => $token->tokenable);
                auth()->setUser($token->tokenable);
            }
        }

        return $next($request);
    }
}
