<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseResetPassword;
use App\Support\MailMarkdown;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Notifikasi reset kata sandi untuk aplikasi single-origin (Blade + API).
 *
 * URL tautan dibangun dari config('auth.resets.url') + token + email.
 */
class ResetPasswordNotification extends BaseResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $url = $this->resetUrl($notifiable);
        $brand = (string) config('dmi.name', config('app.name', 'PT. Dharma Masagi Indonesia'));
        $name = trim((string) ($notifiable->display_name ?? $notifiable->name ?? ''));
        $greeting = $name !== '' ? 'Halo, '.MailMarkdown::escape($name).',' : 'Halo,';

        return (new MailMessage())
            ->subject('Atur Ulang Kata Sandi — '.$brand)
            ->greeting($greeting)
            ->line('Anda menerima email ini karena ada permintaan pengaturan ulang kata sandi untuk akun Anda di '.$brand.'.')
            ->action('Atur Ulang Kata Sandi', $url)
            ->line('Tautan ini berlaku selama '.config('auth.passwords.users.expire', 60).' menit.')
            ->line('Jika Anda tidak meminta pengaturan ulang, abaikan email ini.')
            ->salutation("Hormat kami,\n".$brand);
    }

    /**
     * URL formulir reset (`GET /reset-password/{token}?email=...`).
     */
    protected function resetUrl($notifiable): string
    {
        $base = rtrim((string) config('auth.resets.url', rtrim((string) config('app.url'), '/').'/reset-password'), '/');

        return $base
            .'/'.urlencode($this->token)
            .'?email='.urlencode((string) $notifiable->getEmailForPasswordReset());
    }
}
