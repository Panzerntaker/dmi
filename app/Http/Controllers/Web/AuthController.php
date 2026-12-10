<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Registration;
use App\Models\User;
use App\Rules\EmailDomainResolves;
use App\Rules\NotDisposableEmail;
use App\Rules\GmailAccountEmail;
use App\Rules\NotReservedEmail;
use App\Services\SeatQuotaService;
use App\Support\LoginLockout;
use App\Support\PasswordResetAvailability;
use App\Support\ResponseFloor;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Validated;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Autentikasi web berbasis session untuk peserta umum maupun administrator.
 *
 * Admin diarahkan ke Panel Admin (/admin), sedangkan peserta diarahkan ke
 * Portal Akun & Pendaftaran (/akun).
 */
class AuthController extends Controller
{
    /** @var float|null Waktu mulai forgot; dipakai pad terminate OPFOR80-05. */
    private ?float $forgotStartedAt = null;

    public function create(Request $request, PasswordResetAvailability $resetAvailability): View
    {
        $tab = $request->query('tab') === 'register' ? 'register' : 'login';

        return view('auth.login', [
            'initialTab' => $tab,
            'resetAvailable' => $resetAvailability->isAvailable(),
        ]);
    }

    public function createRegister(PasswordResetAvailability $resetAvailability): View
    {
        return view('auth.login', [
            'initialTab' => 'register',
            'resetAvailable' => $resetAvailability->isAvailable(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        $email = strtolower(trim((string) $credentials['email']));
        $throttleKey = 'login:'.$email.'|'.$request->ip();

        // Kunci per akun (bukan hanya per IP): menutup brute force terdistribusi
        // yang memakai banyak IP terhadap satu email admin.
        //
        // Diperiksa SEBELUM kredensial diverifikasi. Dulu `Auth::attempt()` jalan
        // lebih dulu, sehingga selama jendela kunci setiap tebakan tetap
        // dievaluasi: kata sandi salah dibalas 429, kata sandi benar dibalas
        // 200+login. Itu meninggalkan oracle 200-vs-429 per tebakan dan membuat
        // kunci praktis tidak menahan brute force — hanya mengganti pesannya.
        // Kunci per akun dipakai BERSAMA API (App\Support\LoginLockout).
        // Dulu web dan API punya kunci cache sendiri-sendiri dengan ambang
        // berbeda, sehingga jatah tebakan efektif menjadi gabungan keduanya.
        $isLocked = LoginLockout::isLocked($email);

        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            throw ValidationException::withMessages([
                'email' => 'Terlalu banyak percobaan masuk. Coba lagi dalam '.RateLimiter::availableIn($throttleKey).' detik.',
            ]);
        }

        if ($isLocked) {
            // Biaya hash dijalankan tetap agar lama respons tidak membocorkan
            // keberadaan akun, lalu kredensial TIDAK diperiksa.
            $existing = User::query()->where('email', $email)->first();
            Hash::check($credentials['password'], $existing?->password ?? self::DUMMY_HASH);

            $minutes = LoginLockout::remainingMinutes($email);
            Log::warning('auth.login_locked', ['email_hash' => sha1($email), 'ip' => $request->ip(), 'minutes' => $minutes]);

            throw ValidationException::withMessages([
                'email' => "Akun ini terkunci sementara karena terlalu banyak percobaan gagal. Coba lagi dalam {$minutes} menit.",
            ]);
        }

        $user = User::query()->where('email', $email)->first();
        $password = (string) $credentials['password'];

        // Verifikasi MANUAL tanpa Timebox SessionGuard (OPFOR80-02).
        //
        // Dulu: dummy Hash::check untuk email asing berjalan DI LUAR
        // Auth::attempt, sementara attempt sendiri di-Timebox 200 ms untuk
        // kegagalan. Existing: satu hash di dalam timebox -> ~205 ms. Asing:
        // hash dummy di luar + attempt ghost ditahan 200 ms -> ~247 ms.
        // Dummy yang dimaksudkan menyamakan justru menambah biaya di luar
        // jendela penyamar. Jalur API (Api/AuthController login) tidak memakai
        // attempt/Timebox sehingga sudah setara (OPFOR80-03); pola itu
        // ditiru persis di sini dan Auth::login() menggantikan attempt untuk
        // sesi + remember-me + event Login.
        if ($user === null) {
            Hash::check($password, self::DUMMY_HASH);
            event(new Failed('web', null, ['email' => $email, 'password' => $password]));
            $ok = false;
        } elseif (! Hash::check($password, (string) $user->password)) {
            event(new Failed('web', $user, ['email' => $email, 'password' => $password]));
            $ok = false;
        } else {
            event(new Validated('web', $user));

            if (Hash::needsRehash((string) $user->password)) {
                $user->forceFill(['password' => $password])->save();
            }

            Auth::login($user, $request->boolean('remember'));
            $ok = true;
        }

        if (! $ok) {
            RateLimiter::hit($throttleKey, 300);

            $fails = LoginLockout::registerFailure($email);

            if ($fails >= LoginLockout::MAX_FAILURES) {
                Log::warning('auth.account_locked', ['email_hash' => sha1($email), 'ip' => $request->ip(), 'failures' => $fails]);
            } else {
                Log::info('auth.login_failed', ['email_hash' => sha1($email), 'ip' => $request->ip(), 'failures' => $fails]);
            }

            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak cocok.',
            ]);
        }

        LoginLockout::clear($email);
        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        // Pendaftaran tamu dengan email yang sama ikut menjadi milik akun ini.
        app(\App\Services\RegistrationLinkageService::class)->claimForUser(
            Auth::user(),
            'web-login'
        );

        /** @var User $user */
        $user = Auth::user();

        // Cap kata sandi untuk sesi ini. Tanpa cap, request berikutnya terlihat
        // seperti sesi yang dibuat sebelum middleware pengikat dipasang dan
        // akan ditolak (lihat BindSessionToPassword).
        \App\Http\Middleware\BindSessionToPassword::stamp($request);

        $listedAdmin = $this->syncAdminRole($user);

        // Jejak audit untuk setiap login admin (siapa, dari IP mana).
        Log::info('auth.login_success', [
            'uid' => $user->uid,
            'ip' => $request->ip(),
            'admin' => $user->isAdmin() && $listedAdmin,
        ]);

        if ($user->isAdmin() && $listedAdmin) {
            return redirect()->intended(route('admin.dashboard'));
        }

        return redirect()->intended(route('account'));
    }

