<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SECURITY-3 / OPFOR81-01 — `storeProgram` (web) harus menolak
 * `batch_label` > 100 karakter pada validasi.
 *
 * Kolom `program_batches.label` = string(100); validasi web di HEAD 6f98281
 * masih `max:120` (AdminController:1110) sehingga label 101-120 lolos,
 * INSERT batch gagal di MySQL strict SETELAH Program::create() ter-commit
 * (non-transaksional) -> program yatim-batch + 500. Di SQLite varchar(100)
 * tidak ditegakkan, jadi di HEAD tes ini gagal karena program TERBUAT.
 *
 * Ekspektasi: label 101 FAIL di HEAD (tidak ada session error, program
 * tersimpan), PASS pasca-fix (422/redirect error `batch_label`, program
 * TIDAK tersimpan). Label tepat 100 = guard, PASS sekarang dan pasca-fix.
 */
class OrchStoreProgramBatchLabelLimitTest extends TestCase
{
    use RefreshDatabase;

    private function payload(string $id, string $label): array
    {
        return [
            'id' => $id,
            'reg_code' => 'LB',
            'title' => 'Program Label Uji',
            'scheme' => 'mandiri',
            'cat' => 'data',
            'price' => 100000,
            'fee_uji' => 0,
            'fee_latih' => 100000,
            'jp' => 8,
            'unit_group' => 'J.620100',
            'audience' => 'Umum',
            'outcome' => 'Mampu',
            'delivery' => 'Online',
            'active' => '1',
            'batch_label' => $label,
        ];
    }

    public function test_batch_label_101_chars_is_rejected_by_validation(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post('/admin/program', $this->payload('label-101-uji', str_repeat('a', 101)))
            ->assertSessionHasErrors('batch_label');

        $this->assertDatabaseMissing('programs', ['id' => 'label-101-uji']);
    }

    public function test_batch_label_exactly_100_chars_is_accepted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post('/admin/program', $this->payload('label-100-uji', str_repeat('a', 100)))
            ->assertRedirect(route('admin.programs'));

        $this->assertDatabaseHas('programs', ['id' => 'label-100-uji']);
    }
}
