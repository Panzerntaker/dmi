<?php

namespace App\Services;

use App\Models\Registration;

/**
 * Pembentuk tautan ping WhatsApp admisi (cermin 1:1 dari src/utils/whatsapp.ts).
 */
class WhatsAppService
{
    public function adminNumber(): string
    {
        $raw = (string) config('dmi.contact.whatsapp', '6285161781194');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return $digits !== '' ? $digits : '6285161781194';
    }

    public function buildInquiryUrl(string $name, string $email, ?string $topic, string $message): string
    {
        $lines = [
            '*[PESAN ADMISI WEBSITE - DHARMA MASAGI]*',
            'Nama / Instansi: '.trim($name),
            'Email: '.trim($email),
            'Kebutuhan: '.(trim((string) $topic) !== '' ? trim((string) $topic) : 'Umum'),
            '',
            'Pesan:',
            trim($message),
        ];

        return 'https://wa.me/'.$this->adminNumber().'?text='.rawurlencode(implode("\n", $lines));
    }

    public function buildRegistrationUrl(Registration $registration): string
    {
        $lines = [
            '*[PING PENDAFTARAN BARU - DHARMA MASAGI]*',
            'No. Registrasi: '.$registration->reg_code,
            'Program / Skema: '.$registration->program_title.' ('.strtoupper((string) $registration->scheme).')',
            'Batch: '.$registration->batch_label.' - '.$registration->batch_place,
            'Nama Peserta: '.$registration->full_name,
            'Email: '.$registration->email,
            'WhatsApp: '.$registration->phone,
            'Afiliasi: '.$registration->affiliation,
            'Total Biaya: Rp '.number_format((int) $registration->total_price, 0, ',', '.'),
            '',
            'Mohon konfirmasi ketersediaan kursi & instruksi selanjutnya. Terima kasih.',
        ];

        return 'https://wa.me/'.$this->adminNumber().'?text='.rawurlencode(implode("\n", $lines));
    }
}
