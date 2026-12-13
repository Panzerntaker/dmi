<?php

namespace App\Notifications;

use App\Models\Registration;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Konfirmasi resmi terdaftar (Enrolled) di kelas — BUKAN struk pembayaran.
 * Enrolled = Registration::STATUS_PAID (EnrolledGroupService). Dikirim oleh
 * SendRegistrationEnrolledEmailJob setelah transisi status admin.
 *
 * SENGAJA tidak ShouldQueue (W37-K-01): job pengirim sudah antrean
 * (tries=1); notifikasi queued di dalamnya mengantrekan job kedua
 * SendQueuedNotifications yang mewarisi --tries worker (3) sehingga
 * kegagalan SMTP transient mengirim email ganda. Satu antrean, satu tries.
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
        $schedule = $this->batchStartDate !== null && $this->batchStartDate !== ''
            ? $this->batchStartDate.($this->batchEndDate !== null && $this->batchEndDate !== '' && $this->batchEndDate !== $this->batchStartDate ? ' s.d. '.$this->batchEndDate : '')
            : null;

        $message = (new MailMessage())
            ->subject('Konfirmasi Resmi Terdaftar (Enrolled) — '.$this->programTitle.' — Kode '.$this->regCode.' — '.config('app.name', 'Dharma Masagi'))
            ->greeting('Halo, '.$this->fullName.'.')
            ->line('Pendaftaran Anda telah dikonfirmasi resmi terdaftar (Enrolled) di kelas berikut:')
            ->line('Program: '.$this->programTitle)
            ->line('Kode pendaftaran: '.$this->regCode)
            ->line('Jadwal/batch: '.$this->batchLabel);

        if ($schedule !== null) {
            $message->line('Tanggal pelaksanaan: '.$schedule);
        }

        if ($this->batchPlace !== null && $this->batchPlace !== '') {
            $message->line('Lokasi/mode kelas: '.$this->batchPlace);
        }

        $message
            ->action('Lihat Pendaftaran Anda', rtrim((string) config('app.url', ''), '/').'/akun')
            ->line('Simpan kode pendaftaran ini untuk keperluan administrasi kelas.')
            ->line('Apabila Anda tidak merasa mendaftar pada program ini, abaikan email ini atau hubungi admisi.');

        return $message;
    }
}
