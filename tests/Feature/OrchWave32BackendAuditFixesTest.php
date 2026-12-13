<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Certificate;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\User;
use App\Services\CertificateBundleService;
use App\Services\RegistrationIntakeService;
use App\Support\LoginLockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrchWave32BackendAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function makeAdmin(string $email, string $uid): User
    {
        $user = User::factory()->create([
            'uid' => $uid,
            'email' => $email,
            'role' => User::ROLE_ADMIN,
            'email_verified_at' => now(),
        ]);

        Admin::query()->create([
            'uid' => $uid,
            'email' => $email,
            'label' => 'Admin Wave 32',
            'added_by' => 'test',
        ]);

        return $user;
    }

    public function test_program_batches_relation_matches_service_tie_break_order_by_id(): void
    {
        $program = Program::query()->where('id', 'bi-analyst')->firstOrFail();
        $program->batches()->delete();

        $first = ProgramBatch::query()->create([
            'program_id' => $program->id,
            'sort_order' => 0,
            'label' => 'Batch Tie Alpha',
            'mode' => 'online',
            'place' => 'Online',
            'seats' => 10,
            'capacity' => 10,
            'start_date' => '2027-02-01',
            'end_date' => '2027-02-02',
        ]);
        $second = ProgramBatch::query()->create([
            'program_id' => $program->id,
            'sort_order' => 0,
            'label' => 'Batch Tie Beta',
            'mode' => 'online',
            'place' => 'Online',
            'seats' => 10,
            'capacity' => 10,
            'start_date' => '2027-02-08',
            'end_date' => '2027-02-09',
        ]);

        $relationIds = $program->fresh()->batches->pluck('id')->all();
        $this->assertSame([$first->id, $second->id], $relationIds);
    }

    public function test_login_lockout_folds_uppercase_sharp_s_identically_to_ss(): void
    {
        $this->assertSame('ss@gmail.com', LoginLockout::normalizeEmail("\u{1E9E}@gmail.com"));
        $this->assertSame('ss@gmail.com', LoginLockout::normalizeEmail("\u{00DF}@gmail.com"));
        $this->assertSame('ss@gmail.com', LoginLockout::normalizeEmail('SS@gmail.com'));
    }

    public function test_intake_service_fails_closed_if_program_row_missing_on_lock(): void
    {
        $program = Program::query()->where('id', 'bi-analyst')->firstOrFail();
        $snapshot = clone $program;
        $program->delete();

        $user = User::factory()->create([
            'uid' => 'usr_w32_missing_prog',
            'email' => 'w32.missing.prog@gmail.com',
        ]);

        $this->expectException(ValidationException::class);

        app(RegistrationIntakeService::class)->register(
            $snapshot,
            0,
            [
                'name' => 'Test Peserta',
                'email' => $user->email,
                'phone' => '081234567890',
                'affiliation' => 'Umum',
            ],
            $user,
            '127.0.0.1',
        );
    }

    public function test_api_program_rejects_fee_exceeding_unsigned_integer_max_with_422(): void
    {
        $admin = $this->makeAdmin('w32.fee.admin@gmail.com', 'usr_w32_fee_admin');
        Sanctum::actingAs($admin, ['admin']);

        $response = $this->postJson('/api/programs', [
            'id' => 'w32-overflow-prog',
            'regCode' => 'W32',
            'title' => 'Program Batas Biaya',
            'scheme' => 'bnsp',
            'schemeLabel' => 'Sertifikasi BNSP (SKKNI)',
            'schemeCode' => 'J.000001',
            'cat' => 'data',
            'catLabel' => 'Data & BI',
            'price' => 500000,
            'feeUji' => 4294967296,
            'feeLatih' => 4294967296,
            'jp' => 16,
            'audience' => 'Umum',
            'outcome' => 'Kompeten',
            'delivery' => 'Online',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['feeUji', 'feeLatih']);
    }

    public function test_certificate_status_update_works_under_lock_web_and_api(): void
    {
        $cert = Certificate::query()->firstOrFail();
        $admin = $this->makeAdmin('w32.cert.admin@gmail.com', 'usr_w32_cert_admin');

        $this->actingAs($admin)
            ->patch(route('admin.certificates.update', ['certId' => $cert->cert_id]), [
                'status' => Certificate::STATUS_REVOKED,
            ])
            ->assertRedirect();

        $this->assertSame(Certificate::STATUS_REVOKED, $cert->fresh()->status);

        Sanctum::actingAs($admin, ['admin']);
        $this->patchJson('/api/certificates/'.$cert->cert_id, [
            'status' => Certificate::STATUS_ACTIVE,
        ])->assertOk()->assertJsonPath('status', Certificate::STATUS_ACTIVE);

        $this->assertSame(Certificate::STATUS_ACTIVE, $cert->fresh()->status);
    }

    public function test_certificate_bundle_rejects_over_limit_without_leaving_partial_zip(): void
    {
        Storage::fake('local');
        $service = app(CertificateBundleService::class);
        $cert = Certificate::query()->firstOrFail();

        $oversized = new class($cert) implements \IteratorAggregate {
            public function __construct(private Certificate $c) {}
            public function getIterator(): \Traversable {
                for ($i = 0; $i <= CertificateBundleService::MAX_EXPORT_ROWS; $i++) {
                    yield $this->c;
                }
            }
        };

        try {
            $service->buildZipBundle($oversized, 'all', '', 'usr_admin');
            $this->fail('Expected ValidationException when exceeding MAX_EXPORT_ROWS.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('batch', $e->errors());
        }

        $this->assertSame([], Storage::disk('local')->files('exports'));
    }
}
