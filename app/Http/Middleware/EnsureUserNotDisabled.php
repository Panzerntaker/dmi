<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tolak request yang membawa sesi/token milik akun yang sudah dinonaktifkan.
 */
class EnsureUserNotDisabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isDisabled()) {
            return $next($request);
        }

        if (method_exists($user, 'tokens')) {
            $user->tokens()->delete();
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'message' => 'Akun ini telah dinonaktifkan oleh administrator.',
            ], 403);
        }

        $guard = Auth::guard('web');
        if (method_exists($guard, 'viaRemember') && $guard->viaRemember()) {
            $user->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();
        }
        if (method_exists($guard, 'logout')) {
            $guard->logout();
        }
        Auth::forgetGuards();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('login')->withErrors([
            'email' => 'Akun Anda telah dinonaktifkan oleh administrator.',
        ]);
    }
}
