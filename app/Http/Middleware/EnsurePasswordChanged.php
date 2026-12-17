<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paksa pengguna yang masih memakai kata sandi sementara dari admin untuk
 * mengganti kata sandinya lebih dulu.
 *
 * Selama `must_change_password = true`, hanya area akun dan logout yang
 * boleh diakses. Request tamu dibiarkan lewat agar middleware `auth`
 * menangani redirect ke halaman masuk seperti biasa.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->mustChangePassword()) {
            return $next($request);
        }

        // API tidak memakai grup web; bila suatu saat dipasang global jangan
        // memutus respons JSON-nya.
        if ($request->is('api/*')) {
            return $next($request);
        }

        if ($this->allowed($request)) {
            return $next($request);
        }

        return redirect()
            ->route('account')
            ->with('status', 'Kata sandi Anda masih berupa kata sandi sementara. Ubah kata sandi terlebih dahulu sebelum melanjutkan.');
    }

    /**
     * Area yang tetap boleh dipakai agar pengguna bisa mengganti sandi
     * (termasuk logout) dan, bila verifikasi email sedang ditegakkan,
     * menyelesaikan verifikasi tanpa terjebak loop redirect /akun <-> /email.
     */
    private function allowed(Request $request): bool
    {
        return $request->routeIs(
            'account',
            'account.password',
            'account.cancel',
            'account.link',
            'logout',
            'verification.notice',
            'verification.verify',
            'verification.send'
        )
            || $request->is('akun')
            || $request->is('akun/*')
            || $request->is('keluar')
            || $request->is('email/*');
    }
}
