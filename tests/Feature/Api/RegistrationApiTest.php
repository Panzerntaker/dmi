<?php

namespace Tests\Feature\Api;

use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_public_registration_ignores_client_price_status_and_identity(): void
    {
        $user = $this->accountFor('nadia@example.com');

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/registrations', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Nadia Maharani',
            'email' => 'Nadia@Example.com',
            'phone' => '081288441920',
            'affiliation' => 'Perusahaan',
            'consent' => '1',
            // Semua field berikut adalah upaya manipulasi dan HARUS diabaikan server.
            'totalPrice' => 1,
            'status' => 'paid',
            'userId' => 'usr-palsu',
            'regCode' => 'DMI-REG-PALSU',
            'adminNote' => 'catatan palsu',
        ])->assertCreated();

        $response->assertJsonPath('totalPrice', 575000)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('userId', $user->uid)
            // Catatan admin adalah memo internal: peserta tidak boleh menerimanya
            // sama sekali (bukan sekadar kosong).
            ->assertJsonMissingPath('adminNote')
            ->assertJsonPath('email', 'nadia@example.com')
            ->assertJsonPath('batchLabel', '14-15 Nov 2026');

        $this->assertStringStartsWith('DMI-REG-', $response->json('regCode'));
        $this->assertNotSame('DMI-REG-PALSU', $response->json('regCode'));
    }

    public function test_registration_decrements_batch_seats(): void
    {
        $before = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first()->seats;

        $this->regAs($this->accountFor('nadia@example.com'), $this->registrationPayload())->assertCreated();

        $after = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first()->fresh()->seats;

        $this->assertSame($before - 1, $after);
    }

    public function test_registration_rejects_full_batch(): void
    {
        ProgramBatch::query()->where('program_id', 'bi-analyst')->update(['seats' => 0]);

        $this->regAs($this->accountFor('nadia@example.com'), $this->registrationPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('batchIndex');

        $this->assertDatabaseCount('registrations', 0);
    }

    public function test_registration_does_not_leave_orphan_when_seat_claim_fails(): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first();
        ProgramBatch::query()->whereKey($batch->getKey())->update(['seats' => 1]);

        $user = $this->accountFor('nadia@example.com');

        $first = $this->regAs($user, $this->registrationPayload());
        $first->assertCreated();

        $this->regAs($user, $this->registrationPayload())
            ->assertStatus(422);

        $this->assertSame(1, Registration::query()->count());
        $this->assertSame(0, ProgramBatch::query()->whereKey($batch->getKey())->first()->seats);
    }

    public function test_registration_is_bound_to_authenticated_user(): void
    {
        // Email pendaftaran wajib sama dengan email akun (TEMUAN: EMAIL-FOREIGN-LINK).
        $user = User::factory()->create(['email' => 'nadia@example.com']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload(['userId' => 'usr-palsu']))
            ->assertCreated();

        $this->assertSame($user->uid, $response->json('userId'));
    }

    public function test_my_registrations_requires_auth_and_filters_by_user(): void
    {
        $this->getJson('/api/registrations/me')->assertStatus(401);

        $user = User::factory()->create(['email' => 'nadia@example.com']);
        $other = User::factory()->create(['email' => 'andi@example.com']);

        // Email harus berbeda: satu email tidak boleh memegang dua kursi pada
        // program+batch yang sama (lihat RegistrationController::store).
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload(['email' => 'nadia@example.com']))
            ->assertCreated();
        // IP berbeda: satu IP hanya boleh memegang satu kursi aktif per batch
        // (lihat config dmi.max_holds_per_ip_batch).
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->actingAs($other, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload([
                'email' => 'andi@example.com',
                'phone' => '081200009991',
            ]))
            ->assertCreated();

        $mine = $this->actingAs($user, 'sanctum')->getJson('/api/registrations/me')->assertOk()->json();
        $this->assertCount(1, $mine['data']);
        $this->assertSame($user->uid, $mine['data'][0]['userId']);
    }

    public function test_owner_can_cancel_and_seat_is_released(): void
    {
        $user = User::factory()->create(['email' => 'nadia@example.com']);
        $regCode = $this->actingAs($user, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload())
            ->json('regCode');

        $seatsBefore = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first()->seats;

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame(
            $seatsBefore + 1,
            ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first()->fresh()->seats
        );
    }

    public function test_other_user_cannot_cancel_someone_elses_registration(): void
    {
        $owner = User::factory()->create(['email' => 'nadia@example.com']);
        $intruder = User::factory()->create();

        $regCode = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload())
            ->json('regCode');

        // 404 seragam (bukan 403) supaya keberadaan regCode tidak bisa ditebak.
        $this->actingAs($intruder, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertStatus(404);

        $this->assertSame(Registration::STATUS_PENDING, Registration::query()->whereKey($regCode)->first()->status);
    }

    public function test_admin_can_list_and_update_registrations(): void
    {
        $admin = User::factory()->admin()->create();
        $this->regAs($this->accountFor('nadia@example.com'), $this->registrationPayload())->assertCreated();
        $regCode = Registration::query()->firstOrFail()->reg_code;

        $list = $this->actingAs($admin, 'sanctum')->getJson('/api/registrations')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertArrayHasKey('adminNote', $list->json('data.0'));

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}", [
                'status' => Registration::STATUS_PAID,
                'adminNote' => 'Lunas via transfer bank.',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('adminNote', 'Lunas via transfer bank.');
    }

    public function test_double_cancel_does_not_release_seats_twice(): void
    {
        $member = User::factory()->create(['email' => 'nadia@example.com']);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload())
            ->assertCreated();

        $registration = Registration::query()->firstOrFail();
        $regCode = $registration->reg_code;

        $batch = \App\Models\ProgramBatch::query()
            ->where('program_id', $registration->program_id)
            ->where('label', $registration->batch_label)
            ->firstOrFail();

        $seatsAfterRegistration = (int) $batch->fresh()->seats;

        // Permintaan batal pertama mengembalikan tepat satu kursi.
        $this->actingAs($member, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk();

        $afterFirst = (int) $batch->fresh()->seats;
        $this->assertSame($seatsAfterRegistration + 1, $afterFirst);

        // Pembatalan berikutnya idempoten: tidak menambah kursi lagi.
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($member, 'sanctum')
                ->patchJson("/api/registrations/{$regCode}/cancel")
                ->assertOk();
        }

        $this->assertSame($afterFirst, (int) $batch->fresh()->seats);
    }

    public function test_member_never_receives_internal_admin_note(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['email' => 'nadia@example.com']);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/registrations', $this->registrationPayload())
            ->assertCreated();

        $regCode = Registration::query()->firstOrFail()->reg_code;

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}", [
                'status' => Registration::STATUS_CONFIRMED,
                'adminNote' => 'INTERNAL: jangan dikonfirmasi sebelum pelunasan.',
            ])
            ->assertOk();

        $mine = $this->actingAs($member, 'sanctum')
            ->getJson('/api/registrations/me')
            ->assertOk();

        $this->assertCount(1, $mine->json('data'));
        $this->assertArrayNotHasKey('adminNote', $mine->json('data.0'));
        $this->assertStringNotContainsString('INTERNAL', $mine->getContent());

        // Admin tetap melihat memo tersebut pada daftar admin.
        $list = $this->actingAs($admin, 'sanctum')->getJson('/api/registrations')->assertOk();
        $this->assertSame(
            'INTERNAL: jangan dikonfirmasi sebelum pelunasan.',
            $list->json('data.0.adminNote')
        );
    }

    public function test_admin_update_rejects_invalid_status(): void
    {
        $admin = User::factory()->admin()->create();
        $this->regAs($this->accountFor('nadia@example.com'), $this->registrationPayload())->assertCreated();
        $regCode = Registration::query()->firstOrFail()->reg_code;

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}", ['status' => 'approved'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_member_cannot_access_admin_registration_list(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')->getJson('/api/registrations')->assertStatus(404);
    }

    public function test_registration_requires_valid_payload(): void
    {
        $this->actingAs($this->accountFor('nadia@example.com'), 'sanctum')->postJson('/api/registrations', [
            'programId' => 'tidak-ada',
            'name' => 'A',
            'email' => 'bukan-email',
            'phone' => '1',
            'affiliation' => 'Alien',
        ])->assertStatus(422)->assertJsonValidationErrors(['programId', 'name', 'email', 'phone', 'affiliation']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function accountFor(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }

    private function payload(array $overrides = []): array
    {
        return $this->registrationPayload($overrides);
    }

    private function regAs(User $user, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/registrations', array_merge($payload, $this->solvedRegistrationCaptcha((string) $user->uid)));
    }

    private function registrationPayload(array $overrides = []): array
    {
        return array_merge([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Nadia Maharani',
            'email' => 'nadia@example.com',
            'phone' => '081288441920',
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    public function test_batch_index_outside_program_range_is_rejected(): void
    {
        // admin-kantor punya 2 batch (indeks 0 dan 1). Dulu indeks 2/5 diterima
        // lalu dipaksa ke batch 0 — pendaftar masuk kohort yang tidak dipilih.
        foreach ([2, 5, 50] as $index) {
            $this->regAs($this->accountFor('range'.$index.'@example.com'), $this->registrationPayload([
                'programId' => 'admin-kantor',
                'batchIndex' => $index,
                'email' => 'range'.$index.'@example.com',
                'phone' => '0812000'.str_pad((string) $index, 5, '0', STR_PAD_LEFT),
            ]))->assertStatus(422)->assertJsonValidationErrors('batchIndex');
        }

        $this->assertDatabaseCount('registrations', 0);
    }

    public function test_registration_to_finished_batch_is_rejected(): void
    {
        // Batch lampau (label historis) harus ditolak, bukan diterima lalu
        // "menguap" karena expire-holds.
        \App\Models\ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->update([
                'start_date' => now()->subDays(20)->toDateString(),
                'end_date' => now()->subDays(18)->toDateString(),
            ]);

        $this->regAs($this->accountFor('lampau@example.com'), $this->registrationPayload([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'email' => 'lampau@example.com',
        ]))->assertStatus(422)->assertJsonValidationErrors('batchIndex');

        $this->assertDatabaseCount('registrations', 0);
    }

    /**
     * Nomor telepon yang sama tidak boleh memegang kursi di dua kohort
     * program yang sama — termasuk bila formatnya berbeda (+62 vs 0).
     */
    public function test_same_phone_cannot_hold_seats_in_two_open_batches(): void
    {
        // Buat kedua batch program terbuka.
        \App\Models\ProgramBatch::query()
            ->where('program_id', 'python-specialist')
            ->update([
                'start_date' => now()->addDays(10)->toDateString(),
                'end_date' => now()->addDays(12)->toDateString(),
            ]);

        $first = $this->registrationPayload([
            'programId' => 'python-specialist',
            'batchIndex' => 0,
            'email' => 'phone.a@example.com',
            'phone' => '081200000001',
        ]);
        $this->regAs($this->accountFor('phone.a@example.com'), $first)->assertCreated();

        $second = $this->registrationPayload([
            'programId' => 'python-specialist',
            'batchIndex' => 1,
            'email' => 'phone.b@example.com',
            'phone' => '+62 812-0000-0001',
        ]);
        $this->regAs($this->accountFor('phone.b@example.com'), $second)
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertDatabaseCount('registrations', 1);
    }
}
