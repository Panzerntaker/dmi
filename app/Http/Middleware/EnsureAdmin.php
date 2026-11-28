<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menolak akses endpoint admin bila user tidak berperan `admin`
 * atau emailnya tidak lagi terdaftar di tabel `admins`.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return response()->json([
                'message' => 'Autentikasi diperlukan untuk mengakses sumber daya ini.',
            ], 401);
        }

        $isListedAdmin = \App\Models\Admin::query()
            ->where('email', $user->email)
            ->orWhere('uid', $user->uid)
            ->exists();

        if (! $user->isAdmin() || ! $isListedAdmin) {
            return response()->json([
                'message' => 'Akses ditolak. Endpoint ini hanya untuk administrator TUK.',
            ], 403);
        }

        return $next($request);
    }
}
