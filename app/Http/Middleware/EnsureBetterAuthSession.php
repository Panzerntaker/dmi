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
 * Tanpa token / token invalid / sesi sudah sign-out -> 401 JSON.
 * Service better-auth tidak dapat dihubungi -> 503 JSON (fail closed).
 * Middleware/route auth lama DMI tidak disentuh.
 */
class EnsureBetterAuthSession
{
    public function __construct(private readonly BetterAuthSessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! is_string($token) || trim($token) === '') {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        try {
            $auth = $this->sessions->introspect(trim($token));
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
