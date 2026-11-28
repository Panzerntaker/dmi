<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthUserResource;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * POST /api/auth/register
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'display_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)],
        ]);

        $displayName = trim((string) ($data['display_name'] ?? $data['name']));
        $email = Str::lower(trim((string) $data['email']));

        $user = DB::transaction(function () use ($displayName, $email, $data): User {
            $user = User::create([
                'display_name' => $displayName,
                'email' => $email,
                'password' => $data['password'],
                'role' => User::ROLE_MEMBER,
                'photo_url' => '',
            ]);

            // Bila email admin sudah ada di allowlist sebelum akunnya dibuat, promosikan sekaligus.
            if (Admin::query()->where('email', $email)->exists()) {
                $user->forceFill(['role' => User::ROLE_ADMIN])->save();
            }

            return $user;
        });

        // Verifikasi email opsional: aktif hanya bila mailer dikonfigurasi non-log/array.
        if ($this->emailVerificationEnabled()) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                report($e);
            }
        } else {
            // Tanpa jalur email, akun dianggap terverifikasi agar peserta tidak terkunci.
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $token = $user->createToken($this->tokenName($request))->plainTextToken;

        return response()->json([
            'user' => new AuthUserResource($user->fresh()),
            'token' => $token,
        ], 201);
    }

    /**
     * POST /api/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string'],
        ]);

        // Pembatasan laju login ditangani limiter `auth` pada route
        // (throttle:auth = 10/menit per IP + 5/menit per email). Tidak ada
        // RateLimiter manual di sini agar tidak terjadi penghitungan ganda
        // yang membuat percobaan login yang sah ikut terblokir lebih cepat.
        $email = Str::lower(trim((string) $data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak sesuai.',
            ]);
        }

        // Sinkronkan peran dari allowlist admin agar pencabutan akses langsung berlaku.
        $isListedAdmin = Admin::query()->where('email', $email)->exists();
        $expectedRole = $isListedAdmin ? User::ROLE_ADMIN : User::ROLE_MEMBER;

        if ($user->role !== $expectedRole) {
            $user->forceFill(['role' => $expectedRole])->save();
        }

        $token = $user->createToken($this->tokenName($request))->plainTextToken;

        return response()->json([
            'user' => new AuthUserResource($user->fresh()),
            'token' => $token,
        ]);
    }

    /**
     * GET /api/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new AuthUserResource($request->user()),
        ]);
    }

    /**
     * POST /api/auth/logout -> 204
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token !== null) {
            $token->delete();
        }

        return response()->json(null, 204);
    }

    /**
     * POST /api/auth/forgot-password -> { message }
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
        ]);

        $email = Str::lower(trim((string) $data['email']));
        $status = Password::sendResetLink(['email' => $email]);

        // Jangan bocorkan keberadaan akun: respons identik untuk email terdaftar maupun tidak.
        if ($status === Password::RESET_THROTTLED) {
            throw ValidationException::withMessages([
                'email' => 'Permintaan reset baru saja dikirim. Tunggu sebentar sebelum mencoba lagi.',
            ])->status(429);
        }

        return response()->json([
            'message' => 'Jika alamat email terdaftar, tautan reset kata sandi telah dikirim.',
        ]);
    }

    /**
     * POST /api/auth/reset-password -> { message }
     *
     * Body: { token, email, password, password_confirmation }
     * Melengkapi tautan yang dikirim ResetPasswordNotification
     * (`/reset-password?token=...&email=...`) sehingga alur reset tuntas di SPA.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset(
            [
                'token' => (string) $data['token'],
                'email' => Str::lower(trim((string) $data['email'])),
                'password' => (string) $data['password'],
                'password_confirmation' => (string) $request->input('password_confirmation'),
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                // Semua sesi lama dicabut: token yang bocor tidak lagi berlaku.
                $user->tokens()->delete();
            }
        );

        if ($status === Password::INVALID_TOKEN) {
            throw ValidationException::withMessages([
                'token' => 'Tautan reset kata sandi tidak valid atau sudah kedaluwarsa. Mohon minta tautan baru.',
            ]);
        }

        if ($status === Password::INVALID_USER) {
            throw ValidationException::withMessages([
                'email' => 'Tautan reset tidak cocok dengan akun mana pun.',
            ]);
        }

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => 'Kata sandi gagal diatur ulang. Silakan coba lagi.',
            ]);
        }

        return response()->json([
            'message' => 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru.',
        ]);
    }

    /**
     * POST /api/auth/resend-verification -> { message }
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'Email akun ini sudah terverifikasi.']);
        }

        if (! $this->emailVerificationEnabled()) {
            $user->forceFill(['email_verified_at' => now()])->save();

            return response()->json(['message' => 'Verifikasi email tidak diaktifkan pada server ini; akun ditandai terverifikasi.']);
        }

        $key = 'resend-verification:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw ValidationException::withMessages([
                'email' => 'Permintaan pengiriman ulang terlalu sering. Coba lagi beberapa menit lagi.',
            ])->status(429);
        }

        RateLimiter::hit($key, 300);

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => 'Tautan verifikasi email baru telah dikirim.']);
    }

    private function emailVerificationEnabled(): bool
    {
        $mailer = (string) config('mail.default', 'log');

        return ! in_array($mailer, ['log', 'array'], true);
    }

    private function tokenName(Request $request): string
    {
        return Str::limit('web:'.($request->userAgent() ?: 'unknown'), 200, '');
    }
}
