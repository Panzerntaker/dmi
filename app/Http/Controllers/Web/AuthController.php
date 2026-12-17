<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Registration;
use App\Models\User;
use App\Services\AccountLifecycleService;
use App\Services\AuthFlowService;
use App\Services\SeatQuotaService;
use App\Support\DbRetry;
use App\Support\LoginLockout;
use App\Support\PasswordResetAvailability;
use App\Support\ResponseFloor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Autentikasi web berbasis session untuk peserta umum maupun administrator.
 *
 * Admin diarahkan ke Panel Admin (/admin), sedangkan peserta diarahkan ke
 * Portal Akun & Pendaftaran (/akun).
 *
 * Logika bisnis bersama hidup di App\Services\AuthFlowService (wave-12
 * lane 2); di sini hanya transport: session, limiter web, redirect/flash,
 * pad waktu, dan pengakhiran sesi milik pemilik reset.
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthFlowService $auth)
    {
    }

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

        // Urutan historis: limiter web diperiksa sebelum cabang terkunci
        // dilempar (percobaan saat limiter penuh dibalas pesan limiter).
        // tooManyAttempts tidak mengubah state.
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            throw ValidationException::withMessages([
                'email' => 'Terlalu banyak percobaan masuk. Coba lagi dalam '.RateLimiter::availableIn($throttleKey).' detik.',
            ]);
        }

        $result = $this->auth->attemptLogin($email, (string) $credentials['password'], $request->ip(), emitAuthEvents: true);

        if ($result['status'] === 'locked') {
            throw ValidationException::withMessages([
                'email' => "Akun ini terkunci sementara karena terlalu banyak percobaan gagal. Coba lagi dalam {$result['minutes']} menit.",
            ]);
        }

        if ($result['status'] === 'disabled') {
            $reason = trim((string) ($result['reason'] ?? ''));
            throw ValidationException::withMessages([
                'email' => 'Akun Anda telah dinonaktifkan oleh administrator.'.($reason !== '' ? ' Alasan: '.$reason : ''),
            ]);
        }

        if ($result['status'] !== 'authenticated') {
            RateLimiter::hit($throttleKey, 300);

            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak cocok.',
            ]);
        }

        /** @var User $user */
        $user = $result['user'];

        // S-02: admin-capable ditentukan SEBELUM Auth::login (role admin atau
        // baris allowlist `admins`). Akun admin tidak boleh mendapat cookie
        // remember-me 400 hari; remember dipaksa false dan token recaller lama
        // diputar agar cookie yang sudah ada tidak bisa menghidupkan sesi.
        $isListedAdmin = Admin::query()->where('uid', $user->uid)->exists();
        $adminCapable = $user->isAdmin() || $isListedAdmin;

        Auth::login($user, $adminCapable ? false : $request->boolean('remember'));

        if ($adminCapable) {
            $this->forgetAdminRememberToken($user);
        }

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

        $listedAdmin = $this->auth->syncAdminRole($user);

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

    /**
     * Buang cookie remember-me dan putar `remember_token` akun admin.
     *
     * S-02: cookie recaller 400 hari tidak boleh tersisa untuk akun admin.
     * Token lama yang sudah terlanjur dipegang peramban langsung tidak cocok
     * lagi dengan DB (cookie recaller = id|token|hash-sandi).
     */
    private function forgetAdminRememberToken(User $user): void
    {
        $guard = Auth::guard('web');

        if (method_exists($guard, 'getRecallerName')) {
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
        }

        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }

    public function register(Request $request): RedirectResponse
    {
        // Lantai respons register web (OPFOR120-02): sama seperti API.
        $registerStartedAt = microtime(true);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            // Tanpa aturan `unique`: keberadaan email tidak boleh terungkap lewat
            // pesan validasi. Pemeriksaan dilakukan manual di service.
            'email' => [
                'required', 'string', 'email:rfc', 'max:160',
                new \App\Rules\NotDisposableEmail,
                new \App\Rules\EmailDomainResolves,
                new \App\Rules\NotReservedEmail,
                // Keputusan Hans: AKUN baru hanya @gmail.com.
                new \App\Rules\GmailAccountEmail,
            ],
            'password' => ['required', 'string', 'max:200', 'confirmed', \Illuminate\Validation\Rules\Password::min(10)->letters()->numbers()],
        ]);

        $this->auth->register($data, $request->ip(), 'web');

        ResponseFloor::pad($registerStartedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        return redirect()
            ->route('login')
            ->with('status', 'Jika email tersebut belum terdaftar, akun peserta sudah dibuat. Silakan masuk dengan kata sandi Anda.');
    }

    public function portal(Request $request, AccountLifecycleService $lifecycle): View
    {
        /** @var User $user */
        $user = $request->user();
        $isListedAdmin = $this->auth->syncAdminRole($user);
        $paidCount = Registration::query()
            ->where('user_uid', $user->uid)
            ->where('status', Registration::STATUS_PAID)
            ->count();

        $registrations = Registration::query()
            ->where('user_uid', $user->uid)
            ->orderByDesc('created_at')
            ->orderByDesc('reg_code')
            ->paginate(20);

        return view('auth.account', [
            'user' => $user,
            'isAdmin' => $user->isAdmin() && $isListedAdmin,
            'isProtectedAdmin' => $lifecycle->isProtectedAdminAccount($user),
            'paidCount' => $paidCount,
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
        // wave-13 POLICY CHANGE (Lane5 Bug4): pendaftaran PAID/lunas tidak
        // bisa dibatalkan peserta sendiri — hubungi admin. Dulu flash
        // mengklaim "telah dibatalkan" padahal status tak berubah untuk
        // paid (pesan bohong). Kini jujur: tolak eksplisit.
        if ($registration->status === Registration::STATUS_PAID) {
            return back()->withErrors([
                'registration' => 'Pendaftaran lunas tidak dapat dibatalkan sendiri. Hubungi admisi/admin untuk pembatalan dan pengembalian kursi.',
            ]);
        }

        $cancelOutcome = null;
        if (in_array($registration->status, Registration::HOLDING_STATUSES, true)) {
            $paidDuringCancel = false;
            DbRetry::run(function () use ($registration, $seats, &$paidDuringCancel, &$cancelOutcome): void {
                DB::transaction(function () use ($registration, $seats, &$paidDuringCancel, &$cancelOutcome): void {
                    $peek = Registration::query()->whereKey($registration->reg_code)->firstOrFail();
                    $seats->lockBatchByLabel($peek->program_id, $peek->batch_label);
                    $locked = Registration::query()->whereKey($registration->reg_code)->lockForUpdate()->firstOrFail();
                    // W28-BE-01: recheck paid di dalam lock — admin bisa saja
                    // menetapkan paid antara peek luar dan lock ini.
                    if ($locked->status === Registration::STATUS_PAID) {
                        $paidDuringCancel = true;
                        return;
                    }
                    if (! in_array($locked->status, Registration::HOLDING_STATUSES, true)) {
                        $cancelOutcome = 'already_inactive:'.$locked->status;
                        return;
                    }
                    $cancelOutcome = 'cancelled';
                    $previousStatus = $locked->status;
                    $locked->forceFill(['status' => Registration::STATUS_CANCELLED])->save();
                    $seats->syncForStatusTransition(
                        $locked->program_id,
                        $locked->batch_label,
                        $previousStatus,
                        Registration::STATUS_CANCELLED,
                    );
                });
            });

            if ($paidDuringCancel) {
                return back()->withErrors([
                    'registration' => 'Pendaftaran lunas tidak dapat dibatalkan sendiri. Hubungi admisi/admin untuk pembatalan dan pengembalian kursi.',
                ]);
            }
        }

        // W29-BE-05: pesan dari outcome terkunci, bukan snapshot luar.
        if ($cancelOutcome === null || str_starts_with($cancelOutcome, 'already_inactive')) {
            $lockedStatus = $cancelOutcome !== null ? substr($cancelOutcome, strlen('already_inactive:')) : $registration->status;

            return back()->with('status', 'Pendaftaran '.$registration->reg_code.' berstatus '.$lockedStatus.' dan tidak ada kursi yang perlu dikembalikan.');
        }

        return back()->with('status', 'Pendaftaran '.$registration->reg_code.' telah dibatalkan dan kursi dikembalikan ke jadwal.');
    }

    public function showForgotForm(PasswordResetAvailability $resetAvailability): View
    {
        return view('auth.forgot-password', [
            'resetAvailable' => $resetAvailability->isAvailable(),
            'resetUnavailableReason' => $resetAvailability->reason(),
        ]);
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $startedAt = microtime(true);
        defer(function () use ($startedAt): void {
            ResponseFloor::padTerminate(
                $startedAt,
                (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS)
            );
        });

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
        ]);

        $withinBudget = $this->auth->sendPasswordResetLink((string) $data['email'])['available'];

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
        $email = $request->query('email');

        return view('auth.reset-password', [
            'token' => $token,
            'email' => is_string($email) ? $email : '',
        ]);
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'max:200', 'confirmed', \Illuminate\Validation\Rules\Password::min(10)->letters()->numbers()],
        ]);

        $result = $this->auth->resetPassword([
            'token' => (string) $data['token'],
            'email' => (string) $data['email'],
            'password' => (string) $data['password'],
            'password_confirmation' => (string) $request->input('password_confirmation'),
        ]);

        // Satu field + satu pesan untuk semua kegagalan (token salah, email
        // tidak ada, throttle): membedakannya membuat form ini oracle akun.
        if ($result['status'] !== 'reset') {
            throw ValidationException::withMessages([
                'email' => 'Tautan reset kata sandi tidak valid atau sudah kedaluwarsa. Mohon minta tautan baru.',
            ]);
        }

        $resettingUserId = $result['userId'];

        // Kata sandi berubah di tengah request: buang memo hash middleware
        // supaya `storeIfAuthenticated()` sesudah respons membaca hash BARU
        // dari DB, bukan memo lama.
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

    public function destroySelf(Request $request, AccountLifecycleService $lifecycle): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'confirm_delete' => ['accepted'],
        ], [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini untuk mengonfirmasi penghapusan akun.',
            'confirm_delete.accepted' => 'Centang persetujuan penghapusan akun terlebih dahulu.',
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! \Illuminate\Support\Facades\Hash::check((string) $data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak cocok.',
            ]);
        }

        $lifecycle->deleteOrAnonymize($user, null, 'self');

        $guard = Auth::guard('web');
        if (method_exists($guard, 'logout')) {
            $guard->logout();
        } else {
            Auth::forgetGuards();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->with('status', 'Akun Anda berhasil dihapus dan data pribadi non-arsip telah dibersihkan.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
