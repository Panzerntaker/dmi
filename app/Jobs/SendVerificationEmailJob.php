<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\MailBudget;
use App\Support\PasswordResetAvailability;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Kirim email verifikasi dari worker (pengganti queued closure register,
 * wave-12 lane 1). Payload hanya userId — MailBudget di-resolve via DI di
 * handle(), tidak pernah diserialisasi. Kontrak refund tepat 1x: user
 * hilang atau throw saat kirim -> refund sekali lalu swallow (tries=1,
 * tidak ada retry yang bisa double-refund).
 */
class SendVerificationEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $userId,
        public readonly ?string $budgetToken = null,
    ) {
    }

    public function handle(MailBudget $budget, ?PasswordResetAvailability $availability = null): void
    {
        $availability ??= app(PasswordResetAvailability::class);

        // W38/W39: gate delivery_configured + APP_URL publik supaya email
        // verifikasi tidak pernah membawa tautan localhost atau IP internal.
        if (! (bool) config('mail.delivery_configured', false) || ! $availability->appUrlIsPublic()) {
            $budget->refund($this->budgetToken);

            return;
        }

        $user = User::query()->find($this->userId);

        if ($user === null || $user->isDisabled()) {
            $budget->refund($this->budgetToken);

            return;
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);
            $budget->refund($this->budgetToken);
        }
    }
}
