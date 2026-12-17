<?php

namespace App\Http\Middleware;

use App\Services\BetterAuthSessionService;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware PoC: lindungi route /api/better-auth/* dengan sesi better-auth.
 *
 * Tanpa token / format token salah / token invalid / sesi sudah sign-out -> 401 JSON.
 * Service better-auth tidak dapat dihubungi / error upstream -> 503 JSON (fail closed).
 * Middleware/route auth lama DMI tidak disentuh.
 */
class EnsureBetterAuthSession
{
    public function __construct(private readonly BetterAuthSessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        // Token sesi better-auth: raw 32 karakter [A-Za-z0-9_-] atau signed
        // `<raw>.<signature>` (set-auth-token/bearer plugin; bisa URL-encoded).
        // Validasi format sebelum outbound HTTP agar token sampah tidak memicu introspeksi.
        if (! is_string($token)
            || strlen($token) > 200
            || ! preg_match('/^[A-Za-z0-9_-]{32}(\.[A-Za-z0-9+\/=_%.-]+)?$/', $token)) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        try {
            $auth = $this->sessions->introspect($token);
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'Authentication service unavailable.',
            ], 503);
        } catch (\Throwable) {
            return response()->json([
                'message' => 'Authentication service error.',
            ], 503);
        }

        if ($auth === null) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $request->attributes->set('better_auth.user', $auth['user']);
        $request->attributes->set('better_auth.session', $auth['session']);

        return $next($request);
    }
}
