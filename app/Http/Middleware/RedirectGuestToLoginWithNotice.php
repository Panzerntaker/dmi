<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RedirectGuestToLoginWithNotice
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->expectsJson()) {
            return $next($request);
        }

        if ($request->user() === null
            && in_array($request->path(), ['daftar', 'daftar/captcha'], true)) {
            return redirect()->guest(route('login'))->with('status', 'Masuk dulu untuk mendaftar.');
        }
        return $next($request);
    }
}
