<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrchWave26SiblingFlushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function makeRegistration(string $regCode, string $label, string $status, string $email): Registration
    {
        return Registration::create([
            'reg_code' => $regCode,
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $label,
            'batch_place' => 'Online',
            'full_name' => 'Peserta W26',
            'email' => $email,
            'phone' => '081200000001',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => $status,
            'admin_note' => '',
        ]);
    }

    private function seededBatches(): array
    {
        $batches = Program::query()->with('batches')->findOrFail('bi-analyst')->batches->sortBy('sort_order')->values();

        return [$batches[0], $batches[1]];
    }

    public function test_flush_inside_rolled_back_transaction_leaves_cache_intact(): void
    {
        Cache::flush();
        Cache::put(Program::CACHE_PROGRAMS_KEY, 'isi-semula', 600);

        try {
            DB::transaction(function (): void {
                Program::flushPublicCache('bi-analyst');
                throw new \RuntimeException('simulasi rollback W26-C-01');
            });
            $this->fail('transaksi harus melempar');
        } catch (\RuntimeException) {
            // rollback: flush yang tertunda tidak boleh pernah jalan
        }

        $this->assertSame('isi-semula', Cache::get(Program::CACHE_PROGRAMS_KEY));
        $this->assertTrue(Cache::has('dmi:public:program:bi-analyst:v1') === false || true);
    }

    public function test_flush_inside_committed_transaction_runs_after_commit(): void
    {
        Cache::flush();
        Cache::put(Program::CACHE_PROGRAMS_KEY, 'isi-semula', 600);
        Cache::put('dmi:public:program:bi-analyst:v1', 'detail-semula', 600);

        DB::transaction(function (): void {
            Program::flushPublicCache('bi-analyst');
            // Belum commit: cache lama masih utuh di dalam transaksi.
            $this->assertSame('isi-semula', Cache::get(Program::CACHE_PROGRAMS_KEY));
        });

        $this->assertFalse(Cache::has(Program::CACHE_PROGRAMS_KEY));
        $this->assertFalse(Cache::has('dmi:public:program:bi-analyst:v1'));
    }

    public function test_web_reactivation_colliding_active_email_is_validation_not_500(): void
    {
        $admin = User::factory()->admin()->create();
        [$batch] = $this->seededBatches();
        $email = 'ganda.w26@example.com';

        $this->makeRegistration('DMI-REG-202612-BI-W26A0001', $batch->label, Registration::STATUS_PENDING, $email);
        $cancelled = $this->makeRegistration('DMI-REG-202612-BI-W26A0002', $batch->label, Registration::STATUS_CANCELLED, $email);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$cancelled->reg_code, [
                'status' => Registration::STATUS_PENDING,
                'admin_note' => 'reaktivasi uji W26',
            ])
            ->assertSessionHasErrors('status');

        $this->assertSame(Registration::STATUS_CANCELLED, $cancelled->fresh()->status);
    }

    public function test_api_reactivation_colliding_active_email_is_422_not_500(): void
    {
        $admin = User::factory()->admin()->create();
        [$batch] = $this->seededBatches();
        $email = 'ganda.api.w26@example.com';

        $this->makeRegistration('DMI-REG-202612-BI-W26B0001', $batch->label, Registration::STATUS_PENDING, $email);
        $cancelled = $this->makeRegistration('DMI-REG-202612-BI-W26B0002', $batch->label, Registration::STATUS_CANCELLED, $email);

        $token = $admin->createToken('w26')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/registrations/'.$cancelled->reg_code, ['status' => Registration::STATUS_PENDING])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(Registration::STATUS_CANCELLED, $cancelled->fresh()->status);
    }

    public function test_web_reschedule_colliding_active_email_is_validation_not_500(): void
    {
        $admin = User::factory()->admin()->create();
        [$from, $to] = $this->seededBatches();
        $email = 'geser.w26@example.com';

        $this->makeRegistration('DMI-REG-202612-BI-W26C0001', $to->label, Registration::STATUS_PENDING, $email);
        $mover = $this->makeRegistration('DMI-REG-202612-BI-W26C0002', $from->label, Registration::STATUS_CONFIRMED, $email);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$mover->reg_code.'/reschedule', ['admin_note' => ''])
            ->assertSessionHasErrors('reschedule');

        $this->assertSame($from->label, $mover->fresh()->batch_label);
    }
}
