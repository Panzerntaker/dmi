<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sembunyikan header kuota yang menyesatkan.
 *
 * Aplikasi ini memakai beberapa limiter sekaligus (per email 3/jam, per IP
 * 40/jam, burst 4/menit, per akun 10/jam). Laravel hanya mengirim SATU set
 * `X-RateLimit-*`, sehingga angkanya bisa mengiklankan batas yang bukan
 * pengikat sebenarnya — klien lalu salah menghitung sisa kuota. `X-RateLimit-Reset`
 * juga membocorkan epoch sehingga burst bisa dijadwalkan tepat saat jendela pulih.
 *
 * Yang benar-benar dibutuhkan klien hanya `Retry-After`, dan itu tetap dikirim.
 */
class HideRateLimitHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
            $response->headers->remove($header);
        }

        return $response;
    }
}
