<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Middleware\BindSessionToPassword;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Ganti kata sandi mandiri lewat portal akun.
 *
 * Sebelumnya pengguna yang diberi kata sandi sementara oleh admin tidak
 * punya jalur untuk menggantinya (reset email nonaktif), sehingga sandi
 * sementara menjadi permanen. Controller ini menutup jalur tersebut:
 * verifikasi sandi lama, tolak sandi baru yang sama, simpan hash baru,
 * cabut token API, putar remember_token, dan bersihkan flag wajib-ganti.
 *
 * Sesi web perangkat ini dipertahankan dengan menandai ulang cap hash
 * (`forgetCurrentHash()` + `stamp()`); sesi perangkat lain mati sendiri
 * karena BindSessionToPassword membandingkan cap hash lamanya dengan hash
 * baru di database.
 */
class AccountPasswordController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'password' => [
                'required',
                'string',
                'max:200',
                'confirmed',
                Password::min(10)->letters()->numbers(),
            ],
        ], [
            'current_password.required' => 'Masukkan kata sandi Anda saat ini.',
            'current_password.max' => 'Kata sandi saat ini maksimal 200 karakter.',
            'password.required' => 'Masukkan kata sandi baru.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
            'password.max' => 'Kata sandi baru maksimal 200 karakter.',
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check((string) $data['current_password'], (string) $user->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak cocok.',
            ]);
        }

        if (Hash::check((string) $data['password'], (string) $user->getAuthPassword())) {
            throw ValidationException::withMessages([
                'password' => 'Kata sandi baru harus berbeda dari kata sandi saat ini.',
            ]);
        }

        $user->forceFill([
            'password' => Hash::make((string) $data['password']),
            'must_change_password' => false,
            'remember_token' => Str::random(60),
        ])->save();

        // Semua token API lama dicabut: token yang sudah beredar tidak boleh
        // bertahan setelah kredensial diganti.
        $user->tokens()->delete();

        // Hash baru di tengah request: buang memo hash milik request ini agar
        // middleware penulisan-cap sesudah respons membaca hash BARU dari DB,
        // lalu tulis cap baru ke sesi yang sedang dipakai agar tidak ikut
        // ter-logout. Cap lama di sesi perangkat lain tidak akan cocok.
        BindSessionToPassword::forgetCurrentHash($request, $user->getKey());
        BindSessionToPassword::stamp($request);

        return back()->with('status', 'Kata sandi berhasil diubah. Sesi di perangkat lain dan token API lama telah dicabut.');
    }
}
