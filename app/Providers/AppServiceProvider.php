<?php

namespace App\Providers;

use App\Models\Inquiry;
use App\Models\Registration;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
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

        // Data institusi dibagikan ke SEMUA view (termasuk section anak Blade)
        // sehingga template tidak perlu mendeklarasikan ulang di setiap file.
        View::composer(['layouts.site', 'site.*', 'partials.*'], function ($view): void {
            $view->with('dmi', $view->getData()['dmi'] ?? config('dmi'));
        });

        // Badge angka pada sidebar panel admin (menunggu verifikasi & pesan masuk baru).
        View::composer('admin.*', function ($view): void {
            if (! array_key_exists('adminNavCounts', $view->getData())) {
                $view->with('adminNavCounts', [
                    'pending' => Registration::query()->where('status', Registration::STATUS_PENDING)->count(),
                    'inquiries' => Inquiry::query()->where('status', Inquiry::STATUS_NEW)->count(),
                ]);
            }
            $view->with('dmi', $view->getData()['dmi'] ?? config('dmi'));
        });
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
