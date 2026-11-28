<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga panel admin untuk rute web (session auth).
 *
 * Beda dengan EnsureAdmin (API) yang membalas JSON 401/403, middleware ini
 * mengarahkan tamu ke halaman masuk dan menolak user non-admin dengan 403 HTML.
 */
class EnsureAdminWeb
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $listed = Admin::query()
            ->where('email', $user->email)
            ->orWhere('uid', $user->uid)
            ->exists();

        abort_unless($user->isAdmin() && $listed, 403, 'Akses panel admin hanya untuk administrator TUK-2121-067.');

        return $next($request);
    }
}
