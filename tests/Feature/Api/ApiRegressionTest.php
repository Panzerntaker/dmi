<?php

namespace Tests\Feature\Api;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Regresi untuk bug yang ditemukan pada review:
 * - 419 CSRF pada API stateful (statefulApi) -> API harus murni stateless.
 * - ?includeInactive=1 tidak terbaca admin (request->user() kosong di route publik).
 * - Endpoint reset kata sandi belum ada.
 * - syncBatches menghapus batch saat payload tanpa `batches`.
 * - releaseSeats tanpa row lock.
 */
class ApiRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    // ---------------------------------------------------------------- stateless

    public function test_api_ignores_session_cookie_and_never_requires_csrf(): void
    {
        // Kirim cookie sesi layaknya SPA browser lama: tidak boleh memicu 419.
        $this->withCookie(config('session.cookie'), 'sesi-palsu-lama');

        $this->postJson('/api/auth/login', [
            'email' => 'tidak.ada@example.com',
            'password' => 'Rahasia123!',
        ])->assertStatus(422); // validasi, bukan 419
    }

    public function test_api_has_no_stateful_middleware_class_attached(): void
    {
        $middleware = app(\Illuminate\Routing\Router::class)->getMiddlewareGroups()['api'] ?? [];

        $this->assertNotContains(
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            $middleware,
            'statefulApi() terpasang kembali pada grup api -> risiko 419 CSRF.'
        );
    }

    // ------------------------------------------------------- includeInactive

    public function test_admin_reads_inactive_programs_with_include_inactive(): void
    {
        Program::query()->whereKey('bi-analyst')->update(['active' => false]);

        $admin = User::factory()->admin()->create();

        $ids = collect(
            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/programs?includeInactive=1')
                ->assertOk()
                ->json()
        )->pluck('id');

        $this->assertTrue($ids->contains('bi-analyst'), 'Admin tidak menerima program non-aktif.');
    }

    public function test_public_listing_stays_without_inactive_programs_even_with_flag(): void
    {
        Program::query()->whereKey('bi-analyst')->update(['active' => false]);

        $ids = collect($this->getJson('/api/programs?includeInactive=1')->assertOk()->json())
            ->pluck('id');

        $this->assertFalse($ids->contains('bi-analyst'), 'Tamu tidak boleh melihat program non-aktif.');
    }

    public function test_member_cannot_unlock_inactive_programs(): void
    {
        Program::query()->whereKey('bi-analyst')->update(['active' => false]);
        $member = User::factory()->create();

        $ids = collect(
            $this->actingAs($member, 'sanctum')
                ->getJson('/api/programs?includeInactive=1')
                ->assertOk()
                ->json()
        )->pluck('id');

        $this->assertFalse($ids->contains('bi-analyst'));
    }

    // ---------------------------------------------------------- reset password

    public function test_password_can_be_reset_and_old_tokens_are_revoked(): void
    {
        $user = User::factory()->create([
            'email' => 'reset@example.com',
            'password' => 'LamaRahasia123!',
        ]);
        $user->createToken('sesi-lama');

        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => 'reset@example.com',
            'password' => 'BaruRahasia456!',
            'password_confirmation' => 'BaruRahasia456!',
        ])->assertOk()->assertJsonStructure(['message']);

        $this->assertTrue(Hash::check('BaruRahasia456!', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count(), 'Token lama harus dicabut setelah reset sandi.');

        // Sandi baru dapat dipakai login.
        $this->postJson('/api/auth/login', [
            'email' => 'reset@example.com',
            'password' => 'BaruRahasia456!',
        ])->assertOk();
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        User::factory()->create(['email' => 'reset2@example.com']);

        $this->postJson('/api/auth/reset-password', [
            'token' => 'token-palsu',
            'email' => 'reset2@example.com',
            'password' => 'BaruRahasia456!',
            'password_confirmation' => 'BaruRahasia456!',
        // Semua kegagalan memakai field 'email' yang sama agar endpoint tidak
        // menjadi oracle keberadaan akun (dulu errors.token vs errors.email).
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_reset_password_rejects_weak_or_unconfirmed_password(): void
    {
        $user = User::factory()->create(['email' => 'reset3@example.com']);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => 'reset3@example.com',
            'password' => 'pendek',
            'password_confirmation' => 'pendek',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => 'reset3@example.com',
            'password' => 'CukupPanjang123!',
            'password_confirmation' => 'Beda123456!',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    // ----------------------------------------------------------- syncBatches

    public function test_updating_program_without_batches_preserves_existing_schedules(): void
    {
        $admin = User::factory()->admin()->create();
        $before = ProgramBatch::query()->where('program_id', 'bi-analyst')->count();
        $this->assertSame(2, $before);

        $payload = [
            'id' => 'bi-analyst',
            'regCode' => 'BI',
            'title' => 'Business Intelligence Analyst (Revisi)',
            'scheme' => 'bnsp',
            'schemeLabel' => 'Sertifikasi BNSP (SKKNI)',
            'schemeCode' => 'SKKNI TIK - Skema Okupasi Business Intelligence Analyst',
            'cat' => 'data',
            'catLabel' => 'Data & BI',
            'price' => 600000,
            'jp' => 16,
            'audience' => 'Audience',
            'outcome' => 'Outcome',
            'delivery' => 'Delivery',
            // sengaja TANPA key `batches`
        ];

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $payload)
            ->assertOk()
            ->assertJsonPath('title', 'Business Intelligence Analyst (Revisi)');

        $this->assertSame(
            $before,
            ProgramBatch::query()->where('program_id', 'bi-analyst')->count(),
            'syncBatches menghapus batch saat payload tidak mengirim `batches`.'
        );
    }

    public function test_sending_batches_replaces_them(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = [
            'id' => 'bi-analyst',
            'regCode' => 'BI',
            'title' => 'BI Analyst',
            'scheme' => 'bnsp',
            'schemeLabel' => 'Sertifikasi BNSP',
            'schemeCode' => 'SK',
            'cat' => 'data',
            'catLabel' => 'Data & BI',
            'price' => 575000,
            'jp' => 16,
            'audience' => 'A',
            'outcome' => 'O',
            'delivery' => 'D',
            'batches' => [
                ['label' => 'Batch Tunggal', 'mode' => 'Online', 'place' => 'Zoom', 'seats' => 5],
            ],
        ];

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/programs/bi-analyst', $payload)
            ->assertOk()
            ->assertJsonPath('batches.0.label', 'Batch Tunggal');

        $this->assertSame(1, ProgramBatch::query()->where('program_id', 'bi-analyst')->count());
    }

    // ----------------------------------------------------------- seat release

    public function test_cancelling_releases_exactly_one_seat(): void
    {
        // Email akun harus sama dengan email pendaftaran (EMAIL-FOREIGN-LINK).
        $user = User::factory()->create(['email' => 'batal@example.com']);
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first();
        $initial = (int) $batch->seats;

        $regCode = $this->actingAs($user, 'sanctum')->postJson('/api/registrations', [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Batal',
            'email' => 'batal@example.com',
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ])->assertCreated()->json('regCode');

        $this->assertSame($initial - 1, (int) $batch->fresh()->seats);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/registrations/{$regCode}/cancel")
            ->assertOk();

        $this->assertSame($initial, (int) $batch->fresh()->seats);
    }

    // --------------------------------------------------------- cert throttle

    public function test_public_certificate_lookup_is_rate_limited(): void
    {
        // Lookup BERHASIL punya penghitung sendiri dengan ambang jauh lebih
        // tinggi (default 30). Di tes ini ambangnya diturunkan ke 5 supaya
        // perilakunya cepat diuji tanpa 30 request.
        config([
            'services.turnstile.miss_threshold' => 5,
            'services.turnstile.success_threshold' => 5,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk();
        }

        $this->getJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertStatus(429);

        // Halaman HTML TIDAK menjadi jalur alternatif: ia berbagi penghitung
        // yang sama, jadi lookup berikutnya langsung tertahan tantangan
        // (bukan menampilkan data sertifikat).
        $html = $this->get('/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertOk()->getContent();
        $this->assertStringContainsString('verify-challenge-blocked', $html);
        $this->assertStringNotContainsString('Hans P****', $html);
    }

    public function test_login_with_array_email_returns_422_not_500(): void
    {
        $this->postJson('/api/auth/login', [
            'email' => ['a@b.c'],
            'password' => 'x',
        ])->assertStatus(422);
    }
}
