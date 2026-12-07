<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Audit log harus benar-benar append-only.
 *
 * `update()` saja tidak cukup: Eloquent memanggil `performUpdate()` langsung
 * dari `save()`, sehingga `forceFill([...])->save()` melewati guard. Celah ini
 * nyata — pada 2026-12-07 satu baris audit berhasil diubah lewat jalur itu.
 */
class AuditLogImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private function makeRow(): AuditLog
    {
        return AuditLog::create([
            'actor_uid' => 'usr_test',
            'actor_email' => 'admin@example.com',
            'ip' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'action' => 'test.action',
            'target_type' => 'registration',
            'target_id' => 'REG-1',
        ]);
    }

    public function test_update_method_is_rejected(): void
    {
        $row = $this->makeRow();

        $this->expectException(\RuntimeException::class);
        $row->update(['action' => 'diubah']);
    }

    public function test_force_fill_save_is_rejected(): void
    {
        $row = $this->makeRow();

        $this->expectException(\RuntimeException::class);
        $row->forceFill(['action' => 'diubah'])->save();
    }

    public function test_delete_is_rejected(): void
    {
        $row = $this->makeRow();

        $this->expectException(\RuntimeException::class);
        $row->delete();
    }

    public function test_row_cannot_be_changed_by_direct_property_write(): void
    {
        $row = $this->makeRow();

        $this->expectException(\RuntimeException::class);
        $row->action = 'diubah';
        $row->save();
    }

    public function test_insert_still_works(): void
    {
        $row = $this->makeRow();

        $this->assertDatabaseHas('audit_logs', [
            'id' => $row->id,
            'action' => 'test.action',
        ]);
    }

    public function test_no_updated_at_column_is_written(): void
    {
        $row = $this->makeRow();

        $this->assertNull(AuditLog::UPDATED_AT);
        $this->assertNotNull($row->fresh()->created_at);
    }
}
