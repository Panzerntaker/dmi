<?php

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        // Reverse proxy di depan nginx (Cloudflare quick tunnel) mengirim
        // X-Forwarded-Proto=https; tanpa ini asset()/url() mencetak http://
        // dan browser memblokir CSS sebagai mixed content.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'admin' => App\Http\Middleware\EnsureAdmin::class,
            'admin.web' => App\Http\Middleware\EnsureAdminWeb::class,
        ]);

        // API murni stateless: autentikasi HANYA lewat Bearer token Sanctum.
        // $middleware->statefulApi() sengaja TIDAK dipakai — middleware itu
        // memasang EnsureFrontendRequestsAreStateful pada grup `api`, sehingga
        // request SPA yang membawa cookie session dipaksa lewat jalur stateful
        // dan berakhir 419 CSRF token mismatch. CSRF hanya berlaku pada grup
        // `web` (form Blade yang memang mengirim @csrf).
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Seluruh respons API wajib JSON (kontrak frontend memeriksa status + body).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Sesi tidak valid atau sudah berakhir. Silakan masuk kembali.',
                ], 401);
            }

            return null;
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], $e->status);
            }

            return null;
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Sumber daya tidak ditemukan.',
                ], 404);
            }

            return null;
        });
    })->create();
