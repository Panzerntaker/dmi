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
            // 404 (bukan 403) supaya namespace admin tidak bisa dipetakan dari
            // beda status: web sudah 404, API harus sama.
            return response()->json([
                'message' => 'Sumber daya tidak ditemukan.',
            ], 404);
        }

        return $next($request);
    }
}
