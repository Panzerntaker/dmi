<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Wave-26 keputusan owner: pendaftaran WAJIB akun + tutup anti-abuse hold.
 *
 * - Tamu POST /api/registrations -> 401; tamu POST /daftar -> 302 /masuk.
 * - EMAIL-FOREIGN-LINK: email pendaftaran != email akun -> 422 pesan persis.
 * - NAT-HOLD-LOCKOUT: dua akun login dari IP sama keduanya 201; akun sama
 *   duplikat di kohort sama -> 422.
 * - #22: form edit batch admin web memisahkan batch_capacity vs batch_seats;
 *   capacity eksplisit < held ditolak 422 (paritas API syncBatches).
 */
class OrchWave26AuthRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function payload(string $email, array $overrides = []): array
    {
        return array_merge([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Wave26',
            'email' => $email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    private function account(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }

    public function test_guest_api_registration_is_401(): void
    {
        $this->postJson('/api/registrations', $this->payload('tamu@example.com'))
            ->assertStatus(401);

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_guest_web_registration_redirects_to_login(): void
    {
        $this->post('/daftar', $this->payload('tamu.web@example.com'))
            ->assertRedirect('/masuk');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_foreign_email_is_422_with_owner_message_api(): void
    {
        $user = $this->account('pemilik@example.com');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload('orang.lain@example.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email')
            ->assertJsonPath('errors.email.0', 'Email pendaftaran harus sesuai dengan email akun Anda.');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_foreign_email_is_rejected_web(): void
    {
        $user = $this->account('pemilik.web@example.com');

        $this->actingAs($user)
            ->from('/katalog/bi-analyst')
            ->post('/daftar', $this->payload('korban.web@example.com'))
            ->assertSessionHasErrors('email');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_two_accounts_behind_same_nat_ip_both_succeed(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.50'])
            ->actingAs($this->account('nat.satu@example.com'), 'sanctum')
            ->postJson('/api/registrations', $this->payload('nat.satu@example.com', ['phone' => '081200000001']))
            ->assertCreated();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.50'])
            ->actingAs($this->account('nat.dua@example.com'), 'sanctum')
            ->postJson('/api/registrations', $this->payload('nat.dua@example.com', ['phone' => '081200000002']))
            ->assertCreated();

        $this->assertSame(2, Registration::query()->count());
    }

    public function test_same_account_duplicate_in_same_cohort_is_422(): void
    {
        $user = $this->account('dup@example.com');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload('dup@example.com'))
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload('dup@example.com', ['phone' => '081200000099']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, Registration::query()->count());
    }

    public function test_admin_web_capacity_below_held_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $batch = ProgramBatch::query()
            ->where('program_id', 'bi-analyst')->orderBy('sort_order')->firstOrFail();

        // Satu pendaftaran aktif memegang kursi pada batch ini.
        $this->actingAs($this->account('penahan@example.com'), 'sanctum')
            ->postJson('/api/registrations', $this->payload('penahan@example.com'))
            ->assertCreated();

        $held = Registration::query()
            ->where('program_id', 'bi-analyst')
            ->where('batch_label', $batch->label)
            ->whereIn('status', Registration::HOLDING_STATUSES)
            ->count();
        $this->assertSame(1, $held);

        // capacity eksplisit 0 < held=1 -> 422 batch_capacity, batch utuh.
        $capacityBefore = (int) $batch->fresh()->capacity;
        $seatsBefore = (int) $batch->fresh()->seats;

        $this->actingAs($admin)
            ->from('/admin/program')
            ->patch('/admin/program/bi-analyst', [
                'full' => '1',
                'title' => 'Business Intelligence Analyst',
                'reg_code' => 'BI',
                'scheme' => 'bnsp',
                'cat' => 'data',
                'price' => 575000,
                'fee_uji' => 400000,
                'fee_latih' => 175000,
                'jp' => 16,
                'audience' => 'Umum',
                'outcome' => 'Mampu',
                'delivery' => 'Online',
                'active' => '1',
                'batch_label' => $batch->label,
                'batch_place' => $batch->place,
                'batch_seats' => $seatsBefore,
                'batch_capacity' => 0,
            ])
            ->assertSessionHasErrors('batch_capacity');

        $this->assertSame($capacityBefore, (int) $batch->fresh()->capacity);
        $this->assertSame($seatsBefore, (int) $batch->fresh()->seats);
    }

    public function test_symbol_only_phone_is_rejected_before_intake(): void
    {
        $user = $this->account('tanpa.angka@gmail.com');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->payload($user->email, ['phone' => '--------']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_admin_web_capacity_and_seats_are_separated(): void
    {
        $admin = User::factory()->admin()->create();
        $batch = ProgramBatch::query()
            ->where('program_id', 'bi-analyst')->orderBy('sort_order')->firstOrFail();

        $this->actingAs($admin)->patch('/admin/program/bi-analyst', [
            'full' => '1',
            'title' => 'Business Intelligence Analyst',
            'reg_code' => 'BI',
            'scheme' => 'bnsp',
            'cat' => 'data',
            'price' => 575000,
            'fee_uji' => 400000,
            'fee_latih' => 175000,
            'jp' => 16,
            'audience' => 'Umum',
            'outcome' => 'Mampu',
            'delivery' => 'Online',
            'active' => '1',
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'batch_seats' => 5,
            'batch_capacity' => 20,
        ])->assertSessionHasNoErrors();

        $fresh = $batch->fresh();
        $this->assertSame(5, (int) $fresh->seats);
        $this->assertSame(20, (int) $fresh->capacity);
    }
}
