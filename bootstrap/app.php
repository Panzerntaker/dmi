<?php

use App\Http\Middleware\LogWebTraffic;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api',
        then: function (): void {
            // Terpisah dari grup `web` agar probe /up tidak membuat sesi/cookie atau memicu auth/CSRF.
            \Illuminate\Support\Facades\Route::get('/up', function (): \Illuminate\Http\Response {
                try {
                    \Illuminate\Support\Facades\DB::connection()->getPdo();
                } catch (\Throwable) {
                    return response('unavailable', 503, [
                        'Content-Type' => 'text/plain; charset=utf-8',
                        'Cache-Control' => 'no-store, private',
                        'X-Robots-Tag' => 'noindex, nofollow',
                    ]);
                }

                return response('ok', 200, [
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'Cache-Control' => 'no-store, private',
                    'X-Robots-Tag' => 'noindex, nofollow',
                ]);
            })->middleware('throttle:60,1')->name('up');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Paling luar: bisa menghapus header yang ditambahkan lapisan dalam.
        $middleware->prepend(\App\Http\Middleware\HideRateLimitHeaders::class);
        $middleware->prepend(\App\Http\Middleware\HideAdminApiSurface::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->append(LogWebTraffic::class);

        // Proxy (nginx/cloudflared) dipercaya HANYA untuk X-Forwarded-Proto.
        // Header X-Forwarded-For TIDAK dipercaya: nginx sudah menerjemahkan
        // CF-Connecting-IP lewat real_ip, jadi alamat IP klien tidak bisa
        // dipalsukan untuk melewati throttle/login lockout/allowlist admin.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_PROTO);

        // S-06: allowlist Host persis (tanpa wildcard/subdomain). TrustHosts
        // Laravel menyetel Symfony trusted hosts; nilai dibaca saat request
        // dari config yang dibangun config/trusted_hosts.php. Bawaan:
        // host APP_URL, localhost, 127.0.0.1, [::1], 100.79.26.53, ditambah
        // env TRUSTED_HOSTS (mis. host Cloudflare tunnel publik).
        $middleware->trustHosts(
            at: static fn (): array => (array) config('trusted_hosts.hosts', []),
            subdomains: false,
        );

        // Sesi web diikat ke hash kata sandi saat ini. Tanpa ini, mengganti
        // kata sandi (reset mandiri atau setel-dari-panel-admin) TIDAK mematikan
        // sesi/perangkat lain: cookie sesi lama tetap terautentikasi sampai
        // kedaluwarsa, dan cookie remember-me lama bisa menghidupkan sesi baru.
        // Middleware Laravel ini membandingkan `password_hash_web` di sesi
        // dengan hash user sekarang, lalu logout bila berbeda.
        $middleware->priority([
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \App\Http\Middleware\RedirectGuestToLoginWithNotice::class,
            \Illuminate\Auth\Middleware\Authenticate::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ]);

        $middleware->appendToGroup('web', App\Http\Middleware\BindSessionToPassword::class);
        $middleware->appendToGroup('web', App\Http\Middleware\EnsureUserNotDisabled::class);
        $middleware->appendToGroup('web', App\Http\Middleware\EnsurePasswordChanged::class);

        $middleware->alias([
            'admin' => App\Http\Middleware\EnsureAdmin::class,
            'admin.web' => App\Http\Middleware\EnsureAdminWeb::class,
            'audit.admin' => App\Http\Middleware\AuditAdminAction::class,
            'auth.sanctum.optional' => App\Http\Middleware\OptionalSanctumAuth::class,
            // `verified.if_enforced` — bukan `verified` bawaan. Verifikasi hanya
            // ditegakkan bila mailer benar-benar mengirim email; lihat
            // EnsureEmailVerifiedWhenEnforced.
            'verified.if_enforced' => App\Http\Middleware\EnsureEmailVerifiedWhenEnforced::class,
            'guest.notice' => App\Http\Middleware\RedirectGuestToLoginWithNotice::class,
            // Kemampuan token Sanctum (OPFOR120-01): rute admin API wajib
            // abilities `admin`/`*`; token sempit milik admin ditolak 403.
            'token.ability' => App\Http\Middleware\EnsureTokenAbility::class,
            'not.disabled' => App\Http\Middleware\EnsureUserNotDisabled::class,
            // PoC better-auth (additive): validasi sesi lewat service Node/TS.
            'better.auth' => App\Http\Middleware\EnsureBetterAuthSession::class,
            // I-01: rute PoC /api/better-auth/* gated oleh flag config.
            'better.auth.enabled' => App\Http\Middleware\EnsureBetterAuthRoutesEnabled::class,
        ]);

        // API murni stateless: autentikasi HANYA lewat Bearer token Sanctum.
        // $middleware->statefulApi() sengaja TIDAK dipakai — middleware itu
        // memasang EnsureFrontendRequestsAreStateful pada grup `api`, sehingga
        // request SPA yang membawa cookie session dipaksa lewat jalur stateful
        // dan berakhir 419 CSRF token mismatch. CSRF hanya berlaku pada grup
        // `web` (form Blade yang memang mengirim @csrf).
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 405 + header Allow dipancarkan sebelum autentikasi. Untuk namespace
        // admin, balas 404 seragam agar method tiap route tidak bisa dipetakan.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, $request) {
            if (\App\Http\Middleware\HideAdminApiSurface::isAdminApiPath($request->path())) {
                return response()->json(['message' => 'Sumber daya tidak ditemukan.'], 404);
            }

            // Selain namespace admin: tetap 405, tetapi tanpa nama route,
            // daftar method, dan tanpa header Allow. Pesan bawaan Laravel
            // ("The PUT method is not supported for route api/programs.
            // Supported methods: …") membocorkan peta route ke anonim.
            $response = $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => 'Metode tidak didukung untuk sumber daya ini.'], 405)
                : response('Metode tidak didukung untuk sumber daya ini.', 405, ['Content-Type' => 'text/plain; charset=utf-8']);

            $response->headers->remove('Allow');

            return $response;
        });

        // Seluruh respons API wajib JSON (kontrak frontend memeriksa status + body).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $request->is('api/*')
                        ? 'Sesi tidak valid atau sudah berakhir. Silakan masuk kembali.'
                        : 'Unauthenticated.',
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

        // R2-03: 429 dari middleware throttle tidak boleh membawa pesan/stack
        // exception internal walau APP_DEBUG lokal true. Respons tetap JSON
        // untuk API dan teks polos untuk web, dengan Retry-After apa adanya.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            $headers = $e->getHeaders();
            if (! array_key_exists('Retry-After', $headers)) {
                $headers['Retry-After'] = '60';
            }
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Terlalu banyak permintaan. Coba lagi nanti.',
                ], $e->getStatusCode(), $headers);
            }

            return response('Terlalu banyak permintaan. Coba lagi nanti.', $e->getStatusCode(), $headers + [
                'Content-Type' => 'text/plain; charset=utf-8',
            ]);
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
