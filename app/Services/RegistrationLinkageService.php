<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Tautkan pendaftaran tamu ke akun pemilik email yang sama.
 *
 * Registrasi guest disimpan dengan `user_uid = ''`; `mine()` memfilter
 * `user_uid = uid` dan `cancel()` menolak baris tanpa pemilik. Akibatnya
 * pendaftaran tamu memegang kursi tetapi tidak bisa dilihat atau dibatalkan
 * oleh siapa pun — termasuk orang yang emailnya tercatat di baris itu.
 *
 * Penautan dilakukan saat login (dan saat email diverifikasi) karena di titik
 * itu kepemilikan akun sudah dibuktikan dengan kata sandi. Risikonya: siapa pun
 * yang mendaftar sebagai tamu memakai email orang lain akan "menitipkan" baris
 * di portal pemilik email tersebut — pemilik bisa melihat dan membatalkannya,
 * dan tidak ada data baru yang terbuka bagi pendaftar tamu itu.
 */
final class RegistrationLinkageService
{
    public function claimForUser(User $user, string $reason = 'login'): int
    {
        $email = strtolower(trim((string) $user->email));

        if ($email === '') {
            return 0;
        }

        $claimed = Registration::query()
            ->where('user_uid', '')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->update(['user_uid' => (string) $user->uid, 'updated_at' => now()]);

        if ($claimed > 0) {
            Log::info('registration.claimed', [
                'uid' => $user->uid,
                'email_hash' => sha1($email),
                'count' => $claimed,
                'reason' => $reason,
            ]);
        }

        return (int) $claimed;
    }
}
