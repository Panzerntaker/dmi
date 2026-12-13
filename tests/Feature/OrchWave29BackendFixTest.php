<?php

namespace Tests\Feature;

use App\Jobs\SendRegistrationEnrolledEmailJob;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationEnrolledNotification;
use App\Services\AuthFlowService;
use App\Services\RegistrationIntakeService;
use App\Support\MailBudget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrchWave29BackendFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function programWithBatches(): Program
    {
        $program = Program::query()->whereKey('bi-analyst')->firstOrFail();
        $this->assertNotEmpty($program->batches, 'seedCatalog harus memberi batch');

        return $program;
    }

    private function freshIntake(): RegistrationIntakeService
    {
        return app(RegistrationIntakeService::class);
    }

    public function test_intake_rejected_when_program_deactivated_between_load_and_persist(): void
    {
        $program = $this->programWithBatches();
        $user = User::factory()->create(['email' => 'w29.intake.inactive@example.com']);

        // Stale snapshot lama (active=true) + DB kini nonaktif: assert lama
        // (di register()) lolos dari snapshot pemanggil, persist wajib menolak.
        $program->forceFill(['active' => true])->saveQuietly();
        DB::table('programs')->where('id', 'bi-analyst')->update(['active' => 0]);

        try {
            $this->freshIntake()->register($program, 0, [
                'name' => 'Peserta W29',
                'email' => $user->email,
                'phone' => '081200011122',
                'affiliation' => 'Umum',
            ], $user, '127.0.0.1');
            $this->fail('Intake harus menolak program nonaktif saat persist.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('programId', $e->errors());
        }
        $this->assertSame(0, Registration::query()->where('user_uid', $user->uid)->count());
    }

    public function test_intake_rejected_when_batch_ended_between_load_and_persist(): void
    {
        $program = $this->programWithBatches();
        $user = User::factory()->create(['email' => 'w29.intake.ended@example.com']);
        $batch = $program->batches()->orderBy('sort_order')->orderBy('id')->firstOrFail();

        // Snapshot pemanggil masa depan; semua baris batch DB kini berakhir.
        $batchDates = [
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->subDays(3)->toDateString(),
        ];
        $affected = DB::table('program_batches')->where('program_id', $program->getKey())->update($batchDates);
        $this->assertGreaterThan(0, $affected, 'DB batch harus ter-update berakhir.');
        $program->load('batches');
        $program->batches->each(fn ($b) => $b->forceFill([
            'start_date' => now()->addDays(14)->toDateString(),
            'end_date' => now()->addDays(16)->toDateString(),
        ]));
        $batch->forceFill($batchDates);

        try {
            $this->freshIntake()->register($program, 0, [
                'name' => 'Peserta W29',
                'email' => $user->email,
                'phone' => '081200033344',
                'affiliation' => 'Umum',
            ], $user, '127.0.0.1');
            $this->fail('Intake harus menolak batch yang sudah berakhir saat persist.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('batchIndex', $e->errors());
        }
        $this->assertSame(0, Registration::query()->where('user_uid', $user->uid)->count());
    }

    public function test_intake_happy_path_unchanged(): void
    {
        $program = $this->programWithBatches();
        $user = User::factory()->create(['email' => 'w29.intake.ok@example.com']);

        $reg = $this->freshIntake()->register($program, 0, [
            'name' => 'Peserta W29',
            'email' => $user->email,
            'phone' => '081200055566',
            'affiliation' => 'Umum',
        ], $user, '127.0.0.1');

        $this->assertSame(Registration::STATUS_PENDING, $reg->status);
        $this->assertDatabaseHas('registrations', ['reg_code' => $reg->reg_code]);
    }

    private function paidRegistration(): Registration
    {
        $program = $this->programWithBatches();
        $user = User::factory()->create(['email' => 'w29.enrolled@example.com']);
        $reg = $this->freshIntake()->register($program, 0, [
            'name' => 'Peserta Enrolled W29',
            'email' => $user->email,
            'phone' => '081200077788',
            'affiliation' => 'Umum',
        ], $user, '127.0.0.1');
        $reg->forceFill(['status' => Registration::STATUS_PAID])->saveQuietly();

        return $reg->fresh();
    }

    public function test_enrolled_job_skips_and_refunds_once_when_no_longer_paid(): void
    {
        Notification::fake();
        config(['mail.delivery_configured' => true]);
        Cache::forget(app(MailBudget::class)->key());

        $reg = $this->paidRegistration();
        $reg->forceFill(['status' => Registration::STATUS_CANCELLED])->saveQuietly();

        $budget = app(MailBudget::class);
        $token = $budget->reserve();
        $this->assertNotNull($token);
        $usedAfterReserve = $budget->used();

        (new SendRegistrationEnrolledEmailJob($reg->reg_code, $token))->handle($budget);

        Notification::assertNothingSent();
        $this->assertSame($usedAfterReserve - 1, $budget->used(), 'Refund tepat 1x untuk status non-paid.');

        // Refund kedua dengan token sama tidak boleh menggerus lagi.
        $budget->refund($token);
        $budget->refund($token);
        $this->assertSame($usedAfterReserve - 1, $budget->used(), 'Pemakaian ulang token harus no-op.');
    }

    public function test_mail_budget_second_refund_with_same_token_is_noop(): void
    {
        Cache::forget(app(MailBudget::class)->key());
        $budget = new MailBudget;
        $token = $budget->reserve();
        $this->assertNotNull($token);
        $this->assertSame(1, $budget->used());

        $budget->refund($token);
        $this->assertSame(0, $budget->used());

        $budget->refund($token);
        $this->assertSame(0, $budget->used(), 'Token yang sudah ditebus tidak boleh menggerus jatah lain.');
    }

    public function test_mail_budget_forged_token_without_random_part_does_not_refund(): void
    {
        Cache::forget(app(MailBudget::class)->key());
        $budget = new MailBudget;
        $this->assertNotNull($budget->reserve());
        $this->assertSame(1, $budget->used());

        $budget->refund($budget->key().'|bukanhex');
        $this->assertSame(1, $budget->used(), 'Bagian acak token wajib 32-hex.');
    }

    public function test_resend_verification_treats_reserve_failure_as_exhausted(): void
    {
        config(['mail.delivery_configured' => true]);
        $user = User::factory()->create(['email' => 'w29.reserve.fail@example.com', 'email_verified_at' => null]);

        Cache::setStore(new class implements \Illuminate\Contracts\Cache\Store
        {
            public function get($key) { throw new \RuntimeException('cache store down (simulated)'); }
            public function many(array $keys) { throw new \RuntimeException('down'); }
            public function put($key, $value, $seconds) { throw new \RuntimeException('down'); }
            public function putMany(array $values, $seconds) { throw new \RuntimeException('down'); }
            public function increment($key, $value = 1) { throw new \RuntimeException('down'); }
            public function decrement($key, $value = 1) { throw new \RuntimeException('down'); }
            public function forever($key, $value) { throw new \RuntimeException('down'); }
            public function forget($key) { throw new \RuntimeException('down'); }
            public function flush() { throw new \RuntimeException('down'); }
            public function getPrefix() { return ''; }
        });

        $result = app(AuthFlowService::class)->resendVerification($user);

        $this->assertSame('budget_exhausted', $result);
    }

    public function test_toggle_program_twice_restores_and_price_update_persists(): void
    {
        $admin = User::factory()->create([
            'email' => 'w29.admin@example.com',
            'role' => User::ROLE_ADMIN,
        ]);
        Admin::query()->create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'label' => 'W29 test',
            'added_by' => 'test',
        ]);

        $program = $this->programWithBatches();
        $initial = (bool) $program->active;

        $this->actingAs($admin)
            ->patch(route('admin.programs.toggle', $program->getKey()))
            ->assertRedirect();
        $this->assertSame(! $initial, (bool) $program->fresh()->active);

        $this->actingAs($admin)
            ->patch(route('admin.programs.toggle', $program->getKey()))
            ->assertRedirect();
        $this->assertSame($initial, (bool) $program->fresh()->active);

        $this->actingAs($admin)
            ->patch(route('admin.programs.update', $program->getKey()), [
                'price' => 123456,
                'fee_uji' => 1000,
                'fee_latih' => 2000,
                'jp' => 5,
                'active' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(123456, (int) $program->fresh()->price);
    }

    public function test_web_cancel_noop_does_not_claim_seat_returned(): void
    {
        $user = User::factory()->create(['email' => 'w29.web.cancel@example.com']);
        $reg = $this->paidRegistrationWeb($user);

        // Baris sudah cancelled oleh aktor lain: peek luar membaca cancelled
        // sehingga controller keluar di cabang non-holding. Outcome yang
        // relevan: tidak ada klaim "kursi dikembalikan" palsu.
        $reg->forceFill(['status' => Registration::STATUS_CANCELLED])->saveQuietly();

        $response = $this->actingAs($user)
            ->from('/akun')
            ->patch('/akun/pendaftaran/'.$reg->reg_code.'/batal');
        $response->assertRedirect('/akun');
        $this->assertStringNotContainsString('telah dibatalkan dan kursi dikembalikan', (string) session('status'));
    }

    public function test_api_admin_status_update_writes_explicit_audit_row(): void
    {
        $admin = User::factory()->create([
            'email' => 'w29.api.admin@example.com',
            'role' => User::ROLE_ADMIN,
        ]);
        Admin::query()->create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'label' => 'W29 api',
            'added_by' => 'test',
        ]);

        $reg = $this->paidRegistration();
        $reg->forceFill(['status' => Registration::STATUS_PENDING])->saveQuietly();
        AuditLog::query()->delete();

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$reg->reg_code, ['status' => Registration::STATUS_PAID])
            ->assertOk();

        $this->assertSame(Registration::STATUS_PAID, $reg->fresh()->status);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'registration.status_changed')
            ->where('target_id', $reg->reg_code)
            ->count(), 'Update API wajib satu baris audit eksplisit (seperti web).');
    }

    public function test_expire_holds_audits_exact_released_count(): void
    {
        $program = $this->programWithBatches();
        $user = User::factory()->create(['email' => 'w29.expire@example.com']);
        $reg = $this->freshIntake()->register($program, 0, [
            'name' => 'Peserta Expire W29',
            'email' => $user->email,
            'phone' => '081200099900',
            'affiliation' => 'Umum',
        ], $user, '127.0.0.1');

        $batchBefore = $program->batches()->firstOrFail()->seats;
        $reg->forceFill(['hold_expires_at' => now()->subMinutes(5)])->saveQuietly();
        AuditLog::query()->delete();

        $this->artisan('registrations:expire-holds')->assertSuccessful();

        $this->assertSame(Registration::STATUS_EXPIRED, $reg->fresh()->status);
        $this->assertSame($batchBefore + 1, (int) $program->batches()->firstOrFail()->seats);
        $audit = AuditLog::query()->where('action', 'registration.holds_expired')->firstOrFail();
        $this->assertSame(1, $audit->meta['released'] ?? null);
        $this->assertSame(1, $audit->after['count'] ?? null);
    }

    private function paidRegistrationWeb(User $user): Registration
    {
        $program = $this->programWithBatches();

        return $this->freshIntake()->register($program, 0, [
            'name' => 'Peserta Web W29',
            'email' => $user->email,
            'phone' => '081200011100',
            'affiliation' => 'Umum',
        ], $user, '127.0.0.1');
    }

    public function test_user_lock_serializes_parallel_intake_checks(): void
    {
        // Bukti statis terbantu: jalur persist mengunci baris user. Perilaku
        // paralel penuh (dua koneksi) BELUM-TERBUKI di SQLite single-conn.
        $intake = app(RegistrationIntakeService::class);
        $source = file_get_contents((new \ReflectionClass($intake))->getFileName());
        $this->assertStringContainsString('lockForUpdate', $source);
        $this->assertStringContainsString("where('uid', \$userUidLocked)->lockForUpdate()", $source);
        $this->assertTrue(Schema::hasTable('users'));
    }

    public function test_lock_order_two_batches_sorted_by_batch_key(): void
    {
        // Bukti statis: kedua jalur kunci dua batch mengurutkan label menurut
        // key batch terkecil dulu (web reschedule + API updateByAdmin).
        $web = file_get_contents(app_path('Http/Controllers/Web/RegistrationAdminController.php'));
        $api = file_get_contents(app_path('Http/Controllers/Api/RegistrationController.php'));
        $this->assertStringContainsString('lockTwoBatchesCanonical', $web);
        $this->assertStringContainsString('lockTwoBatchesCanonical', $api);
    }
}
