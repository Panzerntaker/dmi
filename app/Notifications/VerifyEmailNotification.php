<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as BaseVerifyEmail;
use App\Support\MailMarkdown;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Tautan verifikasi email untuk aplikasi single-origin (Blade + API).
 *
 * `VerifyEmail` bawaan membangun URL lewat route `verification.verify` dengan
 * parameter `id`/`hash` bertanda tangan. Kelas ini memastikan seluruh salinan
 * email berbahasa Indonesia dengan identitas serta kontak resmi DMI.
 */
class VerifyEmailNotification extends BaseVerifyEmail
{
    public function toMail($notifiable): MailMessage
    {
        $url = $this->verificationUrl($notifiable);
        $brand = (string) config('dmi.name', config('app.name', 'PT. Dharma Masagi Indonesia'));
        $name = trim((string) ($notifiable->display_name ?? $notifiable->name ?? ''));
        $greeting = $name !== '' ? 'Halo, '.MailMarkdown::escape($name).',' : 'Halo,';

        return (new MailMessage())
            ->subject('Verifikasi Alamat Email — '.$brand)
            ->greeting($greeting)
            ->line('Terima kasih telah mendaftar di '.$brand.'.')
            ->line('Klik tombol di bawah untuk memverifikasi alamat email Anda.')
            ->action('Verifikasi Email', $url)
            ->line('Tautan ini berlaku selama '.config('auth.verification.expire', 60).' menit.')
            ->line('Jika Anda tidak membuat akun, abaikan email ini.')
            ->salutation("Hormat kami,\n".$brand);
    }
}
