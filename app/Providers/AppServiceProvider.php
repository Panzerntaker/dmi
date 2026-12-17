<?php

namespace App\Providers;

use App\Models\Inquiry;
use App\Models\Partner;
use App\Models\Certificate;
use App\Models\Registration;
use App\Services\BatchScheduleService;
use App\Support\LoginLockout;
use App\Database\ImmediateSqliteConnection;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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

        // SEC/audit: tautan bertanda tangan (verifikasi email/reset) tidak boleh
        // dibangun dari header Host request; pakai origin publik APP_URL.
        $appUrl = trim((string) config('app.url'));
        if ($appUrl !== '') {
            URL::forceRootUrl(rtrim($appUrl, '/'));
            $scheme = parse_url($appUrl, PHP_URL_SCHEME);
            if ($scheme === 'http' || $scheme === 'https') {
                URL::forceScheme($scheme);
            }
        }

        // DMI tidak memakai Tailwind; view pagination default Laravel
        // (class w-5/h-5) membuat ikon panah raksasa di panel admin.
        Paginator::defaultView('pagination.dmi');
        Paginator::defaultSimpleView('pagination.dmi');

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
                    // TODO100 #65 (wave-11): agregat tergrup per batch+rentang tanggal
                    // menggantikan full-row get() semua paid (skala besar = memori).
                    // resolveRegistrationBatchDates hanya membaca kolom-kolom ini.
                    $paidGroups = Registration::query()
                        ->where('status', Registration::STATUS_PAID)
                        ->selectRaw('program_id, program_title, scheme, batch_label, batch_place, batch_start_date, batch_end_date, COUNT(*) AS c')
                        ->groupBy('program_id', 'program_title', 'scheme', 'batch_label', 'batch_place', 'batch_start_date', 'batch_end_date')
                        ->get();
                    $activeEnrolled = 0;
                    foreach ($paidGroups as $row) {
                        $phase = $schedule->classifyBatchPhase($schedule->resolveRegistrationBatchDates($row), $todayIso);
                        if ($phase === 'ongoing' || $phase === 'upcoming') {
                            $activeEnrolled += (int) $row->c;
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
            $user = $request->user();

            // wave-13: endpoint terautentikasi tanpa email (logout,
            // resend-verification) jangan berbagi bucket global
            // `auth:invalid` — satu pengguna menghabiskan jatah semua.
            // Pakai uid bila login, else IP (tetap per-klien, tak pernah global).
            if ($user !== null) {
                $bySubject = 'auth:uid:'.$user->uid;
            } elseif (is_string($email) && trim($email) !== '') {
                $bySubject = 'auth:'.strtolower(trim($email));
            } else {
                $bySubject = 'auth:ip:'.(string) $request->ip();
            }

            return [
                Limit::perMinute(10)->by($request->ip()),
                Limit::perMinute(5)->by($bySubject),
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
            // W35-SEC-03: kanonikalisasi gmail/googlemail untuk bucket saja —
            // varian dot/plus mailbox yang sama berbagi jatah per-email yang sama.
            if (is_string($email) && preg_match('/^([^@\s]+)@(gmail\.com|googlemail\.com)$/i', trim($email), $m) === 1) {
                $local = strtolower($m[1]);
                $plusAt = strpos($local, '+');
                if ($plusAt !== false) {
                    $local = substr($local, 0, $plusAt);
                }
                $email = str_replace('.', '', $local).'@gmail.com';
            }
            // Bucket = normalizeEmail (NFKC/fullwidth/case) supaya varian unicode mailbox sama berbagi jatah; gmail sudah dikanonikalisasi di atas.
            $byEmail = 'reg:email:'.(is_string($email) && trim($email) !== '' ? LoginLockout::normalizeEmail($email) : 'ip:'.(string) $request->ip());

            // Kuota per IP dulu 10/jam dengan jendela bergulir: di balik NAT
            // sekolah/kantor satu pengguna bisa memblokir pendaftaran seluruh
            // organisasi sampai ~1 jam. Sekarang 40/jam (burst 4/menit) plus
            // jalur khusus untuk IP institusi di allowlist.
            $ip = $request->ip();
            $allowlisted = in_array($ip, (array) config('dmi.registration_ip_allowlist', []), true);

            $limits = [
                Limit::perHour(3)->by($byEmail),
            ];

            if ($allowlisted) {
                $limits[] = Limit::perHour(200)->by('reg:ip:'.$ip);
                $limits[] = Limit::perMinute(10)->by('reg:ipmin:'.$ip);
            } else {
                $limits[] = Limit::perHour(40)->by('reg:ip:'.$ip);
                $limits[] = Limit::perMinute(4)->by('reg:ipmin:'.$ip);
            }

            // Pemilik akun punya jatah sendiri, supaya satu akun tidak bisa
            // menghabiskan kuota IP bersama.
            $user = $request->user();
            if ($user !== null) {
                $limits[] = Limit::perHour(10)->by('reg:uid:'.$user->uid);
            }

            return $limits;
        });

        RateLimiter::for('registration-challenge', function (Request $request): array {
            $ip = (string) $request->ip();
            $allowlisted = in_array($ip, (array) config('dmi.registration_ip_allowlist', []), true);
            $limits = [
                Limit::perMinute($allowlisted ? 30 : 10)->by('regchal:ipmin:'.$ip),
                Limit::perHour($allowlisted ? 1000 : 120)->by('regchal:ip:'.$ip),
            ];
            $user = $request->user();
            if ($user !== null) {
                $limits[] = Limit::perMinute(10)->by('regchal:uidmin:'.$user->uid);
                $limits[] = Limit::perHour(60)->by('regchal:uid:'.$user->uid);
            }
            return $limits;
        });

        // Penautan pendaftaran tamu lewat kode: kode baru tidak bisa ditebak,
        // tetapi kode LAMA (4 digit) masih ada di database. Batasi percobaan
        // per akun dan per IP supaya kode lama tidak bisa dienumerasi.
        RateLimiter::for('account-link', function (Request $request): array {
            $limits = [
                Limit::perMinute(5)->by('link:ip:'.$request->ip()),
                Limit::perHour(20)->by('link:ip:'.$request->ip()),
            ];

            $user = $request->user();
            if ($user !== null) {
                $limits[] = Limit::perHour(5)->by('link:uid:'.$user->uid);
            }

            return $limits;
        });

        // Operasi tulis admin yang sensitif (mis. setel kata sandi sementara).
        // Sengaja ketat: endpoint ini mengubah kredensial akun lain, jadi
        // penyalahgunaan token admin yang dicuri harus cepat terlihat.
        RateLimiter::for('admin-write', function (Request $request): array {
            $limits = [
                Limit::perMinute(10)->by('adminw:ip:'.$request->ip()),
            ];

            $user = $request->user();
            if ($user !== null) {
                $limits[] = Limit::perMinute(20)->by('adminw:uid:'.$user->uid);
            }

            return $limits;
        });

        // Login: burst per IP saja.
        //
        // Limiter per AKUN tidak dipasang di sini karena ia tidak bisa
        // membedakan percobaan salah dari yang benar: lima salah ketik milik
        // penyerang akan menghabiskan kuota akun dan menolak pemiliknya.
        // Perlindungan brute force per akun dipegang App\Support\LoginLockout
        // (satu kunci untuk web DAN API), yang HANYA menghitung kredensial
        // salah dan, sejak AUTH380-06, menolak SEMUA kata sandi selama kunci
        // aktif — termasuk yang benar — supaya tidak ada oracle 200-vs-429.
        RateLimiter::for('login', function (Request $request): array {
            return [
                // 10/menit per IP (bukan 5): cukup untuk salah ketik wajar di
                // balik NAT sekolah/kantor, tetap membatasi burst.
                Limit::perMinute(10)->by('login:ip:'.$request->ip()),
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

        // PoC better-auth (additive): ping publik ringan, /me ketat per IP.
        RateLimiter::for('better-auth-ping', function (Request $request): array {
            return [
                Limit::perMinute(60)->by('betterauth:ping:'.$request->ip()),
            ];
        });

        RateLimiter::for('better-auth-me', function (Request $request): array {
            return [
                Limit::perMinute(30)->by('betterauth:me:'.$request->ip()),
            ];
        });
    }
}
