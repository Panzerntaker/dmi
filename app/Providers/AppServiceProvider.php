<?php

namespace App\Providers;

use App\Models\Inquiry;
use App\Models\Partner;
use App\Models\Registration;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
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

        // Data institusi (beserta daftar mitra live dari tabel partners) dibagikan ke SEMUA view.
        View::composer(['layouts.site', 'site.*', 'partials.*'], function ($view): void {
            $view->with('dmi', $view->getData()['dmi'] ?? $this->resolvedDmiConfig());
        });

        // Badge angka pada sidebar panel admin (menunggu verifikasi, mitra & pesan masuk baru).
        View::composer('admin.*', function ($view): void {
            if (! array_key_exists('adminNavCounts', $view->getData())) {
                $view->with('adminNavCounts', [
                    'pending' => Registration::query()->where('status', Registration::STATUS_PENDING)->count(),
                    'partners' => Schema::hasTable('partners') ? Partner::query()->count() : count(config('dmi.partners', [])),
                    'inquiries' => Inquiry::query()->where('status', Inquiry::STATUS_NEW)->count(),
                ]);
            }
            $view->with('dmi', $view->getData()['dmi'] ?? $this->resolvedDmiConfig());
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedDmiConfig(): array
    {
        $dmi = config('dmi');

        if (Schema::hasTable('partners')) {
            $rows = Partner::query()->orderBy('sort_order')->orderBy('no')->get();
            if ($rows->isNotEmpty()) {
                $dmi['partners'] = $rows->map(fn (Partner $p): array => [
                    'id' => $p->id,
                    'no' => $p->no,
                    'shortCode' => $p->short_code,
                    'name' => $p->name,
                    'scope' => $p->kind,
                    'logo' => $p->logo_url,
                ])->all();
            }
        }

        return $dmi;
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
