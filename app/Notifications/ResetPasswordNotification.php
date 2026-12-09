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

    /**
     * URL formulir reset.
     *
     * Bentuknya HARUS cocok dengan route terdaftar `GET /reset-password/{token}`
     * (routes/web.php). Sebelumnya dibangun `/reset-password?token=...`, yang
     * tidak cocok dengan route mana pun sehingga setiap tautan di email
     * berakhir 404 — reset mustahil diselesaikan walau emailnya terkirim.
     * Email tetap dikirim sebagai query karena formulir membutuhkannya
     * (token saja tidak mengidentifikasi akun).
     */
    protected function resetUrl($notifiable): string
    {
        $base = rtrim((string) config('auth.resets.url', rtrim((string) config('app.url'), '/').'/reset-password'), '/');

        return $base
            .'/'.urlencode($this->token)
            .'?email='.urlencode((string) $notifiable->getEmailForPasswordReset());
    }
}
