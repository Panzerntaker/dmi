<?php

namespace App\Providers;

use App\Models\Inquiry;
use App\Models\Partner;
use App\Models\Certificate;
use App\Models\Registration;
use App\Services\BatchScheduleService;
use App\Database\ImmediateSqliteConnection;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // SQLite: mulai transaksi sebagai BEGIN IMMEDIATE supaya penulis kedua
        // MENUNGGU lewat busy_timeout, bukan langsung SQLITE_BUSY (500 pada
        // pendaftaran bersamaan). Lihat app/Database/ImmediateSqliteConnection.
        Connection::resolverFor('sqlite', static function ($pdo, $database, $prefix, array $config): ImmediateSqliteConnection {
            return new ImmediateSqliteConnection($pdo, $database, $prefix, $config);
        });
    }

    public function boot(): void
    {
        $this->configureRateLimiting();
        $this->registerBladeDirectives();

        // Nonce CSP untuk script inline di Blade: <script nonce="@cspNonce">.
        Blade::directive('cspNonce', static fn (): string => "<?php echo e(\\App\\Support\\Csp::nonce(request())); ?>");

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
        // Modal beranda memakai daftar ini: saring ke sertifikat yang ada.
        $dmi['verify_samples'] = Certificate::resolveSampleIds((array) ($dmi['verify_samples'] ?? []));

        app()->instance('dmi.resolved_config', $dmi);

        return $dmi;
    }

    /**
     * Throttle ramah VPS kecil (1-2 GB RAM) sekaligus menahan brute force & spam form.
     */
    /**
     * Directive @cspNonce -> nonce CSP per request.
     *
     * Tanpa registrasi ini, Blade mencetak atribut `nonce="@cspNonce"` secara
     * literal sehingga SEMUA script inline diblokir CSP pada deploy bersih
     * (halaman tampil tanpa JS). Compile cache yang lama sempat menutupi bug ini.
     */
    private function registerBladeDirectives(): void
    {
        Blade::directive('cspNonce', static fn (): string => "<?php echo e(\\App\\Support\\Csp::nonce(request())); ?>");
    }

    private function configureRateLimiting(): void
    {
        // Login, register, forgot-password, resend-verification.
        // Limiter berjalan SEBELUM validasi, jadi input mentah bisa berupa array
        // (mis. {"email":[...]}). Jangan pernah cast langsung ke string: itu
        // memicu "Array to string conversion" dan berakhir 500.
        RateLimiter::for('auth', function (Request $request): array {
            $email = $request->input('email');
            $byEmail = 'auth:'.(is_string($email) ? strtolower(trim($email)) : 'invalid');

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

        // Verifikasi sertifikat publik (HTML /verifikasi + JSON /api/certificates).
        // Kedua jalur WAJIB berbagi satu bucket: kalau hanya API yang dibatasi,
        // penyerang bisa berganti ke halaman HTML untuk memanen registry.
        RateLimiter::for('cert-lookup', function (Request $request): array {
            return [
                Limit::perMinute(20)->by('cert:min:'.$request->ip()),
                Limit::perHour(300)->by('cert:hour:'.$request->ip()),
            ];
        });

        // Pendaftaran peserta (web & API).
        //
        // Dua batas TERPISAH, bukan satu kunci gabungan `email+ip`:
        // - per email  -> penyerang yang berganti-ganti IP untuk satu email tetap tertahan.
        // - per IP     -> penyerang yang berganti-ganti email dari satu IP tetap tertahan.
        // Kunci gabungan gagal menutup keduanya karena setiap kombinasi baru
        // mendapat jatah sendiri.
        RateLimiter::for('registrations', function (Request $request): array {
            $email = $request->input('email');
            $byEmail = 'reg:email:'.(is_string($email) ? strtolower(trim($email)) : 'invalid');

            return [
                Limit::perHour(3)->by($byEmail),
                Limit::perHour(10)->by('reg:ip:'.$request->ip()),
                Limit::perMinute(2)->by('reg:ipmin:'.$request->ip()),
            ];
        });

        // Login: burst per IP + lockout per akun lintas IP.
        // Limiter berbasis IP SELALU bisa dikalahkan rotasi IP; yang tidak bisa
        // adalah penghitung per akun. Keduanya dipasang.
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');
            $byAccount = 'login:acct:'.(is_string($email) ? strtolower(trim($email)) : 'invalid');

            return [
                Limit::perMinute(5)->by('login:ip:'.$request->ip()),
                Limit::perMinute(5)->by($byAccount),
            ];
        });

        // Operasi tulis terautentikasi (admin & peserta).
        RateLimiter::for('api', function (Request $request) {
            return [
                $request->user()
                    ? Limit::perMinute(120)->by('uid:'.$request->user()->uid)
                    : Limit::perMinute(30)->by('ip:'.$request->ip()),
            ];
        });
    }
}
