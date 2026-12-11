<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H3 / F-02: memindahkan batch tidak boleh memakai patokan "!= CANCELLED".
 *
 * Hanya status yang benar-benar MEMEGANG kursi (pending/confirmed/paid) yang
 * boleh melepas kursi batch lama dan mengklaim kursi batch baru. Baris
 * `expired` sudah dikembalikan kursinya oleh scheduler; memindahkannya dengan
 * patokan lama menghasilkan kursi hantu di batch asal sekaligus kursi
 * terkunci di batch tujuan.
 */
class BatchMoveSeatAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function batches(string $programId = 'bi-analyst'): array
    {
        return ProgramBatch::query()
            ->where('program_id', $programId)
            ->orderBy('sort_order')
            ->take(2)
            ->get()
            ->all();
    }

    private function registration(string $programId, string $label, string $status): Registration
    {
        // Pendaftaran yang memegang kursi WAJIB sudah mengurangi `seats` batch,
        // persis seperti RegistrationIntakeService melakukannya. Tanpa ini,
        // batch asal sudah penuh (seats == capacity) dan penjaga over-release
        // menolak menambah kursi — perilaku yang benar, tetapi tidak menguji
        // pemindahan kursi.
        if (in_array($status, Registration::HOLDING_STATUSES, true)) {
            // wave-14 Lane7: MAX(a,b) skalar hanya SQLite; MariaDB/MySQL = GREATEST.
            $fn = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';
            ProgramBatch::query()
                ->where('program_id', $programId)
                ->where('label', $label)
                ->update(['seats' => \Illuminate\Support\Facades\DB::raw("{$fn}(seats - 1, 0)")]);
        }

        return Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-'.strtoupper(substr(md5($label.$status.microtime()), 0, 8)),
            'user_uid' => '',
            'program_id' => $programId,
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => $label,
            'batch_place' => 'Online',
            'full_name' => 'Peserta Pindah',
            'email' => 'pindah.'.substr(md5($label.$status), 0, 6).'@example.com',
            'phone' => '08120000003'.random_int(0, 9),
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => $status,
        ]);
    }

    private function seats(string $programId, string $label): int
    {
        return (int) ProgramBatch::query()
            ->where('program_id', $programId)
            ->where('label', $label)
            ->value('seats');
    }

    public function test_moving_an_expired_registration_does_not_create_or_consume_seats(): void
    {
        $admin = $this->admin();
        [$from, $to] = $this->batches();

        $registration = $this->registration('bi-analyst', $from->label, Registration::STATUS_EXPIRED);
        $fromBefore = $this->seats('bi-analyst', $from->label);
        $toBefore = $this->seats('bi-analyst', $to->label);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$registration->reg_code, ['batchLabel' => $to->label])
            ->assertOk();

        $this->assertSame($fromBefore, $this->seats('bi-analyst', $from->label), 'Kursi batch asal bertambah untuk baris expired (kursi hantu).');
        $this->assertSame($toBefore, $this->seats('bi-analyst', $to->label), 'Kursi batch tujuan terklaim oleh baris expired.');
        $this->assertSame($to->label, $registration->fresh()->batch_label);
    }

    public function test_moving_a_cancelled_registration_also_moves_no_seats(): void
    {
        $admin = $this->admin();
        [$from, $to] = $this->batches();

        $registration = $this->registration('bi-analyst', $from->label, Registration::STATUS_CANCELLED);
        $fromBefore = $this->seats('bi-analyst', $from->label);
        $toBefore = $this->seats('bi-analyst', $to->label);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$registration->reg_code, ['batchLabel' => $to->label])
            ->assertOk();

        $this->assertSame($fromBefore, $this->seats('bi-analyst', $from->label));
        $this->assertSame($toBefore, $this->seats('bi-analyst', $to->label));
    }

    public function test_moving_a_pending_registration_moves_exactly_one_seat(): void
    {
        $admin = $this->admin();
        [$from, $to] = $this->batches();

        $registration = $this->registration('bi-analyst', $from->label, Registration::STATUS_PENDING);
        $fromBefore = $this->seats('bi-analyst', $from->label);
        $toBefore = $this->seats('bi-analyst', $to->label);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$registration->reg_code, ['batchLabel' => $to->label])
            ->assertOk();

        $this->assertSame($fromBefore + 1, $this->seats('bi-analyst', $from->label));
        $this->assertSame($toBefore - 1, $this->seats('bi-analyst', $to->label));
    }

    public function test_unknown_batch_label_is_rejected_without_moving_seats(): void
    {
        $admin = $this->admin();
        [$from] = $this->batches();

        $registration = $this->registration('bi-analyst', $from->label, Registration::STATUS_PENDING);
        $fromBefore = $this->seats('bi-analyst', $from->label);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/registrations/'.$registration->reg_code, ['batchLabel' => 'Batch Yang Tidak Ada'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('batchLabel');

        $this->assertSame($fromBefore, $this->seats('bi-analyst', $from->label), 'Kursi dilepas walau batch tujuan tidak ada.');
        $this->assertSame($from->label, $registration->fresh()->batch_label);
    }

    public function test_web_reschedule_of_an_expired_registration_moves_no_seats(): void
    {
        $admin = $this->admin();
        $program = Program::query()->with('batches')->findOrFail('bi-analyst');
        $batches = $program->batches->sortBy('sort_order')->values();
        $from = $batches[0];
        $to = $batches[1];

        $registration = $this->registration('bi-analyst', $from->label, Registration::STATUS_EXPIRED);
        $fromBefore = $this->seats('bi-analyst', $from->label);
        $toBefore = $this->seats('bi-analyst', $to->label);

        $this->actingAs($admin)
            ->patch('/admin/pendaftaran/'.$registration->reg_code.'/reschedule')
            ->assertRedirect();

        $this->assertSame($fromBefore, $this->seats('bi-analyst', $from->label));
        $this->assertSame($toBefore, $this->seats('bi-analyst', $to->label));
    }
}
