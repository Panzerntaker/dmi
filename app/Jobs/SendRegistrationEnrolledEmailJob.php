<?php

namespace App\Jobs;

use App\Models\Registration;
use App\Notifications\RegistrationEnrolledNotification;
use App\Support\MailBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Kirim email konfirmasi Enrolled dari worker (pola SendVerificationEmailJob).
 * Payload hanya regCode; budgetToken diserahkan eksplisit untuk refund 1x.
 */
class SendRegistrationEnrolledEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $regCode,
        public readonly ?string $budgetToken = null,
    ) {
    }

    public function handle(MailBudget $budget): void
    {
        $registration = Registration::query()->whereKey($this->regCode)->first();

        if ($registration === null) {
            $budget->refund($this->budgetToken);

            return;
        }

        // W29-BE-02: jangan kirim bila status berubah sebelum worker pickup.
        if ($registration->status !== Registration::STATUS_PAID) {
            $budget->refund($this->budgetToken);

            return;
        }

        if (! (bool) config('mail.delivery_configured', false)) {
            $budget->refund($this->budgetToken);

            return;
        }

        $email = trim((string) $registration->email);
        if ($email === '') {
            $budget->refund($this->budgetToken);

            return;
        }

        try {
            (new AnonymousNotifiable())->route('mail', $email)
                ->notify(RegistrationEnrolledNotification::fromRegistration($registration));
        } catch (\Throwable $e) {
            report($e);
            $budget->refund($this->budgetToken);
        }
    }

    /**
     * Dipanggil controller SETELAH commit (DB::afterCommit). Bila budget habis
     * atau delivery tak terkonfigurasi: log terstruktur + skip bersih.
     */
    public static function dispatchAfterCommit(Registration $registration, MailBudget $budget): void
    {
        if (! (bool) config('mail.delivery_configured', false)) {
            Log::info('enrolled email skipped: delivery not configured', ['reg_code' => $registration->reg_code]);

            return;
        }

        $token = $budget->reserve();
        if ($token === null) {
            Log::warning('enrolled email skipped: mail budget exhausted', ['reg_code' => $registration->reg_code]);

            return;
        }

        try {
            self::dispatch($registration->reg_code, $token);
        } catch (\Throwable $e) {
            $budget->refund($token);
            report($e);
            Log::warning('enrolled email dispatch failed, budget refunded', ['reg_code' => $registration->reg_code]);
        }
    }
}
