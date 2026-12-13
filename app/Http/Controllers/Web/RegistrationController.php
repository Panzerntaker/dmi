<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegistrationRequest;
use App\Models\Program;
use App\Services\RegistrationIntakeService;
use App\Services\VerificationSecurityService;
use App\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
        private readonly VerificationSecurityService $captcha,
    ) {}

    /**
     * GET /daftar/captcha — tantangan captcha pendaftaran untuk user login
     * (modal katalog me-refresh dari sini; halaman program memakai sesi awal).
     */
    public function captcha(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return response()->json($this->captcha->makeRegistrationChallenge((string) $user->uid, (string) ($request->ip() ?: '127.0.0.1')));
    }

    public function store(RegistrationRequest $request): RedirectResponse
    {
        $user = $request->user();
        if ($user === null || ! $this->captcha->verifyRegistrationChallenge($request, (string) $user->uid)) {
            throw ValidationException::withMessages([
                '_challenge' => 'Verifikasi anti-bot tidak valid atau sudah kedaluwarsa. Muat ulang CAPTCHA lalu coba lagi.',
            ]);
        }

        $program = Program::query()->findOrFail($request->input('programId'));

        // Intake yang menolak SETELAH captcha lolos tidak boleh membakar
        // token sekali pakai: refund agar retry terkoreksi bisa memakai token
        // sama. Submit sukses tetap mengklaimnya (replay ditolak).
        try {
            $registration = $this->intake->register(
                program: $program,
                batchIndex: $request->batchIndex(),
                input: $request->intakePayload(),
                user: $request->user(),
                ip: $request->ip(),
            );
        } catch (ValidationException $e) {
            $this->captcha->releaseRegistrationChallenge($request);
            throw $e;
        }

        return redirect()
            ->route('program', ['program' => $program->id])
            ->with('status', 'Pendaftaran diterima. Kode pendaftaran Anda: '.$registration->reg_code.'. Simpan kode ini untuk konfirmasi ke admisi.')
            ->with('reg_code', $registration->reg_code)
            ->with('wa_ping_url', $this->whatsapp->buildRegistrationUrl($registration))
            ->with('wa_ping_label', 'Kirim Ping Pendaftaran ke WhatsApp Admisi')
            ->with('wa_ping_auto', true);
    }
}
