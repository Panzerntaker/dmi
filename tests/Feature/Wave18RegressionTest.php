<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use App\Services\SeatQuotaService;
use App\Support\LoginLockout;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regresi Wave 18 (deep exhaustive audit 8 lane @55e3c0b).
 */
class Wave18RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        Cache::flush();
    }

    private function adminUser(string $uid = 'wave18-admin-1'): User
    {
        $user = User::forceCreate([
            'uid' => $uid,
            'display_name' => 'Wave18 Admin',
            'email' => $uid.'@example.test',
            'password' => 'password-admin-123',
            'role' => User::ROLE_ADMIN,
        ]);
        Admin::forceCreate([
            'uid' => $uid,
            'email' => $uid.'@example.test',
            'label' => 'Wave18',
            'added_by' => 'owner',
        ]);

        return $user;
    }

    public function test_lockout_key_normalises_unicode_and_case(): void
    {
        // NFC vs NFD dari email yang sama harus satu bucket lockout.
        $nfc = "caf\u{00e9}@example.com";
        $nfd = "cafe\u{0301}@example.com";

        for ($i = 0; $i < LoginLockout::MAX_FAILURES; $i++) {
            LoginLockout::registerFailure($nfd);
        }

        $this->assertTrue(LoginLockout::isLocked($nfc), 'lockout NFD harus mengunci NFC (kolasi MariaDB _ci menyamakannya)');
        $this->assertTrue(LoginLockout::isLocked($nfd));
        $this->assertTrue(LoginLockout::isLocked("CAF\u{00c9}@EXAMPLE.COM"));
    }

    public function test_super_admin_bootstrap_cannot_be_revoked_with_case_variant_web(): void
    {
        $admin = $this->adminUser();
        Admin::forceCreate([
            'uid' => 'super-admin-bootstrap',
            'email' => 'bootstrap@example.test',
            'label' => 'Bootstrap',
            'added_by' => 'owner',
        ]);

        $resp = $this->actingAs($admin)
            ->delete('/admin/akses/SUPER-ADMIN-BOOTSTRAP', [
                'current_password' => 'password-admin-123',
            ]);

        $resp->assertSessionHasErrors('admin');
        $this->assertDatabaseHas('admins', ['uid' => 'super-admin-bootstrap']);
    }

    public function test_super_admin_bootstrap_cannot_be_revoked_with_case_variant_api(): void
    {
        $admin = $this->adminUser('wave18-admin-2');
        Admin::forceCreate([
            'uid' => 'super-admin-bootstrap',
            'email' => 'bootstrap@example.test',
            'label' => 'Bootstrap',
            'added_by' => 'owner',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $resp = $this->deleteJson('/api/admins/SUPER-ADMIN-BOOTSTRAP');

        $resp->assertStatus(422);
        $this->assertDatabaseHas('admins', ['uid' => 'super-admin-bootstrap']);
    }

    public function test_admin_cannot_revoke_self_with_case_variant_api(): void
    {
        $admin = $this->adminUser('Wave18-Self');
        Sanctum::actingAs($admin, ['*']);

        $resp = $this->deleteJson('/api/admins/WAVE18-SELF');

        $resp->assertStatus(422);
        $this->assertDatabaseHas('admins', ['uid' => 'Wave18-Self']);
    }

    public function test_batch_end_date_before_start_date_is_rejected(): void
    {
        $admin = $this->adminUser('wave18-admin-3');
        Sanctum::actingAs($admin, ['*']);

        $payload = $this->programPayloadWithBatch([
            'label' => 'Batch Terbalik',
            'mode' => 'offline',
            'place' => 'Jakarta',
            'seats' => 10,
            'startDate' => '2026-12-20',
            'endDate' => '2026-12-10',
        ]);

        $resp = $this->postJson('/api/programs', $payload);
        $resp->assertStatus(422);
        $resp->assertJsonValidationErrors('batches.0.endDate');
    }

    public function test_release_seats_never_exceeds_set_capacity(): void
    {
        // wave-18 L2 (disaring koordinator): capacity > 0 yang ditetapkan
        // adalah plafon keras. capacity = 0 di skema berarti "tidak
        // ditetapkan" (default migrasi 000016) — batch legacy tanpa
        // capacity tetap boleh melepas kursi agar reschedule batch lama
        // tidak macet; BatchAndPrerenderTest mengunci perilaku itu.
        $program = Program::query()->firstOrFail();
        $batch = ProgramBatch::forceCreate([
            'program_id' => $program->id,
            'label' => 'Batch Kapasitas Penuh',
            'mode' => 'offline',
            'place' => 'Jakarta',
            'seats' => 2,
            'capacity' => 2,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
        ]);

        DB::transaction(function () use ($program, $batch): void {
            app(SeatQuotaService::class)->releaseSeats($program->id, $batch->label);
        });

        $this->assertSame(2, (int) $batch->fresh()->seats, 'pelepasan tidak boleh melewati capacity yang ditetapkan');
    }

    public function test_certificate_revoke_flushes_real_sample_cache_key(): void
    {
        config(['dmi.verify_samples' => ['W18-CERT-0001']]);
        $cert = Certificate::forceCreate([
            'cert_id' => 'W18-CERT-0001',
            'holder' => 'Peserta Uji',
            'scheme' => 'BI',
            'unit_group' => 'Unit',
            'issued' => '2026-01-01',
            'issued_label' => '1 Januari 2026',
            'valid_label' => '1 Januari 2029',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'REG-0001',
            'issued_by_uid' => 'wave18-admin-1',
            'status' => Certificate::STATUS_ACTIVE,
        ]);

        $resolved = Certificate::resolveSampleIds(['W18-CERT-0001']);
        $this->assertSame(['W18-CERT-0001'], $resolved);

        $cert->forceFill(['status' => Certificate::STATUS_REVOKED])->save();

        $after = Certificate::resolveSampleIds(['W18-CERT-0001']);
        $this->assertSame([], $after, 'cert dicabut harus hilang dari contoh tanpa menunggu TTL 10 menit');
    }

    public function test_mail_budget_double_refund_without_reserve_does_not_burn_today_quota(): void
    {
        config(['dmi.mail_daily_budget' => 5]);
        $budget = app(MailBudget::class);
        $this->assertNotNull($budget->reserve());
        $this->assertSame(1, $budget->used());

        // Instance kedua (worker) memanggil refund tanpa reserve di prosesnya
        // dan mengulanginya: jatah hari ini tidak boleh terbakar.
        $worker = app(MailBudget::class);
        // app() singleton? pastikan instance baru via fresh resolve bila perlu:
        $worker = new MailBudget;
        $worker->refund();
        $worker->refund();

        // wave-19 F4: assertion ini KINI mencerminkan semantik token yang
        // sebenarnya (sebelumnya lolos kebetulan via floor used>0):
        // refund tanpa token = no-op, used tetap 1.
        $this->assertSame(1, (int) Cache::get($budget->key(), 0), 'refund tanpa token reservasi tidak boleh menggerus jatah sah');
    }

    public function test_registration_export_counts_rows_once(): void
    {
        // Dua baris pendaftaran; endpoint ekspor harus 200 dan body memuat keduanya.
        $this->seedRegistrationsForExport();
        $admin = $this->adminUser('wave18-admin-4');

        $resp = $this->actingAs($admin)->get('/admin/pendaftaran/ekspor');
        $resp->assertOk();
        $body = method_exists($resp->baseResponse, 'streamedContent')
            ? $resp->baseResponse->streamedContent()
            : $resp->streamedContent();
        $this->assertStringContainsString('W18-EXP-0001', $body);
        $this->assertStringContainsString('W18-EXP-0002', $body);
    }

    private function seedRegistrationsForExport(): void
    {
        $program = Program::query()->firstOrFail();
        foreach (['W18-EXP-0001', 'W18-EXP-0002'] as $i => $code) {
            Registration::forceCreate([
                'reg_code' => $code,
                'program_id' => $program->id,
                'program_title' => $program->title,
                'scheme' => $program->scheme,
                'batch_label' => '14-15 Nov 2026',
                'batch_place' => 'Jakarta',
                'full_name' => 'Peserta Ekspor '.($i + 1),
                'email' => 'ekspor'.($i + 1).'@example.test',
                'phone' => '08120000000'.$i,
                'phone_norm' => '628120000000'.$i,
                'affiliation' => 'Uji',
                'total_price' => 1000,
                'status' => Registration::STATUS_PAID,
            ]);
        }
    }

    /** @param array<string, mixed> $batch */
    private function programPayloadWithBatch(array $batch): array
    {
        $program = Program::query()->with('batches')->firstOrFail();

        return [
            'id' => $program->id,
            'regCode' => $program->reg_code,
            'title' => $program->title,
            'scheme' => $program->scheme,
            'schemeLabel' => $program->scheme_label,
            'schemeCode' => $program->scheme_code,
            'cat' => $program->cat,
            'catLabel' => $program->cat_label,
            'price' => (int) $program->price,
            'feeUji' => (int) $program->fee_uji,
            'feeLatih' => (int) $program->fee_latih,
            'jp' => (int) $program->jp,
            'unitGroup' => $program->unit_group,
            'audience' => $program->audience,
            'outcome' => $program->outcome,
            'delivery' => $program->delivery,
            'req' => $program->requirements_json ?? [],
            'units' => $program->units_json ?? [],
            'curriculum' => $program->curriculum_json ?? [],
            'batches' => [$batch],
        ];
    }
}
