<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menolak akses endpoint admin bila user tidak berperan `admin`
 * atau uid-nya tidak terdaftar di tabel `admins`.
 *
 * Otoritas uid-authoritative: pencocokan email TIDAK diterima (lihat
 * Admin::grantsAdmin()). Email di tabel `admins` hanya informasi.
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

        // Allowlist IP yang sama dengan panel web (TODO100 #19, F-13):
        // dulu API admin lolos dari IP mana pun. Hanya ditegakkan bila
        // allowlist diisi; kosong = perilaku lama (tanpa batas IP).
        $allowlist = config('dmi.admin_ip_allowlist', []);
        if ($allowlist !== [] && ! in_array($request->ip(), $allowlist, true)) {
            Log::warning('admin.ip_denied', ['uid' => $user->uid, 'ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json(['message' => 'Sumber daya tidak ditemukan.'], 404);
        }

        if (! Admin::grantsAdmin($user)) {
            // 404 (bukan 403) supaya namespace admin tidak bisa dipetakan dari
            // beda status: web sudah 404, API harus sama.
            return response()->json([
                'message' => 'Sumber daya tidak ditemukan.',
            ], 404);
        }

        return $next($request);
    }
}
