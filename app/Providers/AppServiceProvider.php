<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Throttle ramah VPS kecil (1-2 GB RAM) sekaligus menahan brute force & spam form.
     */
    private function configureRateLimiting(): void
    {
        // Login, register, forgot-password, resend-verification.
        RateLimiter::for('auth', function (Request $request): array {
            $byEmail = 'auth:'.strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(10)->by($request->ip()),
                Limit::perMinute(5)->by($byEmail),
            ];
        });

        // Form publik (pendaftaran peserta, kontak admisi).
        RateLimiter::for('public-forms', function (Request $request): array {
            return [
                Limit::perMinute(6)->by($request->ip()),
                Limit::perHour(60)->by($request->ip()),
            ];
        });

        // Operasi tulis terautentikasi (admin & peserta).
        RateLimiter::for('api', function (Request $request): Limit {
            return $request->user()
                ? Limit::perMinute(120)->by('uid:'.$request->user()->uid)
                : Limit::perMinute(30)->by('ip:'.$request->ip());
        });
    }
}
