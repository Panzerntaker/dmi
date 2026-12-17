<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Inquiry;
use App\Rules\NotDisposableEmail;
use App\Services\IdentifierService;
use App\Services\WhatsAppService;
use App\Support\ContactFormToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;

/**
 * Formulir pesan admisi. Pesan langsung tersimpan pada tabel inquiries dan
 * tampil di panel admin; sekaligus menyiapkan tautan ping WhatsApp admisi.
 */
class InquiryController extends Controller
{
    public function __construct(
        private readonly IdentifierService $ids,
        private readonly WhatsAppService $whatsapp,
        private readonly ContactFormToken $contactTokens,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        // wave-13: strip SEBELUM validasi panjang — '<b></b><i></i>' (14 raw)
        // lolos min:10 tetapi tersimpan '' setelah strip_tags.
        foreach (['name', 'message'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => trim(strip_tags((string) $request->input($field)))]);
            }
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160', new NotDisposableEmail],
            'topic' => ['required', 'string', Rule::in(config('dmi.inquiry_topics'))],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        // F-05: cek anti-bot SETELAH validasi inti agar test validasi
        // name/message tetap melihat error aslinya, bukan error _contact.
        $this->guardAgainstBots($request);

        // Buang markup: pesan ini ditampilkan di panel admin dan dikirim ke
        // WhatsApp; menyimpan HTML mentah hanya mengotori data.
        $name = trim(strip_tags((string) $data['name']));
        $email = strtolower(trim((string) $data['email']));
        $topic = trim((string) ($data['topic'] ?? ''));
        $message = trim(strip_tags((string) $data['message']));

        Inquiry::create([
            'id' => $this->ids->makeInquiryId(),
            'full_name' => $name,
            'email' => $email,
            'topic' => $topic,
            'message' => $message,
            'status' => Inquiry::STATUS_NEW,
        ]);

        $waUrl = $this->whatsapp->buildInquiryUrl($name, $email, $topic, $message);
        $prev = (string) url()->previous();
        $target = (str_contains($prev, '/kontak') || $prev === '' || str_ends_with($prev, '/masuk'))
            ? route('kontak').'#formulir-admisi'
            : route('home').'#formulir-admisi';

        return redirect()
            ->to($target)
            ->with('status', 'Pesan Anda telah dicatat pada kotak masuk admisi PT Dharma Masagi Indonesia. Tim kami membalas pada hari kerja 08.00-17.00 WIB.')
            ->with('wa_ping_url', $waUrl)
            ->with('wa_ping_label', 'Lanjut Kirim Ping ke WhatsApp Admisi')
            ->with('wa_ping_auto', true);
    }

    /**
     * F-05: honeypot + token HMAC berumur. Hanya untuk form kontak WEB;
     * /api/inquiries tidak memakai guard ini.
     */
    private function guardAgainstBots(Request $request): void
    {
        // Honeypot: input berada off-screen dan seharusnya selalu kosong.
        $honeypot = $request->input(ContactFormToken::HONEYPOT);
        if (is_array($honeypot) || (is_string($honeypot) && trim($honeypot) !== '')) {
            throw ValidationException::withMessages([
                '_contact' => 'Pesan tidak dapat dikirim. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        $rawToken = $request->input(ContactFormToken::INPUT);
        $problem = $this->contactTokens->problem(is_string($rawToken) ? $rawToken : null);
        if ($problem === null) {
            return;
        }

        $messages = [
            'missing' => 'Sesi formulir tidak ditemukan. Muat ulang halaman lalu kirim kembali.',
            'invalid' => 'Token keamanan formulir tidak valid. Muat ulang halaman lalu kirim kembali.',
            'too_fast' => 'Pesan dikirim terlalu cepat. Tunggu beberapa detik lalu kirim kembali.',
            'expired' => 'Halaman formulir sudah terlalu lama terbuka. Muat ulang halaman lalu kirim kembali.',
        ];

        throw ValidationException::withMessages([
            '_contact' => $messages[$problem] ?? $messages['invalid'],
        ]);
    }
}
