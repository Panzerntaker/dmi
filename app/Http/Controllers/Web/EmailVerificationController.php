<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Verifikasi alamat email lewat tautan bertanda tangan.
 *
 * URL wajib memakai `signed` middleware: tanpa itu, siapa pun bisa menandai
 * email orang lain sebagai terverifikasi hanya dengan menebak id + hash.
 */
class EmailVerificationController extends Controller
{
    public function notice(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasVerifiedEmail()) {
            return redirect()->route('account');
        }

        return view('auth.verify-email', [
            'email' => (string) ($user?->email ?? ''),
        ]);
    }

    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = User::query()->find($id);

        // 403 (bukan 404) bila hash tidak cocok: tautan rusak/dimanipulasi.
        if (! $user instanceof User || ! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            abort(403, 'Tautan verifikasi tidak valid.');
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()
                ->route('login')
                ->with('status', 'Email Anda sudah terverifikasi. Silakan masuk.');
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));

            // Kepemilikan email baru terbukti di titik ini: tautkan
            // pendaftaran tamu yang memakai alamat yang sama.
            app(\App\Services\RegistrationLinkageService::class)->claimForUser($user, 'email-verified');
        }

        return redirect()
            ->route('login')
            ->with('status', 'Email berhasil diverifikasi. Silakan masuk ke akun Anda.');
    }

    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('login');
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()->route('account')->with('status', 'Email Anda sudah terverifikasi.');
        }

        $user->sendEmailVerificationNotification();

        return back()->with('status', 'Tautan verifikasi baru telah dikirim ke '.$user->email.'.');
    }
}
