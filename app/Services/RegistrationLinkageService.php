<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Tautkan pendaftaran tamu ke akun pemiliknya.
 *
 * Registrasi guest disimpan dengan `user_uid = ''`. Baris seperti itu memegang
 * kursi tetapi tidak bisa dilihat maupun dibatalkan siapa pun, sehingga kuota
 * tersandera sampai hold kedaluwarsa.
 *
 * Ada DUA jalan penautan, dan bedanya menentukan:
 *
 * 1. `claimForUser()` — otomatis saat login, HANYA bila kepemilikan email
 *    benar-benar terbukti (pengiriman email aktif + email sudah diverifikasi).
 * 2. `claimWithCode()` — manual lewat portal dengan memasukkan kode
 *    pendaftaran, yang hanya dipegang pendaftar aslinya.
 *
 * Jalan (1) tidak sah tanpa verifikasi: siapa pun bisa membuat akun memakai
 * alamat email orang lain, lalu mengklaim seluruh baris tamu beremail itu —
 * termasuk membatalkannya dan melepas kursinya. Server ini memakai
 * `MAIL_MAILER=log`, jadi verifikasi belum tersedia; karena itu auto-claim
 * praktis nonaktif dan jalur (2) yang dipakai sehari-hari.
 */
final class RegistrationLinkageService
{
    public function claimForUser(User $user, string $reason = 'login'): int
    {
        if (! $this->emailOwnershipProven($user)) {
            return 0;
        }

        $email = strtolower(trim((string) $user->email));

        if ($email === '') {
            return 0;
        }

        $claimed = Registration::query()
            ->where('user_uid', '')
            ->where('email', $email) // MARIA-P2-12: kolasi ci
            ->update(['user_uid' => (string) $user->uid, 'updated_at' => now()]);

        $this->logClaim($user, $email, (int) $claimed, $reason);

        return (int) $claimed;
    }

    /**
     * Tautkan satu baris berdasarkan kode pendaftaran.
     *
     * Kode hanya diberikan sekali, saat pendaftaran dibuat. Memilikinya berarti
     * memegang bukti pendaftaran itu, sehingga penautan tidak bergantung pada
     * SMTP yang belum tersedia di deployment ini.
     *
     * @return string 'linked' (baru ditautkan) | 'already' (sudah milik akun ini) | 'failed'
     */
    public function claimWithCode(User $user, string $regCode): string
    {
        $code = strtoupper(trim($regCode));

        if ($code === '') {
            return 'failed';
        }

        $email = strtolower(trim((string) $user->email));

        if ($email === '') {
            return 'failed';
        }

        $registration = Registration::query()
            ->where('reg_code', $code) // MARIA-P2-12: kolasi ci
            ->first();

        // Seluruh kegagalan dijawab seragam. Membedakan "kode tidak ada" dari
        // "kode milik orang lain" hanya memberi penyerang alat enumerasi kode.
        if ($registration === null) {
            return 'failed';
        }

        if (strtolower(trim((string) $registration->email)) !== $email) {
            return 'failed';
        }

        if ((string) $registration->user_uid === (string) $user->uid) {
            return 'already';
        }

        if ((string) $registration->user_uid !== '') {
            return 'failed';
        }

        // wave-17 H2-F6: UPDATE bersyarat — klaim konkuren kedua tidak
        // boleh menimpa diam-diam (lost update) seperti pola claimForUser.
        $affected = Registration::query()
            ->where('reg_code', $code) // MARIA-P2-12: kolasi ci
            ->where('user_uid', '')
            ->where('email', $email) // MARIA-P2-12: kolasi ci
            ->update(['user_uid' => (string) $user->uid, 'updated_at' => now()]);

        if ($affected !== 1) {
            return 'failed';
        }

        $this->logClaim($user, $email, 1, 'reg-code');

        return 'linked';
    }

    /**
     * Kepemilikan email baru terbukti bila pengiriman email aktif DAN akun
     * sudah memverifikasi. Tanpa keduanya, alamat email hanyalah klaim.
     */
    private function emailOwnershipProven(User $user): bool
    {
        if (! (bool) config('mail.delivery_configured', false)) {
            return false;
        }

        return method_exists($user, 'hasVerifiedEmail') && $user->hasVerifiedEmail();
    }

    private function logClaim(User $user, string $email, int $count, string $reason): void
    {
        if ($count < 1) {
            return;
        }

        Log::info('registration.claimed', [
            'uid' => $user->uid,
            'email_hash' => sha1($email),
            'count' => $count,
            'reason' => $reason,
        ]);
    }
}
