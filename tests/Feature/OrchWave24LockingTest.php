<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OrchWave24LockingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'web');

        return $admin;
    }

    private function certPayload(string $certId): array
    {
        return [
            'certId' => $certId,
            'holder' => 'Peserta Uji W24',
            'scheme' => 'BNSP Skema Uji',
            'unitGroup' => 'dasar',
            'issued' => '2026-01-01',
            'assessor' => 'Asesor Uji',
            'regBnsp' => 'REG-W24',
        ];
    }

    public function test_web_store_certificate_wraps_lock_and_transaction(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Web/CertificateAdminController.php'));
        $this->assertStringContainsString('DbRetry::run', $src);
        $this->assertStringContainsString('lockForUpdate', $src);
        $this->assertStringContainsString('DB::transaction', $src);
    }

    public function test_web_store_certificate_second_post_updates_same_id(): void
    {
        $this->admin();
        $certId = 'DMI-BNSP-2026-TU-0001-W24AAAA1';

        $this->post(route('admin.certificates.store'), $this->certPayload($certId))
            ->assertSessionHas('status');

        $payload = $this->certPayload($certId);
        $payload['holder'] = 'Peserta Uji W24 Revisi';

        $this->post(route('admin.certificates.store'), $payload)
            ->assertSessionHas('status');

        $this->assertSame(1, Certificate::query()->whereKey($certId)->count());
        $this->assertSame('Peserta Uji W24 Revisi', Certificate::query()->find($certId)->holder);
    }

    public function test_web_reschedule_locks_destination_batch_before_registration(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Web/RegistrationAdminController.php'));
        $fnPos = strpos($src, 'function rescheduleRegistration');
        $this->assertNotFalse($fnPos);
        $method = substr($src, $fnPos);
        $posLockNext = strpos($method, 'lockTwoBatchesCanonical($reg0->program_id');
        $posLockReg = strpos($method, 'whereKey($regCode)->lockForUpdate()');
        $this->assertNotFalse($posLockNext, 'reschedule web harus mengunci kedua batch kanonik via lockTwoBatchesCanonical sebelum registrasi');
        $this->assertNotFalse($posLockReg);
        $this->assertLessThan($posLockReg, $posLockNext, 'batch tujuan dikunci SEBELUM registrasi (urutan kanonik MARIA-P1-5)');
        $helperPos = strpos($method, 'function lockTwoBatchesCanonical');
        $this->assertNotFalse($helperPos);
        $helper = substr($method, $helperPos);
        $this->assertStringContainsString('lockBatchByLabel($programId, $label)', $helper, 'helper kanonik mengunci batch via lockBatchByLabel');
        $this->assertStringContainsString("orderBy('id')", $helper, 'urutan kunci batch kanonik menurut id menaik (W29-BE-08)');
    }

    private function makeRegistration(string $label, string $status, array $overrides = []): Registration
    {
        if (in_array($status, Registration::HOLDING_STATUSES, true)) {
            $fn = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';
            ProgramBatch::query()
                ->where('program_id', 'bi-analyst')
                ->where('label', $label)
                ->update(['seats' => \Illuminate\Support\Facades\DB::raw("{$fn}(seats - 1, 0)")]);
        }

        return Registration::create(array_merge([
            'reg_code' => 'DMI-REG-202612-BI-'.strtoupper(substr(md5($label.$status.microtime()), 0, 8)),
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $label,
            'batch_place' => 'Online',
            'full_name' => 'Peserta W24',
            'email' => 'w24.'.substr(md5($label.$status.microtime()), 0, 8).'@example.com',
            'phone' => '0812000000'.random_int(0, 9),
            'affiliation' => 'Umum',
            'total_price' => 100000,
            'status' => $status,
            'admin_note' => '',
        ], $overrides));
    }

    private function seededBatches(): array
    {
        $program = Program::query()->with('batches')->findOrFail('bi-analyst');
        $batches = $program->batches->sortBy('sort_order')->values();

        return [$batches[0], $batches[1]];
    }

    public function test_web_reschedule_admin_note_array_is_rejected(): void
    {
        $this->seedCatalog();
        $admin = $this->admin();
        [$from] = $this->seededBatches();
        $reg = $this->makeRegistration($from->label, Registration::STATUS_CONFIRMED);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$reg->reg_code.'/reschedule', ['admin_note' => ['x']])
            ->assertSessionHasErrors('admin_note');
        $this->assertSame($from->label, $reg->fresh()->batch_label);
    }

    public function test_web_reschedule_still_moves_seat_to_next_batch(): void
    {
        $this->seedCatalog();
        $admin = $this->admin();
        [$from, $to] = $this->seededBatches();
        $reg = $this->makeRegistration($from->label, Registration::STATUS_CONFIRMED);
        $fromBefore = (int) ProgramBatch::query()->whereKey($from->id)->value('seats');
        $toBefore = (int) ProgramBatch::query()->whereKey($to->id)->value('seats');
        Cache::flush();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$reg->reg_code.'/reschedule', ['admin_note' => 'pindah jadwal'])
            ->assertSessionHas('status');

        $this->assertSame($to->label, $reg->fresh()->batch_label);
        $this->assertSame($fromBefore + 1, (int) ProgramBatch::query()->whereKey($from->id)->value('seats'));
        $this->assertSame($toBefore - 1, (int) ProgramBatch::query()->whereKey($to->id)->value('seats'));
    }
}
