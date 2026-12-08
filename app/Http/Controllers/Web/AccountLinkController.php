<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\RegistrationLinkageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Penautan pendaftaran tamu ke akun lewat kode pendaftaran.
 *
 * Menggantikan auto-claim saat login. Auto-claim hanya sah bila kepemilikan
 * email terbukti, dan server ini belum punya SMTP; kode pendaftaran sebaliknya
 * hanya dipegang pendaftar aslinya.
 */
class AccountLinkController extends Controller
{
    public function store(Request $request, RegistrationLinkageService $linkage): RedirectResponse
    {
        $data = $request->validate([
            'regCode' => ['required', 'string', 'min:4', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/'],
        ], [
            'regCode.required' => 'Masukkan kode pendaftaran Anda.',
            'regCode.min' => 'Kode pendaftaran terlalu pendek.',
            'regCode.regex' => 'Kode pendaftaran hanya berisi huruf, angka, dan tanda hubung.',
        ]);

        $code = Str::upper(trim((string) $data['regCode']));

        /** @var \App\Models\User $user */
        $user = $request->user();

        $status = $linkage->claimWithCode($user, $code);

        if ($status === 'linked') {
            return back()->with('status', 'Pendaftaran '.$code.' berhasil ditautkan ke akun ini.');
        }

        if ($status === 'already') {
            return back()->with('status', 'Pendaftaran '.$code.' sudah tertaut ke akun ini.');
        }

        // Pesan seragam untuk kode tidak dikenal maupun kode milik akun lain.
        return back()->withErrors([
            'regCode' => 'Kode pendaftaran tidak cocok dengan email akun ini.',
        ]);
    }
}
