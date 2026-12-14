<?php

namespace App\Http\Middleware;

use App\Support\PasswordResetAvailability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wajibkan email terverifikasi HANYA bila verifikasi email benar-benar bisa
 * dijalankan.
 *
 * Kenapa tidak memakai `verified` bawaan langsung: server ini memakai
 * `MAIL_MAILER=log`, sehingga tautan verifikasi tidak pernah sampai ke pengguna.
 * Memasang `verified` tanpa syarat akan mengunci SEMUA peserta baru secara
 * permanen — lebih buruk daripada tidak ada verifikasi sama sekali.
 *
 * Middleware ini memeriksa `mail.delivery_configured`:
 * - true  -> pengguna wajib `hasVerifiedEmail()`, kalau tidak 403.
 * - false -> lolos tanpa syarat. Konsekuensinya verifikasi email BELUM menjadi
 *   jaminan identitas di deployment ini; jangan menganggapnya sebagai kontrol
 *   keamanan sampai SMTP diisi.
 *
 * Begitu SMTP diisi, penegakan aktif tanpa perubahan kode.
 */
class EnsureEmailVerifiedWhenEnforced
{
    public function __construct(private readonly PasswordResetAvailability $availability) {}

    public function handle(Request $request, Closure $next): Response
    {
        // W40-BE-01: gate sama dengan AuthFlowService::emailVerificationEnabled()
        // (delivery + APP_URL publik) — tanpa guard URL, middleware mewajibkan
        // verifikasi yang tautannya tak pernah bisa dibuka pengguna.
        if (! ($this->availability->mailCanDeliver() && $this->availability->appUrlIsPublic())) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if (! method_exists($user, 'hasVerifiedEmail') || $user->hasVerifiedEmail()) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Verifikasi email Anda terlebih dahulu. Cek kotak masuk untuk tautan verifikasi.',
                'emailVerified' => false,
            ], 403);
        }

        return redirect()
            ->route('verification.notice')
            ->with('status', 'Verifikasi email Anda terlebih dahulu untuk melanjutkan.');
    }
}
