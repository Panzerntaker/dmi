<?php

namespace App\Providers;

use App\Models\Inquiry;
use App\Models\Partner;
use App\Models\Registration;
use App\Services\BatchScheduleService;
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

        // Data institusi (memoized per-request + cached partner list, hindari query berulang tiap partial).
        View::composer(['layouts.site', 'site.*', 'partials.*'], function ($view): void {
            $view->with('dmi', $view->getData()['dmi'] ?? $this->resolvedDmiConfig());
        });

        // Badge angka pada sidebar panel admin (dihitung sekali per request).
        View::composer('admin.*', function ($view): void {
            if (! array_key_exists('adminNavCounts', $view->getData())) {
                if (! app()->bound('dmi.admin_nav_counts')) {
                    /** @var BatchScheduleService $schedule */
                    $schedule = app(BatchScheduleService::class);
                    $todayIso = $schedule->todayIso();
                    $paidRows = Registration::query()
                        ->where('status', Registration::STATUS_PAID)
                        ->get(['reg_code', 'program_id', 'program_title', 'scheme', 'batch_label', 'batch_place', 'batch_start_date', 'batch_end_date', 'status']);
                    $activeEnrolled = 0;
                    foreach ($paidRows as $row) {
                        $phase = $schedule->classifyBatchPhase($schedule->resolveRegistrationBatchDates($row), $todayIso);
                        if ($phase === 'ongoing' || $phase === 'upcoming') {
                            $activeEnrolled++;
                        }
                    }

                    app()->instance('dmi.admin_nav_counts', [
                        'pending' => Registration::query()->where('status', Registration::STATUS_PENDING)->count(),
                        'intake' => Registration::query()->whereIn('status', [Registration::STATUS_PENDING, Registration::STATUS_CONFIRMED])->count(),
                        'enrolled' => $activeEnrolled,
                        'partners' => count($this->resolvedDmiConfig()['partners']),
                        'inquiries' => Inquiry::query()->where('status', Inquiry::STATUS_NEW)->count(),
                    ]);
                }
                $view->with('adminNavCounts', app('dmi.admin_nav_counts'));
            }
            $view->with('dmi', $view->getData()['dmi'] ?? $this->resolvedDmiConfig());
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedDmiConfig(): array
    {
        if (app()->bound('dmi.resolved_config')) {
            return app('dmi.resolved_config');
        }

        $dmi = config('dmi');
        $dmi['partners'] = Partner::cachedPublicList();

        app()->instance('dmi.resolved_config', $dmi);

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
