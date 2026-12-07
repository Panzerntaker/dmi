<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as BaseVerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Tautan verifikasi email untuk aplikasi single-origin (Blade + API).
 *
 * `VerifyEmail` bawaan membangun URL lewat route `verification.verify` dengan
 * parameter `id`/`hash` bertanda tangan. Kelas ini hanya memperbaiki teksnya
 * agar berbahasa Indonesia dan menyebut masa berlaku tautan.
 */
class VerifyEmailNotification extends BaseVerifyEmail
{
    public function toMail($notifiable): MailMessage
    {
        $url = $this->verificationUrl($notifiable);

        return (new MailMessage())
            ->subject('Verifikasi Alamat Email — '.config('app.name'))
            ->line('Terima kasih telah mendaftar di '.config('app.name').'.')
            ->line('Klik tombol di bawah untuk memverifikasi alamat email Anda.')
            ->action('Verifikasi Email', $url)
            ->line('Tautan ini berlaku selama '.config('auth.verification.expire', 60).' menit.')
            ->line('Jika Anda tidak membuat akun, abaikan email ini.');
    }
}
