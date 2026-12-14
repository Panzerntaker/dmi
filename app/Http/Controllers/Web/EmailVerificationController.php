<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use App\Support\PasswordResetAvailability;
use Illuminate\Http\Request;

/**
 * Verifikasi alamat email lewat tautan bertanda tangan.
 *
 * URL wajib memakai `signed` middleware: tanpa itu, siapa pun bisa menandai
 * email orang lain sebagai terverifikasi hanya dengan menebak id + hash.
 */
class EmailVerificationController extends Controller
{
    public function notice(Request $request, PasswordResetAvailability $availability): View|RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasVerifiedEmail()) {
            return redirect()->route('account');
        }

        return view('auth.verify-email', [
            'email' => (string) ($user?->email ?? ''),
            // Jujur: bila email tidak mungkin berangkat, jangan tampilkan
            // tombol "Kirim Ulang" dan jangan menjanjikan tautan terkirim.
            'verificationAvailable' => $availability->mailCanDeliver() && $availability->appUrlIsPublic(),
        ]);
    }

    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = User::query()->find($id);

        // 403 (bukan 404) bila hash tidak cocok: tautan rusak/dimanipulasi.
        if (! $user instanceof User || ! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            abort(403, 'Tautan verifikasi tidak valid.');
        }

        // wave-17 H1-T1: user sudah login klik link -> route login (guest)
        // mem-bounce ke home dan flash hilang. Tujuan kini /akun.
        $target = $request->user() instanceof User ? 'account' : 'login';

        if ($user->hasVerifiedEmail()) {
            return redirect()
                ->route($target)
                ->with('status', 'Email Anda sudah terverifikasi. Silakan masuk.');
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));

            // Kepemilikan email baru terbukti di titik ini: tautkan
            // pendaftaran tamu yang memakai alamat yang sama.
            app(\App\Services\RegistrationLinkageService::class)->claimForUser($user, 'email-verified');
        }

        return redirect()
            ->route($target)
            ->with('status', 'Email berhasil diverifikasi. Silakan masuk ke akun Anda.');
    }

    public function send(Request $request, PasswordResetAvailability $availability): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('login');
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()->route('account')->with('status', 'Email Anda sudah terverifikasi.');
        }

        // W40-BE-01: samakan dengan gate AuthFlowService::emailVerificationEnabled()
        // (delivery + APP_URL publik) — jalur web sinkron ini sebelumnya lolos
        // dari guard URL publik W39 dan bisa mengirim tautan privat tak terjangkau.
        if (! ($availability->mailCanDeliver() && $availability->appUrlIsPublic())) {
            return back()->with('status', 'Pengiriman email belum dikonfigurasi di server ini. Hubungi admin admisi.');
        }

        // Jalur OTP-equivalent (tautan bertanda tangan) dikirim SINKRON karena
        // belum ada queue worker di STB. Kegagalan SMTP dilaporkan, tidak
        // dilempar ke pengguna: pesan di UI tetap jujur karena tautan hanya
        // dijanjikan bila mail.delivery_configured true (dijaga di view).
        $budget = app(\App\Support\MailBudget::class);

        try {
            $reserved = $budget->reserve();
        } catch (\Throwable $e) {
            report($e);
            $reserved = null;
        }
        if ($reserved === null) {
            return back()->with('status', 'Pengiriman email sedang penuh hari ini. Coba lagi besok atau hubungi admin admisi.');
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);
            // SMTP mati tidak boleh membakar jatah harian.
            $budget->refund($reserved);

            return back()->with('status', 'Email verifikasi gagal dikirim. Coba lagi beberapa saat atau hubungi admin admisi.');
        }

        return back()->with('status', 'Tautan verifikasi baru telah dikirim ke '.$user->email.'.');
    }
}