    public function register(Request $request): RedirectResponse
    {
        // Lantai respons register web (OPFOR120-02): sama seperti API —
        // cabang baru membayar transaksi + INSERT + job verifikasi, cabang
        // duplikat hanya exists + dummy hash; selisih terukur ~+33 ms.
        $registerStartedAt = microtime(true);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            // Tanpa aturan `unique`: keberadaan email tidak boleh terungkap lewat
            // pesan validasi. Pemeriksaan dilakukan manual di bawah.
            'email' => [
                'required', 'string', 'email:rfc', 'max:160',
                new NotDisposableEmail,
                new EmailDomainResolves,
                new NotReservedEmail,
                // Keputusan Hans: AKUN baru hanya @gmail.com. Pemeriksaan ini
                // berjalan sebelum cek duplikat, jadi tidak bergantung pada
                // ada/tidaknya akun -> bukan oracle enumerasi.
                new GmailAccountEmail,
            ],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $email = Str::lower(trim((string) $data['email']));

        $newUser = null;

        // Respons identik untuk email baru maupun yang sudah terdaftar (anti-enumerasi).
        if (! User::query()->where('email', $email)->exists()) {
            $newUser = DB::transaction(function () use ($data, $email): User {
                $user = User::create([
                    'display_name' => trim((string) $data['name']),
                    'email' => $email,
                    'password' => $data['password'],
                    'role' => User::ROLE_MEMBER,
                    'photo_url' => '',
                    'email_verified_at' => null,
                ]);

                // Peran tidak diberikan saat mendaftar: baris `admins` yang
                // emailnya cocok belum tentu milik akun ini (uid dibuat server,
                // jadi tidak mungkin sudah cocok sekarang). Promosi hanya lewat
                // panel admin (uid) atau AdminSeeder.

                return $user;
            });

            Log::info('auth.register_created', ['email_hash' => sha1($email), 'ip' => $request->ip()]);
        } else {
            Log::info('auth.register_duplicate', ['email_hash' => sha1($email), 'ip' => $request->ip()]);

            // Samakan biaya komputasi dengan jalur baru (satu argon2id),
            // pola Api/AuthController::register (OPFOR80-01). Tanpa ini
            // duplikat ~2,4 ms vs baru ~30,8 ms = oracle enumerasi.
            Hash::make((string) $data['password']);
        }

        // Paritas API (TODO100 #26/F-06, OPFOR100-03): register web dulu tidak
        // pernah mengirim tautan verifikasi — hanya jalur API yang mengirim.
        // Kirim sebagai job `database` dengan MailBudget yang sama: push di
        // dalam request hanya INSERT (ms), SMTP disentuh worker, sehingga
        // cabang baru tidak membayar SMTP di request (tanpa ini respons baru
        // vs duplikat menjadi oracle enumerasi/timing). Kegagalan push
        // di-refund dan dilaporkan; respons generik tidak berubah.
        if ($newUser !== null && (bool) config('mail.delivery_configured', false)) {
            $budget = app(\App\Support\MailBudget::class);

            if ($budget->reserve()) {
                try {
                    dispatch(function () use ($newUser, $budget): void {
                        try {
                            $newUser->sendEmailVerificationNotification();
                        } catch (\Throwable $e) {
                            report($e);
                            $budget->refund();
                        }
                    })->onConnection('database');
                } catch (\Throwable $e) {
                    report($e);
                    $budget->refund();
                }
            }
        }

        ResponseFloor::pad($registerStartedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        return redirect()
            ->route('login')
            ->with('status', 'Jika email tersebut belum terdaftar, akun peserta sudah dibuat. Silakan masuk dengan kata sandi Anda.');
    }

    public function portal(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $isListedAdmin = $this->syncAdminRole($user);

        $registrations = Registration::query()
            ->where('user_uid', $user->uid)
            ->orderByDesc('created_at')
            ->get();

        return view('auth.account', [
            'user' => $user,
            'isAdmin' => $user->isAdmin() && $isListedAdmin,
            'registrations' => $registrations,
        ]);
    }

    public function cancelRegistration(Request $request, string $regCode, SeatQuotaService $seats): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $registration = Registration::query()->where('reg_code', $regCode)->firstOrFail();

        // 404 seragam (bukan 403) supaya keberadaan regCode tidak bisa ditebak.
        abort_unless(
            $registration->user_uid !== '' && $registration->user_uid === $user->uid,
            404
        );

        // TODO100 #78: semantik cancel web = API. Dulu web hanya membatalkan
        // `pending` tetapi tetap mem-flash "telah dibatalkan" untuk paid/
        // confirmed — status tak berubah, kursi tak kembali, pesan bohong.
        // Kini: status pemegang kursi (HOLDING_STATUSES) boleh dibatalkan;
        // pelepasan kursi lewat syncForStatusTransition dari status nyata.
        if (in_array($registration->status, Registration::HOLDING_STATUSES, true)) {
            DB::transaction(function () use ($registration, $seats): void {
                $locked = Registration::query()->whereKey($registration->reg_code)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, Registration::HOLDING_STATUSES, true)) {
                    return;
                }
                $previousStatus = $locked->status;
                $locked->forceFill(['status' => Registration::STATUS_CANCELLED])->save();
                $seats->syncForStatusTransition(
                    $locked->program_id,
                    $locked->batch_label,
                    $previousStatus,
                    Registration::STATUS_CANCELLED,
                );
            });
        }

        return back()->with('status', 'Pendaftaran '.$registration->reg_code.' telah dibatalkan dan kursi dikembalikan ke jadwal.');
    }

    /**
     * Hash argon2id umpan untuk menyamakan waktu respons saat email tidak
     * terdaftar (anti-enumerasi berbasis timing).
     */
    private const DUMMY_HASH = '$argon2id$v=19$m=19456,t=2,p=1$MFA0TWNubzIvTk5WamdRRg$KgZGlaxkbleQzrPymXmkRdKj/d5IvaCsZXUziyjL/64';

    public function showForgotForm(PasswordResetAvailability $resetAvailability): View
    {
        return view('auth.forgot-password', [
            'resetAvailable' => $resetAvailability->isAvailable(),
            'resetUnavailableReason' => $resetAvailability->reason(),
        ]);
    }

    public function sendResetLink(Request $request, PasswordResetAvailability $resetAvailability): RedirectResponse
    {
        $startedAt = microtime(true);
        $this->forgotStartedAt = $startedAt;
        // Pad terminate berjalan SETELAH deferred SMTP (OPFOR80-05): di SAPI
        // tanpa fastcgi_finish_request terminate masih terlihat klien, jadi
        // lantai in-controller saja runtuh vs SMTP lambat. Urutan defer():
        // callback ini didaftarkan sebelum broker mengirim, sehingga ia jalan
        // setelah pengiriman deferred selesai.
        defer(function () use ($startedAt): void {
            ResponseFloor::padTerminate(
                $startedAt,
                (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS)
            );
        });

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
        ]);

        // Cek ketersediaan SEBELUM broker: bila email tidak mungkin berangkat
        // atau tautan menunjuk host internal, jangan tulis baris
        // `password_reset_tokens` yang tidak akan pernah terpakai.
        // Flag ini konstan per instalasi, bukan per email.
        // Anggaran email harian (App\Support\MailBudget), diperiksa TANPA
        // memakannya. Dulu `consume()` dipanggil sebelum broker, sehingga email
        // yang tidak terdaftar pun membakar kuota — penyerang anonim bisa
        // menghabiskan 90/hari dalam hitungan menit dan pengguna sah ikut
        // kehilangan reset.
        $budget = app(\App\Support\MailBudget::class);
        $reserved = $resetAvailability->isAvailable() && $budget->reserve();

        if ($reserved) {
            // Job broker antrean `database` (LANE AUTH #2, pola register
            // 100-03): request hanya INSERT job; sendResetLink sinkron
            // membuat jalur terdaftar membayar token+SMTP di request.
            // Refund tetap satu titik (di dalam job / catch push).
            $forgotEmail = Str::lower(trim((string) $data['email']));
            $status = null;
            try {
                dispatch(function () use ($forgotEmail, $budget, &$status): void {
                    try {
                        $status = Password::sendResetLink(['email' => $forgotEmail]);
                    } catch (\Throwable $e) {
                        // Kegagalan infra (mis. tabel token hilang) tidak boleh
                        // menjadi 500 + SQLSTATE: kontrak "pesan seragam" runtuh.
                        report($e);
                        $status = null;
                    }
                    if ($status !== Password::RESET_LINK_SENT) {
                        $budget->refund();
                    }
                })->onConnection('database');
            } catch (\Throwable $e) {
                report($e);
                $budget->refund();
            }

            unset($status);
        }

        $withinBudget = $reserved;

        // Pesan seragam: tidak membocorkan apakah email terdaftar. Waktu respons
        // juga disamakan (TEMUAN: TIMING-ENUM-FORGOT).
        ResponseFloor::pad($startedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        if (! $withinBudget) {
            return back()->with('status', 'Reset kata sandi mandiri belum tersedia di server ini. Hubungi admin untuk mengatur ulang kata sandi.');
        }

        return back()->with('status', 'Jika alamat email terdaftar, tautan reset kata sandi telah dikirim.');
    }

    public function showResetForm(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        /** @var string|null $resettingUserId uid pemilik kata sandi yang direset */
        $resettingUserId = null;

        $status = Password::reset(
            [
                'token' => (string) $data['token'],
                'email' => Str::lower(trim((string) $data['email'])),
                'password' => (string) $data['password'],
                'password_confirmation' => (string) $request->input('password_confirmation'),
            ],
            function (User $user, string $password) use (&$resettingUserId): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();

                $resettingUserId = (string) $user->getKey();
            }
        );

        // Satu field + satu pesan untuk semua kegagalan (token salah, email
        // tidak ada, throttle): membedakannya membuat form ini oracle akun.
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => 'Tautan reset kata sandi tidak valid atau sudah kedaluwarsa. Mohon minta tautan baru.',
            ]);
        }

        // Buka kunci login SETELAH reset benar-benar berhasil (di luar callback
        // broker). Memanggilnya di dalam callback berarti rollback apa pun akan
        // membuka kunci tanpa kata sandi berganti — akun terkunci jadi terbuka
        // lewat jalur yang gagal.
        LoginLockout::clear((string) $data['email']);

        // Kata sandi berubah di tengah request: buang memo hash middleware
        // supaya `storeIfAuthenticated()` sesudah respons membaca hash BARU
        // dari DB, bukan memo lama. Bila user yang login == pemilik reset,
        // sesi diakhiri paksa di bawah dan flush menimpa cap lama apa pun.
        \App\Http\Middleware\BindSessionToPassword::forgetCurrentHash($request, $resettingUserId);

        Log::info('auth.password_reset', ['email_hash' => sha1(strtolower((string) $data['email'])), 'ip' => $request->ip()]);

        // Sesi web yang dipakai untuk reset ini diakhiri paksa HANYA bila sesi
        // itu memang milik akun yang kata sandinya baru diganti. Password sudah
        // berganti, jadi sesi tersebut memegang kredensial lama.
        //
        // Jangan logout tanpa syarat: orang yang sedang masuk sebagai A bisa
        // membuka tautan reset milik B (mis. di perangkat bersama), dan A tidak
        // boleh ikut terlempar. Sesi milik B di perangkat lain dimatikan oleh
        // BindSessionToPassword (hash di sesinya tidak lagi cocok).
        $current = Auth::guard('web')->user();

        if (
            $request->hasSession()
            && $current !== null
            && $resettingUserId !== null
            && (string) $current->getKey() === $resettingUserId
        ) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()
            ->route('login')
            ->with('status', 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    private function syncAdminRole(User $user): bool
    {
        // uid saja: email tidak pernah membuktikan kepemilikan akun.
        $isListedAdmin = Admin::query()->where('uid', $user->uid)->exists();
        $expectedRole = $isListedAdmin ? User::ROLE_ADMIN : User::ROLE_MEMBER;

        if ($user->role !== $expectedRole) {
            $user->forceFill(['role' => $expectedRole])->save();
        }

        return $isListedAdmin;
    }
}
