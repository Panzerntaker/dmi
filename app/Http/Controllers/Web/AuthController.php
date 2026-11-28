<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Registration;
use App\Models\User;
use App\Services\SeatQuotaService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
    public function create(Request $request): View
    {
        $tab = $request->query('tab') === 'register' ? 'register' : 'login';

        return view('auth.login', ['initialTab' => $tab]);
    }

    public function createRegister(): View
    {
        return view('auth.login', ['initialTab' => 'register']);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        $throttleKey = 'login:'.Str::lower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            throw ValidationException::withMessages([
                'email' => 'Terlalu banyak percobaan masuk. Coba lagi dalam '.RateLimiter::availableIn($throttleKey).' detik.',
            ]);
        }

        $email = strtolower(trim($credentials['email']));

        $ok = Auth::attempt(
            ['email' => $email, 'password' => $credentials['password']],
            $request->boolean('remember')
        );

        if (! $ok) {
            RateLimiter::hit($throttleKey, 300);

            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak cocok.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();
        $listedAdmin = $this->syncAdminRole($user);

        if ($user->isAdmin() && $listedAdmin) {
            return redirect()->intended(route('admin.dashboard'));
        }

        return redirect()->intended(route('account'));
    }

    public function register(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)],
        ]);

        $email = Str::lower(trim((string) $data['email']));

        $user = DB::transaction(function () use ($data, $email): User {
            $user = User::create([
                'display_name' => trim((string) $data['name']),
                'email' => $email,
                'password' => $data['password'],
                'role' => User::ROLE_MEMBER,
                'photo_url' => '',
                'email_verified_at' => now(),
            ]);

            if (Admin::query()->where('email', $email)->exists()) {
                $user->forceFill(['role' => User::ROLE_ADMIN])->save();
            }

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()
            ->route($user->isAdmin() ? 'admin.dashboard' : 'account')
            ->with('status', 'Akun berhasil dibuat. Selamat datang, '.$user->display_name.'!');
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

        abort_unless(
            $registration->user_uid !== '' && $registration->user_uid === $user->uid,
            403,
            'Pendaftaran ini tidak terhubung dengan akun Anda.'
        );

        if ($registration->status === Registration::STATUS_PENDING) {
            DB::transaction(function () use ($registration, $seats): void {
                $locked = Registration::query()->whereKey($registration->reg_code)->lockForUpdate()->firstOrFail();
                if ($locked->status !== Registration::STATUS_PENDING) {
                    return;
                }
                $locked->forceFill(['status' => Registration::STATUS_CANCELLED])->save();
                $seats->releaseSeats($locked->program_id, $locked->batch_label);
            });
        }

        return back()->with('status', 'Pendaftaran '.$registration->reg_code.' telah dibatalkan dan kursi dikembalikan ke jadwal.');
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
        $isListedAdmin = Admin::query()
            ->where('email', $user->email)
            ->orWhere('uid', $user->uid)
            ->exists();
        $expectedRole = $isListedAdmin ? User::ROLE_ADMIN : User::ROLE_MEMBER;

        if ($user->role !== $expectedRole) {
            $user->forceFill(['role' => $expectedRole])->save();
        }

        return $isListedAdmin;
    }
}
