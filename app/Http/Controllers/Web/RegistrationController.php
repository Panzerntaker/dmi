<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegistrationRequest;
use App\Models\Program;
use App\Services\RegistrationIntakeService;
use App\Services\WhatsAppService;
use Illuminate\Http\RedirectResponse;

/**
 * Pendaftaran program dari formulir HTML biasa (bukan JSON API).
 *
 * Aturan domain — harga dihitung ulang di server, program harus aktif, duplikat,
 * batas hold per IP, dan klaim kursi — seluruhnya berada di
 * RegistrationIntakeService agar identik dengan jalur API. Controller ini hanya
 * mengurus transport: redirect, flash message, dan tautan WhatsApp.
 */
class RegistrationController extends Controller
{
    public function __construct(
        private readonly RegistrationIntakeService $intake,
        private readonly WhatsAppService $whatsapp,
    ) {}

    public function store(RegistrationRequest $request): RedirectResponse
    {
        $program = Program::query()->findOrFail($request->input('programId'));

        $registration = $this->intake->register(
            program: $program,
            batchIndex: $request->batchIndex(),
            input: $request->intakePayload(),
            user: $request->user(),
            ip: $request->ip(),
        );

        return redirect()
            ->route('program', ['program' => $program->id])
            ->with('status', 'Pendaftaran diterima. Kode pendaftaran Anda: '.$registration->reg_code.'. Simpan kode ini untuk konfirmasi ke admisi.')
            ->with('reg_code', $registration->reg_code)
            ->with('wa_ping_url', $this->whatsapp->buildRegistrationUrl($registration))
            ->with('wa_ping_label', 'Kirim Ping Pendaftaran ke WhatsApp Admisi')
            ->with('wa_ping_auto', true);
    }
}
