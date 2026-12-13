<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrchWave28CancelPaidRaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function pendingRegistration(User $user): Registration
    {
        // Tanpa withoutRegistrationCaptcha(): helper TestCase menyuntikkan
        // captcha ter-solve otomatis untuk POST /api/registrations.
        $this->actingAs($user, 'sanctum')->postJson('/api/registrations', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Race W28',
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertCreated();

        return Registration::query()->firstOrFail();
    }

    public function test_api_cancel_rechecks_paid_inside_lock(): void
    {
        $user = User::factory()->create(['email' => 'race.api.w28@example.com']);
        $reg = $this->pendingRegistration($user);
        $this->assertSame(Registration::STATUS_PENDING, $reg->status);

        // Admin menetapkan paid (di luar cancel). SQLite test-client tidak bisa
        // benar-benar menyisipkan race antar-request, jadi bukti regresi ini
        // adalah: status paid yang terbaca di dalam transaksi cancel tetap
        // ditolak 422 dan tidak berubah menjadi cancelled.
        $reg->forceFill(['status' => Registration::STATUS_PAID])->saveQuietly();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/registrations/'.$reg->reg_code.'/cancel')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pendaftaran lunas tidak dapat dibatalkan sendiri. Hubungi admisi/admin.');

        $this->assertSame(Registration::STATUS_PAID, $reg->fresh()->status);
    }

    public function test_web_cancel_of_paid_registration_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'race.web.w28@example.com']);
        $reg = $this->pendingRegistration($user);
        $reg->forceFill(['status' => Registration::STATUS_PAID])->saveQuietly();

        $this->actingAs($user)
            ->from('/akun')
            ->patch('/akun/pendaftaran/'.$reg->reg_code.'/batal')
            ->assertRedirect('/akun')
            ->assertSessionHasErrors('registration');

        $this->assertSame(Registration::STATUS_PAID, $reg->fresh()->status);
    }

    public function test_portal_paginates_user_registrations(): void
    {
        $user = User::factory()->create(['email' => 'portal.w28@example.com']);
        $other = User::factory()->create(['email' => 'portal.other.w28@example.com']);
        $reg = $this->pendingRegistration($user);

        for ($i = 0; $i < 25; $i++) {
            $clone = $reg->replicate();
            $clone->reg_code = 'DMI-REG-202612-BI-PORTAL'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            // uniq_reg_active_email aktif hanya untuk status aktif; beri email
            // beda per baris agar 26 baris pending bisa hidup bersamaan.
            $clone->email = 'portal.'.$i.'.w28@example.com';
            $clone->user_uid = $user->uid;
            // Generated column MariaDB tidak boleh ditulis manual (SQLSTATE 1906);
            // di SQLite kolom ini tidak ada sehingga replicate() lolos bisu di sana.
            unset($clone->active_email_key);
            $clone->saveQuietly();
        }

        $response = $this->actingAs($user)->get('/akun')->assertOk();
        $this->assertStringContainsString('Riwayat Pendaftaran Saya (26)', $response->getContent());
        $this->assertStringContainsString('page=2', $response->getContent());

        // W36-BE-02: tie-breaker reg_code DESC membuat urutan halaman
        // deterministik — PORTAL24 (terbesar) di halaman 1, bukan halaman 2.
        $this->actingAs($user)->get('/akun')->assertOk()
            ->assertSee($clone->reg_code);
        $this->actingAs($user)->get('/akun?page=2')->assertOk()
            ->assertDontSee($clone->reg_code);

        $mine = $this->actingAs($user, 'sanctum')->getJson('/api/registrations/me')->assertOk();
        $this->assertCount(26, $mine->json('data'));
        $this->assertSame(26, $mine->json('meta.total'));
    }

    public function test_cancel_paid_inside_outer_transaction_does_not_cancel(): void
    {
        $user = User::factory()->create(['email' => 'race.tx.w28@example.com']);
        $reg = $this->pendingRegistration($user);

        // Simulasi jendela race sedekat mungkin di satu koneksi: status diubah
        // menjadi paid sebelum handler cancel membaca ulang di dalam lock.
        DB::transaction(function () use ($reg): void {
            Registration::query()->whereKey($reg->reg_code)->update(['status' => Registration::STATUS_PAID]);
        });

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/registrations/'.$reg->reg_code.'/cancel')
            ->assertStatus(422);

        $this->assertSame(Registration::STATUS_PAID, $reg->fresh()->status);
    }
}
