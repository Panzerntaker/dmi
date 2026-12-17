<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TODO100 #20/#28 + OPFOR121 — audit web tidak boleh double-record.
 *
 * Empat aksi web menulis record eksplisit ber-before/after (status_changed,
 * granted, revoked, password_reset) DAN melewati AuditAdminAction, sehingga
 * satu aksi sukses menghasilkan 2 baris. Middleware tetap harus mencatat aksi
 * gagal dan aksi lain tanpa record eksplisit.
 */
class OrchAuditDedupeTest extends TestCase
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
            'reg_code' => 'DMI-REG-202611-BI-7777',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => '14-15 Nov 2026',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Peserta Dedupe',
            'email' => 'dedupe@example.com',
            'phone' => '+628****7890',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
            'admin_note' => '',
        ]);
    }

    public function test_status_change_writes_exactly_one_explicit_audit_row(): void
    {
        $admin = User::factory()->admin()->create();
        $registration = $this->makeRegistration();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => Registration::STATUS_CONFIRMED,
                'admin_note' => 'ok',
            ])
            ->assertRedirect();

        $this->assertSame(1, AuditLog::query()->count(), 'Satu status_change sukses harus tepat 1 baris audit.');
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.status_changed',
            'target_id' => $registration->reg_code,
        ]);
        $log = AuditLog::query()->firstOrFail();
        $this->assertSame(Registration::STATUS_PENDING, $log->before['status']);
        $this->assertSame(Registration::STATUS_CONFIRMED, $log->after['status']);
    }

    public function test_grant_writes_exactly_one_explicit_audit_row(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create(['email' => 'grant.target@example.com']);

        $this->actingAs($admin)
            ->post('/admin/akses', [
                'email' => 'grant.target@example.com',
                'label' => 'Operator dedupe',
                'current_password' => 'password',
            ])
            ->assertRedirect();

        $this->assertSame(1, AuditLog::query()->count(), 'Grant sukses harus tepat 1 baris audit.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.granted']);
        $this->assertDatabaseHas('admins', ['uid' => $target->uid]);
    }

    public function test_failed_admin_write_still_recorded_by_middleware(): void
    {
        $admin = User::factory()->admin()->create();
        $registration = $this->makeRegistration();

        AuditLog::query()->delete();

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code, [
                'status' => 'bogus-status',
            ])
            ->assertRedirect();

        $this->assertSame(1, AuditLog::query()->count(), 'Aksi gagal tetap harus tercatat 1 baris middleware.');
        $log = AuditLog::query()->firstOrFail();
        $this->assertSame(302, (int) ($log->meta['status'] ?? 0));
    }
}
