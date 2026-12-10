<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function makeRegistration(): Registration
    {
        return Registration::create([
            'reg_code' => 'DMI-REG-202611-BI-4242',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => '14-15 Nov 2026',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Peserta Audit',
            'email' => 'audit@example.com',
            'phone' => '+6281234567890',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
            'admin_note' => '',
        ]);
    }

    public function test_status_change_is_audited_with_before_and_after(): void
    {
        $admin = User::factory()->admin()->create();
        $registration = $this->makeRegistration();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => Registration::STATUS_CONFIRMED,
                'admin_note' => 'dikonfirmasi via telepon',
            ])
            ->assertRedirect();

        $log = AuditLog::query()->where('action', 'registration.status_changed')->first();

        $this->assertNotNull($log);
        $this->assertSame($admin->email, $log->actor_email);
        $this->assertSame($admin->uid, $log->actor_uid);
        $this->assertSame($registration->reg_code, $log->target_id);
        $this->assertSame(Registration::STATUS_PENDING, $log->before['status']);
        $this->assertSame(Registration::STATUS_CONFIRMED, $log->after['status']);
        $this->assertSame('dikonfirmasi via telepon', $log->after['admin_note']);
    }

    public function test_middleware_records_admin_write_request(): void
    {
        // TODO100 #20/#28 (OPFOR121): aksi dengan audit eksplisit
        // (registration.status_changed) tidak lagi menghasilkan baris
        // generik kedua — middleware menekan catatan generik bila audit
        // eksplisit sudah tertulis. Baris generik tetap dicatat untuk aksi
        // tanpa audit eksplisit (di sini: POST /admin/mitra).
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post('/admin/mitra', [
                'name' => 'Mitra Audit Generik',
                'shortCode' => 'MAG',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.partners.store',
            'target_id' => null,
        ]);

        $log = AuditLog::query()->where('action', 'admin.partners.store')->first();
        $this->assertSame('POST', $log->meta['method']);
        $this->assertArrayNotHasKey('_token', $log->meta['input']);
    }

    public function test_explicit_audit_not_duplicated_by_middleware(): void
    {
        $admin = User::factory()->admin()->create();
        $registration = $this->makeRegistration();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => Registration::STATUS_CONFIRMED,
                'admin_note' => 'dikonfirmasi',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.status_changed',
            'target_id' => $registration->reg_code,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'admin.registrations.update',
            'target_id' => $registration->reg_code,
        ]);
        $this->assertSame(
            1,
            AuditLog::query()->where('target_id', $registration->reg_code)->count(),
            'Satu aksi admin = tepat satu baris audit (eksplisit), tanpa duplikat generik.'
        );
    }

    public function test_member_cannot_create_audit_entries(): void
    {
        $member = User::factory()->create();
        $registration = $this->makeRegistration();

        $this->actingAs($member)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => Registration::STATUS_PAID,
            ])
            ->assertNotFound();

        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_audit_page_is_admin_only(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin/audit')->assertOk()
            ->assertSee('Jejak Audit Aksi Admin');

        $member = User::factory()->create();
        $this->actingAs($member)->get('/admin/audit')->assertNotFound();
    }

    public function test_audit_rows_are_append_only(): void
    {
        $log = AuditLog::create([
            'action' => 'test.append',
            'actor_email' => 'audit@example.com',
        ]);

        $this->expectException(\RuntimeException::class);
        $log->delete();
    }
}
