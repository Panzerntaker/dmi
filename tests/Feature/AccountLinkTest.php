<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Penautan pendaftaran legacy (baris user_uid kosong) lewat kode.
 *
 * Wave-26: registrasi baru selalu berakun, tetapi baris legacy dari era
 * guest masih bisa ditautkan pemilik sahnya lewat kode + email cocok.
 * Auto-claim saat login hanya sah bila kepemilikan email terbukti.
 */
class AccountLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function payload(string $email): array
    {
        return [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Uji',
            'email' => $email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ];
    }

    /**
     * Baris legacy era-guest (user_uid kosong) dibuat langsung. Sejak Wave-26
     * HTTP guest ditolak; penautan kode tetap harus bekerja untuk baris lama.
     */
    private function guestRegistration(string $email, string $ip): string
    {
        static $seq = 0;
        $seq++;
        $regCode = 'DMI-REG-202612-LG-'.str_pad((string) $seq, 8, '0', STR_PAD_LEFT);

        // Row legacy mengklaim kursi sebagaimana intake dulu.
        \App\Models\ProgramBatch::query()
            ->where('program_id', 'bi-analyst')->orderBy('sort_order')->first()
            ->decrement('seats');

        Registration::create([
            'reg_code' => $regCode,
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => \App\Models\ProgramBatch::query()
                ->where('program_id', 'bi-analyst')->orderBy('sort_order')->value('label'),
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Peserta Legacy',
            'email' => $email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => Registration::STATUS_PENDING,
            'hold_expires_at' => now()->addHour(),
            'admin_note' => '',
        ]);

        return $regCode;
    }

    public function test_link_form_is_available_on_portal(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/akun')
            ->assertOk()
            ->assertSee('Tautkan Pendaftaran Tamu')
            ->assertSee('name="regCode"', false);
    }

    public function test_member_links_guest_registration_with_code(): void
    {
        $user = User::factory()->create(['email' => 'tertaut@example.com']);
        $regCode = $this->guestRegistration('tertaut@example.com', '198.51.100.71');

        $this->assertSame('', (string) Registration::query()->whereKey($regCode)->value('user_uid'));

        $this->actingAs($user)
            ->post('/akun/tautkan', ['regCode' => $regCode])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertSame(
            (string) $user->uid,
            (string) Registration::query()->whereKey($regCode)->value('user_uid'),
            'Kode yang benar harus menautkan baris ke akun.'
        );
    }

    public function test_link_accepts_lowercase_code_input(): void
    {
        $user = User::factory()->create(['email' => 'huruf@example.com']);
        $regCode = $this->guestRegistration('huruf@example.com', '198.51.100.72');

        $this->actingAs($user)
            ->post('/akun/tautkan', ['regCode' => strtolower($regCode)])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            (string) $user->uid,
            (string) Registration::query()->whereKey($regCode)->value('user_uid')
        );
    }

    public function test_link_rejects_code_for_another_email(): void
    {
        $user = User::factory()->create(['email' => 'penyusup@example.com']);
        $regCode = $this->guestRegistration('korban@example.com', '198.51.100.73');

        $this->actingAs($user)
            ->post('/akun/tautkan', ['regCode' => $regCode])
            ->assertSessionHasErrors('regCode');

        $this->assertSame(
            '',
            (string) Registration::query()->whereKey($regCode)->value('user_uid'),
            'Email berbeda tidak boleh mengklaim baris tamu.'
        );
    }

    public function test_link_rejects_code_owned_by_another_account(): void
    {
        $owner = User::factory()->create(['email' => 'pemilik@example.com']);
        $other = User::factory()->create(['email' => 'oranglain@example.com']);

        $regCode = $this->guestRegistration('pemilik@example.com', '198.51.100.74');

        $this->actingAs($owner)
            ->post('/akun/tautkan', ['regCode' => $regCode])
            ->assertSessionHasNoErrors();

        $this->actingAs($other)
            ->post('/akun/tautkan', ['regCode' => $regCode])
            ->assertSessionHasErrors('regCode');

        $this->assertSame(
            (string) $owner->uid,
            (string) Registration::query()->whereKey($regCode)->value('user_uid'),
            'Baris yang sudah bertuan tidak boleh dipindahkan.'
        );
    }

    public function test_link_rejects_unknown_code(): void
    {
        $user = User::factory()->create(['email' => 'tidakada@example.com']);

        $this->actingAs($user)
            ->post('/akun/tautkan', ['regCode' => 'DMI-PALSU-0000'])
            ->assertSessionHasErrors('regCode');
    }

    public function test_link_rejects_malformed_code(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/akun/tautkan', ['regCode' => 'kode dengan spasi'])
            ->assertSessionHasErrors('regCode');
    }

    public function test_link_requires_authentication(): void
    {
        $this->post('/akun/tautkan', ['regCode' => 'DMI-BNSP-2026-BI-0042'])
            ->assertRedirect('/masuk');
    }

    public function test_linked_registration_can_be_cancelled_from_portal(): void
    {
        $user = User::factory()->create(['email' => 'batal@example.com']);
        $regCode = $this->guestRegistration('batal@example.com', '198.51.100.75');

        $before = (int) ProgramBatch::query()->sum('seats');

        $this->actingAs($user)
            ->post('/akun/tautkan', ['regCode' => $regCode])
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->patch('/akun/pendaftaran/'.$regCode.'/batal')
            ->assertRedirect();

        $this->assertSame(
            Registration::STATUS_CANCELLED,
            (string) Registration::query()->whereKey($regCode)->value('status')
        );

        $this->assertSame(
            $before + 1,
            (int) ProgramBatch::query()->sum('seats'),
            'Pembatalan harus mengembalikan kursi ke jadwal.'
        );
    }

    /**
     * Auto-claim berbasis email HANYA sah bila mailbox terbukti. Selama
     * MAIL_MAILER=log (delivery_configured=false) atau email belum diverifikasi,
     * login tidak boleh menarik baris tamu milik orang lain.
     */
    public function test_login_does_not_claim_guest_rows_without_proven_email(): void
    {
        config(['mail.delivery_configured' => false]);

        $user = \App\Models\User::factory()->create(['email' => 'squat@example.com', 'password' => 'Rahasia123!']);

        $registration = \App\Models\Registration::create([
            'reg_code' => 'DMI-REG-202612-SQ-ABC12345',
            'user_uid' => '',
            'program_id' => 'data-science',
            'program_title' => 'Data Science Specialist',
            'scheme' => 'Data Science Specialist',
            'batch_label' => '16-17 Jan 2027',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Rina Victim',
            'email' => 'squat@example.com',
            'phone' => '081970530114',
            'affiliation' => 'Umum',
            'total_price' => 650000,
            'status' => \App\Models\Registration::STATUS_PENDING,
            'hold_expires_at' => now()->addHour(),
            'admin_note' => '',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'squat@example.com',
            'password' => 'Rahasia123!',
        ])->assertOk();

        $this->assertSame('', (string) $registration->fresh()->user_uid, 'Baris tamu diklaim tanpa bukti email.');
    }

    /**
     * Bahkan ketika mailer aktif, auto-claim menunggu email terverifikasi.
     */
    public function test_login_does_not_claim_when_mail_active_but_email_unverified(): void
    {
        config(['mail.delivery_configured' => true]);

        $user = \App\Models\User::factory()->create([
            'email' => 'belum.verif@example.com',
            'password' => 'Rahasia123!',
            'email_verified_at' => null,
        ]);

        $registration = \App\Models\Registration::create([
            'reg_code' => 'DMI-REG-202612-UV-ABC12345',
            'user_uid' => '',
            'program_id' => 'data-science',
            'program_title' => 'Data Science Specialist',
            'scheme' => 'Data Science Specialist',
            'batch_label' => '16-17 Jan 2027',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Belum Verif',
            'email' => 'belum.verif@example.com',
            'phone' => '081970530115',
            'affiliation' => 'Umum',
            'total_price' => 650000,
            'status' => \App\Models\Registration::STATUS_PENDING,
            'hold_expires_at' => now()->addHour(),
            'admin_note' => '',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'belum.verif@example.com',
            'password' => 'Rahasia123!',
        ])->assertOk();

        $this->assertSame('', (string) $registration->fresh()->user_uid, 'Baris tamu diklaim sebelum email diverifikasi.');
    }
}
