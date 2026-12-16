<?php

namespace App\Http\Middleware;

use App\Support\Csp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers untuk seluruh respons (HTML SPA maupun JSON API).
 *
 * CSP memakai nonce per request (lihat App\Support\Csp) sehingga script inline
 * yang sah tetap berjalan tanpa 'unsafe-inline'. 'unsafe-eval' sudah dihapus:
 * tidak ada bundel Vite/jsPDF yang membutuhkannya di sisi server-rendered.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Csp::nonce($request);

        if ($request->isSecure()) {
            // Cookie sesi/XSRF diberi flag Secure saat permintaan datang lewat
            // HTTPS (termasuk di belakang reverse proxy/tunnel yang mengirim
            // X-Forwarded-Proto). Akses HTTP langsung di LAN tetap berfungsi.
            config(['session.secure' => true]);
        }

        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Permitted-Cross-Domain-Policies' => 'none',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];

        if ($request->isSecure()) {
            $headers['Cross-Origin-Opener-Policy'] = 'same-origin';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->is('api/*')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            // TODO100 #42: daftar program publik boleh di-cache singkat;
            // sisanya (termasuk varian seats live tak bertanda) tetap no-store.
            if ($request->isMethod('GET') && $request->is('api/programs')
                && $response->headers->has('X-Public-Cache')
            ) {
                $response->headers->remove('X-Public-Cache');
            } else {
                $response->headers->set('Cache-Control', 'no-store, private');
            }
        } else {
            $response->headers->set(
                'Content-Security-Policy',
                "default-src 'self'; "
                ."script-src 'self' 'nonce-{$nonce}' https://challenges.cloudflare.com; "
                ."style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
                ."img-src 'self' data: blob: https:; "
                ."font-src 'self' data: https://fonts.gstatic.com; "
                ."connect-src 'self' https://challenges.cloudflare.com; "
                ."frame-src 'self' https://challenges.cloudflare.com; "
                ."worker-src 'self'; "
                ."object-src 'none'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'"
            );

            // Halaman ber-sesi / memuat data pribadi tidak boleh tersimpan di
            // cache bersama, proxy, maupun disk browser.
            if ($request->is('masuk', 'daftar-akun', 'lupa-password', 'reset-password', 'reset-password/*', 'email/*', 'akun', 'akun/*', 'admin', 'admin/*', 'verifikasi', 'privasi', 'ketentuan')) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
