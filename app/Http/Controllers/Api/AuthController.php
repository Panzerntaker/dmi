<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountLifecycleService;
use App\Services\AuthFlowService;
use App\Support\ResponseFloor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transport API untuk auth. Logika bisnis bersama (register/login/forgot/
 * reset/resend) hidup di App\Services\AuthFlowService (wave-12 lane 2);
 * controller ini hanya memvalidasi, memetakan hasil ke JSON/status, dan
 * menjalankan pad waktu di cabang yang dulu membayarnya.
 */
class AuthController extends Controller
{
    /**
     * Balasan pendaftaran yang SERAGAM untuk email baru maupun yang sudah
     * terdaftar, agar endpoint ini tidak bisa dipakai menebak akun mana yang
     * ada. Register tidak menerbitkan token: klien harus login setelah
     * mendaftar, sama seperti alur web /daftar-akun.
     */
    private const REGISTER_GENERIC_MESSAGE = 'Pendaftaran diterima. Jika email tersebut belum terdaftar, akun Anda sudah aktif dan siap digunakan.';

    public function __construct(private readonly AuthFlowService $auth)
    {
    }

    /**
     * POST /api/auth/register
     */
    public function register(Request $request): JsonResponse
    {
        // Lantai respons register (OPFOR120-02): kedua cabang membayar pad yang sama.
        $registerStartedAt = microtime(true);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'display_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:120'],
            // Tanpa aturan `unique`: pesan "Email sudah terdaftar" adalah oracle
            // enumerasi akun. Pemeriksaan duplikat dilakukan manual di service dan
            // responsnya dibuat identik dengan pendaftaran yang berhasil.
            'email' => [
                'required', 'string', 'email:rfc', 'max:160',
                new \App\Rules\NotDisposableEmail,
                new \App\Rules\EmailDomainResolves,
                new \App\Rules\NotReservedEmail,
                // Keputusan Hans: AKUN baru hanya @gmail.com. Pemeriksaan ini
                // berjalan sebelum cek duplikat, jadi tidak bergantung pada
                // ada/tidaknya akun -> bukan oracle enumerasi.
                new \App\Rules\GmailAccountEmail,
            ],
            'password' => ['required', 'string', 'max:200', 'confirmed', \Illuminate\Validation\Rules\Password::min(10)->letters()->numbers()],
        ]);

        $result = $this->auth->register($data, $request->ip(), 'api');

        ResponseFloor::pad($registerStartedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        return response()->json([
            'message' => self::REGISTER_GENERIC_MESSAGE,
            'emailVerificationAvailable' => $result['verificationAvailable'],
        ], 201);
    }

    /**
     * POST /api/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        // Pembatasan laju login ada dua lapis:
        // 1. limiter `login` pada route (5/menit per IP + 5/menit per akun).
        // 2. lockout progresif per akun di AuthFlowService, yang TIDAK bisa
        //    dikalahkan rotasi IP — inilah yang menahan brute force terdistribusi.
        $result = $this->auth->attemptLogin((string) $data['email'], (string) $data['password'], $request->ip());

        if ($result['status'] === 'locked') {
            $msg = "Akun ini terkunci sementara karena terlalu banyak percobaan gagal. Coba lagi dalam {$result['minutes']} menit.";
            $retryAfter = max(60, ((int) $result['minutes']) * 60);

            return response()->json([
                'message' => $msg,
                'errors' => ['email' => [$msg]],
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        if ($result['status'] === 'disabled') {
            $reason = trim((string) ($result['reason'] ?? ''));

            return response()->json([
                'message' => 'Akun ini telah dinonaktifkan oleh administrator.'.($reason !== '' ? ' Alasan: '.$reason : ''),
            ], 403);
        }

        if ($result['status'] !== 'authenticated') {
            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak sesuai.',
            ]);
        }

        /** @var User $user */
        $user = $result['user'];

        // S-03: kata sandi sementara dari admin tidak boleh ditukar menjadi
        // token API sebelum pengguna menggantinya lewat portal akun. Jalur web
        // tetap boleh login agar bisa membuka /akun/sandi; API tidak punya
        // endpoint ganti sandi, jadi tolak dengan pesan yang jelas.
        if ($user->mustChangePassword()) {
            return response()->json([
                'message' => 'Kata sandi sementara harus diganti melalui portal akun (/akun/sandi) sebelum akun dapat memakai API.',
                'mustChangePassword' => true,
            ], 403);
        }

        // Sinkronkan peran dari allowlist admin (uid) agar pencabutan akses
        // langsung berlaku.
        $this->auth->syncAdminRole($user);

        // Tautkan pendaftaran tamu beremail sama ke akun ini, supaya pemilik
        // bisa melihat/membatalkannya di portal.
        app(\App\Services\RegistrationLinkageService::class)->claimForUser($user, 'api-login');

        // W33-SEC-02: abilities eksplisit per peran. Member hanya `member`
        // (token curian bukan akses admin walau lolos EnsureAdmin kelak),
        // admin tetap `*` agar gerbang EnsureTokenAbility tak berubah.
        $abilities = \App\Models\Admin::grantsAdmin($user) ? ['*'] : ['member'];
        $token = $user->createToken($this->tokenName($request), $abilities)->plainTextToken;
        $this->pruneApiTokens($user);

        return response()->json([
            'user' => new \App\Http\Resources\AuthUserResource($user->fresh()),
            'token' => $token,
        ]);
    }

    /**
     * GET /api/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new \App\Http\Resources\AuthUserResource($request->user()),
        ]);
    }

    /**
     * POST /api/auth/logout -> 204
     */
    public function logout(Request $request): JsonResponse
    {
        // Logout = keluar dari semua perangkat. Membiarkan token lain hidup
        // membuat "logout" hanya menyembunyikan sesi yang tampak di klien.
        $request->user()->tokens()->delete();

        return response()->json(null, 204);
    }

    /**
     * DELETE /api/auth/account -> 200
     */
    public function destroyAccount(Request $request, AccountLifecycleService $lifecycle): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
        ], [
            'current_password.required' => 'Masukkan kata sandi saat ini untuk mengonfirmasi penghapusan akun.',
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! \Illuminate\Support\Facades\Hash::check((string) $data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak cocok.',
            ]);
        }

        $summary = $lifecycle->deleteOrAnonymize($user, null, 'self');

        return response()->json([
            'message' => 'Akun Anda berhasil dihapus dan data pribadi non-arsip telah dibersihkan.',
            'summary' => [
                'cancelledHolds' => $summary['cancelledHolds'],
                'anonymizedRegistrations' => $summary['anonymizedRegistrations'],
            ],
        ]);
    }

    /**
     * POST /api/auth/forgot-password -> { message, passwordResetAvailable }
     */
    public function forgotPassword(Request $request): JsonResponse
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

        $resetAvailable = $this->auth->sendPasswordResetLink((string) $data['email'])['available'];

        // Samakan waktu respons kedua cabang (TEMUAN: TIMING-ENUM-FORGOT).
        ResponseFloor::pad($startedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        return response()->json([
            'message' => $resetAvailable
                ? 'Jika alamat email terdaftar, tautan reset kata sandi telah dikirim.'
                : 'Reset kata sandi mandiri belum tersedia di server ini. Hubungi admin untuk mengatur ulang kata sandi.',
            'passwordResetAvailable' => $resetAvailable,
        ]);
    }

    /**
     * POST /api/auth/reset-password -> { message }
     *
     * Body: { token, email, password, password_confirmation }
     * Melengkapi tautan yang dikirim ResetPasswordNotification
     * (`/reset-password/{token}?email=...`) sehingga alur reset tuntas di SPA.
     */
    public function resetPassword(Request $request): JsonResponse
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

        // Semua kegagalan (token salah, email tidak ada, throttle) memakai
        // respons IDENTIK: membedakannya membuat endpoint ini oracle akun.
        if ($result['status'] !== 'reset') {
            throw ValidationException::withMessages([
                'email' => 'Tautan reset kata sandi tidak valid atau sudah kedaluwarsa. Mohon minta tautan baru.',
            ]);
        }

        // Kata sandi berubah di tengah request: buang memo hash middleware
        // bila request ini juga berbagi sesi web. API stateless tidak punya
        // cap sesi (middleware hanya di grup `web`), ini no-op aman untuk
        // request tanpa sesi — memanggilnya membuat semua jalur reset
        // konsisten dan tahan bila endpoint dipindah ke grup stateful.
        \App\Http\Middleware\BindSessionToPassword::forgetCurrentHash($request, $result['userId']);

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
        $key = 'resend-verification:'.$user->getKey();

        // Urutan historis dipertahankan: sudah-terverifikasi dan ketiadaan
        // delivery dikembalikan sebelum limiter disentuh; hit limiter
        // mendahului reserve/kirim (attempt gagal ikut membakar kuota 3/300s).
        $status = $this->auth->emailVerificationEnabled() && $user->email_verified_at === null
            ? null
            : ($user->email_verified_at !== null ? 'already_verified' : 'unavailable');

        if ($status === 'already_verified') {
            return response()->json(['message' => 'Email akun ini sudah terverifikasi.']);
        }

        if ($status === 'unavailable') {
            return response()->json([
                'message' => 'Verifikasi email belum diaktifkan pada server ini, jadi tautan verifikasi tidak dapat dikirim.',
                'emailVerificationAvailable' => false,
            ]);
        }

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $msg = 'Permintaan pengiriman ulang terlalu sering. Coba lagi beberapa menit lagi.';

            return response()->json([
                'message' => $msg,
                'errors' => ['email' => [$msg]],
            ], 429)->header('Retry-After', (string) max(1, RateLimiter::availableIn($key)));
        }

        RateLimiter::hit($key, 300);

        return match ($this->auth->resendVerification($user)) {
            'sent' => response()->json(['message' => 'Tautan verifikasi email baru telah dikirim.']),
            'budget_exhausted' => response()->json([
                'message' => 'Pengiriman email sedang penuh hari ini. Coba lagi besok atau hubungi admin admisi.',
            ], 429)->header('Retry-After', '3600'),
            'send_failed' => response()->json([
                'message' => 'Email verifikasi gagal dikirim. Coba lagi beberapa saat atau hubungi admin admisi.',
            ], 502),
            default => response()->json(['message' => 'Email akun ini sudah terverifikasi.']),
        };
    }

    private function tokenName(Request $request): string
    {
        return Str::limit('web:'.($request->userAgent() ?: 'unknown'), 200, '');
    }

    /**
     * Cabut token API terlama bila melewati batas per akun.
     *
     * Tanpa ini, tiga login berurutan meninggalkan tiga token yang semuanya
     * tetap valid sampai kedaluwarsa/lokal logout — permukaan pencurian token
     * tumbuh seiring pemakaian normal.
     */
    private function pruneApiTokens(User $user): void
    {
        $keep = max(1, (int) config('dmi.max_api_tokens_per_user', 5));

        $keepIds = $user->tokens()
            ->orderByDesc('id')
            ->limit($keep)
            ->pluck('id');

        $user->tokens()->whereNotIn('id', $keepIds)->delete();
    }
}
