<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Notifikasi reset kata sandi untuk SPA single-origin.
 *
 * Route `password.reset` milik Laravel web tidak terdaftar di aplikasi API ini,
 * sehingga URL tautan dibangun dari config('auth.resets.url') + token + email.
 */
class ResetPasswordNotification extends BaseResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $url = $this->resetUrl($notifiable);

        return (new MailMessage())
            ->subject('Atur Ulang Kata Sandi — '.config('app.name'))
            ->line('Anda menerima email ini karena ada permintaan pengaturan ulang kata sandi untuk akun Anda.')
            ->action('Atur Ulang Kata Sandi', $url)
            ->line('Tautan ini berlaku selama '.config('auth.passwords.users.expire', 60).' menit.')
            ->line('Jika Anda tidak meminta pengaturan ulang, abaikan email ini.');
    }

    protected function resetUrl($notifiable): string
    {
        $base = (string) config('auth.resets.url', rtrim((string) config('app.url'), '/').'/reset-password');

        return $base
            .'?token='.urlencode($this->token)
            .'&email='.urlencode((string) $notifiable->getEmailForPasswordReset());
    }
}
