<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * I-01: matikan seluruh rute PoC better-auth (/api/better-auth/*) kecuali
 * flag config better_auth.routes_enabled bernilai true.
 *
 * Respons 404 diseragamkan dengan NotFoundHttpException API agar keberadaan
 * rute PoC tidak bocor saat dinonaktifkan. Nilai flag dibaca saat request
 * (bukan saat boot) supaya test/feature toggle bisa mengubah config runtime.
 */
class EnsureBetterAuthRoutesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('better_auth.routes_enabled', false)) {
            return response()->json(['message' => 'Sumber daya tidak ditemukan.'], 404);
        }

        return $next($request);
    }
}
