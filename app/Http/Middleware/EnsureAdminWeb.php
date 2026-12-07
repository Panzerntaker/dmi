<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga panel admin untuk rute web (session auth).
 *
 * Tamu diarahkan ke halaman masuk. Pengguna yang sudah login tetapi bukan admin
 * mendapat 404 (bukan 403) supaya keberadaan rute /admin tidak bisa dipetakan.
 */
class EnsureAdminWeb
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        // Allowlist IP opsional (ADMIN_IP_ALLOWLIST=1.2.3.4,5.6.7.8) untuk panel admin.
        $allowlist = config('dmi.admin_ip_allowlist', []);
        if ($allowlist !== [] && ! in_array($request->ip(), $allowlist, true)) {
            Log::warning('admin.ip_denied', ['uid' => $user->uid, 'ip' => $request->ip(), 'path' => $request->path()]);

            abort(404);
        }

        $listed = Admin::query()
            ->where('email', $user->email)
            ->orWhere('uid', $user->uid)
            ->exists();

        if (! ($user->isAdmin() && $listed)) {
            Log::warning('admin.access_denied', ['uid' => $user->uid, 'ip' => $request->ip(), 'path' => $request->path()]);

            abort(404);
        }

        return $next($request);
    }
}
