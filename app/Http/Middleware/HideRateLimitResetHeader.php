<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sembunyikan `X-RateLimit-Reset` dari respons.
 *
 * Header itu membocorkan epoch waktu reset, sehingga penyerang bisa
 * menjadwalkan burst tepat saat jendela pulih. `Retry-After` tetap dikirim
 * karena klien yang sopan memang butuh tahu kapan boleh mencoba lagi.
 */
class HideRateLimitResetHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->remove('X-RateLimit-Reset');

        return $response;
    }
}
