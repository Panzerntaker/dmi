<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\MailBudget;
use App\Support\PasswordResetAvailability;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Password;

/**
 * Kirim tautan reset kata sandi dari worker (pengganti queued closure
 * forgot, wave-12 lane 1). Payload hanya email — MailBudget di-resolve via
 * DI di handle(). Refund tepat 1x di SATU titik pasca-cek status: exception
 * broker -> $status null -> refund sekali; RESET_LINK_SENT -> tanpa refund.
 * Jangan pindah refund ke dalam catch (bug double-refund historis).
 */
class SendPasswordResetLinkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $email,
        public readonly ?string $budgetToken = null,
    ) {
    }

    public function handle(MailBudget $budget, ?PasswordResetAvailability $availability = null): void
    {
        $availability ??= app(PasswordResetAvailability::class);

        // W38/W39: gate delivery_configured + URL reset publik — tanpa kedua
        // syarat broker tidak dipanggil (tidak ada token terbuat / URL internal).
        if (! $availability->isAvailable()) {
            $budget->refund($this->budgetToken);

            return;
        }

        $user = User::query()->where('email', $this->email)->first();
        if ($user === null || $user->isDisabled()) {
            $budget->refund($this->budgetToken);

            return;
        }

        try {
            $status = Password::sendResetLink(['email' => $this->email]);
        } catch (\Throwable $e) {
            // Kegagalan infra (mis. tabel token hilang) tidak boleh menjadi
            // 500: cukup dilaporkan, lalu refund sekali via cek di bawah.
            report($e);
            $status = null;
        }

        if ($status !== Password::RESET_LINK_SENT) {
            $budget->refund($this->budgetToken);
        }
    }
}
