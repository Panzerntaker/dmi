<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Support\MailMarkdown;
use App\Support\PasswordResetAvailability;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Konfirmasi resmi terdaftar (Enrolled) di kelas — BUKAN struk pembayaran.
 * Enrolled = Registration::STATUS_PAID (EnrolledGroupService).
 *
 * SENGAJA tidak ShouldQueue (W37-K-01): job pengirim sudah antrean (tries=1).
 */
class RegistrationEnrolledNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $regCode,
        public readonly string $fullName,
        public readonly string $programTitle,
        public readonly string $batchLabel,
        public readonly ?string $batchPlace,
        public readonly ?string $batchStartDate,
        public readonly ?string $batchEndDate,
    ) {
    }

    public static function fromRegistration(Registration $registration): self
    {
        $start = $registration->batch_start_date;
        $end = $registration->batch_end_date;

        return new self(
            $registration->reg_code,
            $registration->full_name,
            $registration->program_title,
            $registration->batch_label,
            $registration->batch_place,
            $start !== null ? (string) $start : null,
            $end !== null ? (string) $end : null,
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brand = (string) config('dmi.name', config('app.name', 'PT. Dharma Masagi Indonesia'));
        $schedule = $this->batchStartDate !== null && $this->batchStartDate !== ''
            ? $this->batchStartDate.($this->batchEndDate !== null && $this->batchEndDate !== '' && $this->batchEndDate !== $this->batchStartDate ? ' s.d. '.$this->batchEndDate : '')
            : null;

        $message = (new MailMessage())
            ->subject('Konfirmasi Resmi Terdaftar (Enrolled) — '.$this->programTitle.' — Kode '.$this->regCode.' — '.$brand) // subject tidak dirender Markdown; teks mentah apa adanya
            ->greeting('Halo, '.MailMarkdown::escape($this->fullName).',')
            ->line('Pendaftaran Anda telah dikonfirmasi resmi terdaftar (Enrolled) di kelas berikut:')
            ->line('Program: '.MailMarkdown::escape($this->programTitle))
            ->line('Kode pendaftaran: '.MailMarkdown::escape($this->regCode))
            ->line('Jadwal/batch: '.MailMarkdown::escape($this->batchLabel));

        if ($schedule !== null) {
            $message->line('Tanggal pelaksanaan: '.$schedule);
        }

        if ($this->batchPlace !== null && $this->batchPlace !== '') {
            $message->line('Lokasi/mode kelas: '.MailMarkdown::escape($this->batchPlace));
        }

        $appUrl = (string) config('app.url', '');
        if (PasswordResetAvailability::isPublicUrl($appUrl)) {
            $message->action('Lihat Pendaftaran Anda', rtrim($appUrl, '/').'/akun');
        } else {
            $message->line('Pantau status pendaftaran Anda melalui portal peserta resmi '.$brand.'.');
        }

        $message
            ->line('Simpan kode pendaftaran ini untuk keperluan administrasi kelas.')
            ->line('Apabila Anda tidak merasa mendaftar pada program ini, abaikan email ini atau hubungi admisi kami.')
            ->salutation("Hormat kami,\n".$brand);

        return $message;
    }
}
