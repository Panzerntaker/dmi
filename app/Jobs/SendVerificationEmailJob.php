<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\MailBudget;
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

    public function handle(MailBudget $budget): void
    {
        // W38 (W37-O-02): gate delivery_configured paritas Enrolled — tanpa
        // delivery nyata jangan kirim; refund 1x lalu selesai.
        if (! (bool) config('mail.delivery_configured', false)) {
            $budget->refund($this->budgetToken);

            return;
        }

        $user = User::query()->find($this->userId);

        if ($user === null) {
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
