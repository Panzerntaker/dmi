<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sembunyikan permukaan API admin dari klien anonim.
 *
 * Router Laravel menjawab OPTIONS dengan header `Allow`, dan method yang tidak
 * terdaftar dijawab 405 + daftar method — keduanya SEBELUM otorisasi. Akibatnya
 * pengunjung anonim bisa memetakan method tiap endpoint admin meski GET-nya 401.
 * Middleware ini menjawab 404 untuk OPTIONS pada namespace admin (405 ditangani
 * di exception handler).
 */
class HideAdminApiSurface
{
    /** Prefix API yang seluruh/selain GET-nya hanya untuk admin. */
    public const ADMIN_PREFIXES = [
        'api/admins',
        'api/users',
        'api/inquiries',
        'api/certificates',
        'api/programs',
        'api/partners',
        'api/registrations',
    ];

    public static function isAdminApiPath(string $path): bool
    {
        $path = ltrim($path, '/');

        foreach (self::ADMIN_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS') && self::isAdminApiPath($request->path())) {
            return response()->json(['message' => 'Sumber daya tidak ditemukan.'], 404);
        }

        return $next($request);
    }
}
