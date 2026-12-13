<?php

namespace Tests\Feature;

use App\Jobs\SendRegistrationEnrolledEmailJob;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationEnrolledNotification;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrchWave27RegistrationCaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function payload(User $user, array $overrides = []): array
    {
        return array_merge([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Wave27',
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    private function account(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }

    public function test_api_registration_without_captcha_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('tanpa.captcha.api@example.com');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['_challenge']);

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_api_registration_wrong_answer_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('salah.captcha.api@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user, [
                '_challenge_token' => $captcha['_challenge_token'],
                '_challenge_answer' => '0000000000000000',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['_challenge']);
    }

    public function test_api_registration_tampered_token_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('tamper.api@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);
        $tampered = strrev($captcha['_challenge_token']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user, [
                '_challenge_token' => $tampered,
                '_challenge_answer' => $captcha['_challenge_answer'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['_challenge']);
    }

    public function test_api_registration_other_user_token_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $owner = $this->account('pemilik.api@example.com');
        $other = $this->account('orang.lain.api@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $owner->uid);

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/registrations', $this->payload($other, $captcha))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['_challenge']);
    }

    public function test_api_registration_valid_captcha_is_201_and_replay_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('replay.api@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user, $captcha))
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user, $captcha))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['_challenge']);
    }

    public function test_api_challenge_endpoint_requires_auth_and_returns_pow(): void
    {
        $this->getJson('/api/registrations/challenge')->assertStatus(401);

        $user = $this->account('challenge.api@example.com');
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/registrations/challenge')
            ->assertOk()
            ->assertJsonPath('mode', 'pow')
            ->assertJsonStructure(['mode', 'challenge', 'difficulty', 'token', 'prompt']);
    }

    public function test_web_registration_without_captcha_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('tanpa.captcha.web@example.com');

        $this->actingAs($user)
            ->post('/daftar', $this->payload($user))
            ->assertSessionHasErrors('_challenge');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_web_registration_valid_captcha_redirects_and_replay_fails(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('valid.web@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        $this->actingAs($user)
            ->post('/daftar', $this->payload($user, $captcha))
            ->assertRedirect();

        $this->assertSame(1, Registration::query()->count());

        $this->actingAs($user)
            ->post('/daftar', $this->payload($user, $captcha))
            ->assertSessionHasErrors('_challenge');
    }

    public function test_web_registration_other_user_token_is_422(): void
    {
        $this->withoutRegistrationCaptcha();
        $owner = $this->account('pemilik.web@example.com');
        $other = $this->account('orang.lain.web@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $owner->uid);

        $this->actingAs($other)
            ->post('/daftar', $this->payload($other, $captcha))
            ->assertSessionHasErrors('_challenge');
    }

    public function test_web_captcha_endpoint_returns_pow_for_logged_in_user(): void
    {
        $user = $this->account('endpoint.web@example.com');

        $this->actingAs($user)
            ->getJson('/daftar/captcha')
            ->assertOk()
            ->assertJsonPath('mode', 'pow')
            ->assertJsonStructure(['mode', 'challenge', 'difficulty', 'token', 'prompt']);
    }

    public function test_enrolled_email_dispatched_only_when_becoming_paid_api(): void
    {
        Queue::fake([SendRegistrationEnrolledEmailJob::class]);
        config(['mail.delivery_configured' => true, 'dmi.mail_daily_budget' => 450]);
        Cache::forget(app(MailBudget::class)->key());

        $admin = User::factory()->admin()->create(['email' => 'admin.enrolled.api@example.com']);
        $user = $this->account('enrolled.api@example.com');

        $created = $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload($user))->assertCreated();
        $regCode = $created->json('regCode');
        $this->assertNotEmpty($regCode);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$regCode, ['status' => 'confirmed'])
            ->assertOk();
        Queue::assertNotPushed(SendRegistrationEnrolledEmailJob::class);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$regCode, ['status' => 'paid'])
            ->assertOk();
        Queue::assertPushed(SendRegistrationEnrolledEmailJob::class, 1);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$regCode, ['status' => 'paid'])
            ->assertOk();
        Queue::assertPushed(SendRegistrationEnrolledEmailJob::class, 1);
    }

    public function test_enrolled_email_dispatched_only_when_becoming_paid_web(): void
    {
        Queue::fake([SendRegistrationEnrolledEmailJob::class]);
        config(['mail.delivery_configured' => true, 'dmi.mail_daily_budget' => 450]);
        Cache::forget(app(MailBudget::class)->key());

        $admin = User::factory()->admin()->create(['email' => 'admin.enrolled.web@example.com']);
        $user = $this->account('enrolled.web@example.com');

        $this->actingAs($user)->post('/daftar', $this->payload($user))->assertRedirect();
        $registration = Registration::query()->firstOrFail();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, ['status' => 'paid'])
            ->assertRedirect();
        Queue::assertPushed(SendRegistrationEnrolledEmailJob::class, 1);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, ['status' => 'paid'])
            ->assertRedirect();
        Queue::assertPushed(SendRegistrationEnrolledEmailJob::class, 1);
    }

    public function test_enrolled_email_not_dispatched_on_rollback(): void
    {
        Queue::fake([SendRegistrationEnrolledEmailJob::class]);
        config(['mail.delivery_configured' => true, 'dmi.mail_daily_budget' => 450]);
        Cache::forget(app(MailBudget::class)->key());

        $admin = User::factory()->admin()->create(['email' => 'admin.rollback@example.com']);
        $user = $this->account('rollback@example.com');
        $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload($user))->assertCreated();
        $registration = Registration::query()->firstOrFail();

        try {
            DB::transaction(function () use ($registration): void {
                $registration->forceFill(['status' => Registration::STATUS_PAID])->save();
                DB::afterCommit(function (): void {
                    SendRegistrationEnrolledEmailJob::dispatchAfterCommit(
                        Registration::query()->firstOrFail(),
                        app(MailBudget::class)
                    );
                });
                throw new \RuntimeException('rollback probe');
            });
        } catch (\RuntimeException) {
        }

        Queue::assertNotPushed(SendRegistrationEnrolledEmailJob::class);
        $this->assertSame(Registration::STATUS_PENDING, Registration::query()->firstOrFail()->status);
    }

    public function test_enrolled_job_skips_cleanly_when_budget_exhausted(): void
    {
        config(['mail.delivery_configured' => true, 'dmi.mail_daily_budget' => 450]);
        $budget = app(MailBudget::class);
        Cache::put($budget->key(), $budget->limit(), now()->addDay());

        $user = $this->account('budget@example.com');
        $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload($user))->assertCreated();
        $registration = Registration::query()->firstOrFail();

        \Illuminate\Support\Facades\Notification::fake();
        SendRegistrationEnrolledEmailJob::dispatchAfterCommit($registration, $budget);
        \Illuminate\Support\Facades\Notification::assertNothingSent();

        // dispatchAfterCommit = satu-satunya jalur controller; budget penuh => skip bersih.
    }

    public function test_enrolled_notification_contains_enrolled_details(): void
    {
        $user = $this->account('notif.details@example.com');
        $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload($user))->assertCreated();
        $registration = Registration::query()->firstOrFail();
        $notification = RegistrationEnrolledNotification::fromRegistration($registration);

        $this->assertStringContainsString((string) $registration->reg_code, $notification->toMail(new \Illuminate\Notifications\AnonymousNotifiable())->subject);
        $rendered = $notification->toMail(new \Illuminate\Notifications\AnonymousNotifiable())->render();
        $this->assertStringContainsString('Enrolled', $rendered);
        $this->assertStringContainsString((string) $registration->reg_code, $rendered);
        $this->assertStringContainsString((string) $registration->program_title, $rendered);
        $this->assertStringContainsString('/akun', $rendered);
    }

    public function test_orphan_batch_transition_is_rejected_but_placeholder_allowed(): void
    {
        Queue::fake([SendRegistrationEnrolledEmailJob::class]);
        config(['mail.delivery_configured' => true, 'dmi.mail_daily_budget' => 450]);
        Cache::forget(app(MailBudget::class)->key());

        $admin = User::factory()->admin()->create(['email' => 'admin.orphan@example.com']);

        $orphan = Registration::query()->create([
            'reg_code' => 'DMI-REG-202612-BI-ORPHAN1',
            'program_id' => 'bi-analyst',
            'batch_label' => 'Batch yang Sudah Dihapus',
            'name' => 'Peserta Orphan',
            'full_name' => 'Peserta Orphan',
            'program_title' => 'Data Analyst',
            'scheme' => 'reguler',
            'batch_place' => 'Lab Uji',
            'total_price' => 0,
            'email' => 'orphan.batch@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'status' => Registration::STATUS_EXPIRED,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$orphan->reg_code, ['status' => 'confirmed'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        Queue::assertNotPushed(SendRegistrationEnrolledEmailJob::class);

        $placeholder = Registration::query()->create([
            'reg_code' => 'DMI-REG-202612-BI-PLACEH1',
            'program_id' => 'bi-analyst',
            'batch_label' => 'Jadwal Menyusul',
            'name' => 'Peserta Placeholder',
            'full_name' => 'Peserta Placeholder',
            'program_title' => 'Data Analyst',
            'scheme' => 'reguler',
            'batch_place' => 'Lab Uji',
            'total_price' => 0,
            'email' => 'placeholder.batch@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'status' => Registration::STATUS_EXPIRED,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$placeholder->reg_code, ['status' => 'confirmed'])
            ->assertOk();
    }

    public function test_api_idempotency_retry_returns_cached_without_new_captcha(): void
    {
        $user = $this->account('idem.retry@example.com');
        $key = 'w27-idem-'.bin2hex(random_bytes(4));

        $first = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/registrations', $this->payload($user))
            ->assertCreated();
        $regCode = $first->json('data.regCode');

        $this->withoutRegistrationCaptcha();
        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/registrations', $this->payload($user))
            ->assertCreated()
            ->assertJsonPath('data.regCode', $regCode);
        $this->assertSame(1, Registration::query()->count());
    }

    public function test_enrolled_dispatch_failure_refunds_budget_and_does_not_throw(): void
    {
        config(['mail.delivery_configured' => true, 'dmi.mail_daily_budget' => 450]);
        $budget = app(MailBudget::class);
        Cache::forget($budget->key());

        $user = $this->account('dispatch.fail@example.com');
        $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload($user))->assertCreated();
        $registration = Registration::query()->firstOrFail();

        Queue::fake();
        $before = $budget->used();
        Queue::shouldReceive('push')->andThrow(new \RuntimeException('queue down simulated'));
        // dispatchAfterCommit must swallow queue failure, refund, never throw.
        SendRegistrationEnrolledEmailJob::dispatchAfterCommit($registration, $budget);
        $this->assertSame($before, $budget->used());
    }

    public function test_web_intake_validation_failure_does_not_burn_captcha_token(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('retry.intake.web@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        // batchIndex di luar rentang lolos validator max:50 tapi ditolak
        // assertBatchSelectable intake — token sudah terverifikasi sebelum itu.
        // first dengan batchIndex sama: retry memakai token sama persis.
        $this->actingAs($user)
            ->post('/daftar', $this->payload($user, $captcha + ['batchIndex' => 99]))
            ->assertSessionHasErrors('batchIndex');
        $this->assertSame(0, Registration::query()->count());

        $this->actingAs($user)
            ->post('/daftar', $this->payload($user, $captcha + ['batchIndex' => 0]))
            ->assertRedirect();
        $this->assertSame(1, Registration::query()->count());
    }

    public function test_api_intake_validation_failure_does_not_burn_captcha_token(): void
    {
        $this->withoutRegistrationCaptcha();
        $user = $this->account('retry.intake.api@example.com');
        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user, $captcha + ['batchIndex' => 99]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['batchIndex']);
        $this->assertSame(0, Registration::query()->count());

        $second = $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user, $captcha + ['batchIndex' => 0]))
            ->assertCreated()
            ->assertJsonPath('regCode', Registration::query()->firstOrFail()->reg_code);
        $this->assertSame(1, Registration::query()->count());
    }

    public function test_guest_web_registration_redirect_carries_notice(): void
    {
        $this->post('/daftar', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Tamu Wave27',
            'email' => 'tamu.w27@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertRedirect('/masuk')->assertSessionHas('status');
        $this->assertSame(0, Registration::query()->count());
    }
}
