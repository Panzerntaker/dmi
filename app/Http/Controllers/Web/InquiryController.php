<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Inquiry;
use App\Services\IdentifierService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Formulir pesan admisi. Pesan langsung tersimpan pada tabel inquiries dan
 * tampil di panel admin; tidak ada email keluar (MAIL_MAILER=log).
 */
class InquiryController extends Controller
{
    public function __construct(private readonly IdentifierService $ids) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'topic' => ['nullable', 'string', 'max:100'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        Inquiry::create([
            'id' => $this->ids->makeInquiryId(),
            'full_name' => trim((string) $data['name']),
            'email' => strtolower(trim((string) $data['email'])),
            'topic' => trim((string) ($data['topic'] ?? '')),
            'message' => trim((string) $data['message']),
            'status' => Inquiry::STATUS_NEW,
        ]);

        return redirect()
            ->to(route('kontak').'#formulir-admisi')
            ->with('status', 'Pesan Anda telah dicatat pada kotak masuk admisi TUK-2121-067. Tim kami membalas pada hari kerja 08.00-17.00 WIB.');
    }
}
