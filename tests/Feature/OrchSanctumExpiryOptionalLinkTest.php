<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * SECURITY-3 / OPFOR80-04 — expiry global Sanctum (config `expiration`
 * 10080 menit = 7 hari) harus ditegakkan di semua jalur,
 * termasuk middleware opsional `auth.sanctum.optional` pada
 * POST /api/registrations.
 *
 * Di HEAD 6f98281 middleware opsional hanya memeriksa `expires_at`
 * eksplisit per-token (OptionalSanctumAuth:32-34), sehingga token yang
 * kedaluwarsa hanya karena global `created_at` 8 hari tetap MENautkan
 * pendaftaran ke akun pemilik token (matriks 80-opfor-auth2). Token
 * eksplisit-expired dan jalur `auth:sanctum` (/api/auth/me) sudah ditolak
 * guard vendor — tes itu = guard, bukan regression.
 *
 * Ekspektasi: test global8d pada registrations FAIL di HEAD, PASS pasca-fix
 * (middleware opsional menghormati expiry global, registration = guest).
 */
class OrchSanctumExpiryOptionalLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function freshToken(User $user): string
    {
        return $user->createToken('uji')->plainTextToken;
    }

    /** Token tanpa expires_at, tetapi created_at 8 hari lalu (> global 7 hari). */
    private function globallyExpiredToken(User $user): string
    {
        $new = $user->createToken('uji');
        DB::table('personal_access_tokens')
            ->where('id', $new->accessToken->id)
            ->update(['created_at' => now()->subDays(8)]);

        return $new->plainTextToken;
    }

    private function explicitlyExpiredToken(User $user): string
    {
        return $user->createToken('uji', ['*'], now()->subMinute())->plainTextToken;
    }

    private function registerPayload(User $user): array
    {
        // RegistrationIntakeService mewajibkan email pendaftaran == email
        // akun yang tertaut (selain itu penolakan terjadi SEBELUM user_uid
        // ditulis, mengaburkan inti OPFOR80-04).
        return [
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Uji Expiry',
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ];
    }

    // --- Guard (PASS di HEAD, harus tetap PASS pasca-fix) -----------------

    public function test_fresh_token_is_accepted_on_auth_me(): void
    {
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$this->freshToken($user))
            ->getJson('/api/auth/me')
            ->assertOk();
    }

    public function test_globally_expired_token_is_rejected_on_auth_me(): void
    {
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$this->globallyExpiredToken($user))
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_explicitly_expired_token_is_rejected_on_auth_me(): void
    {
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$this->explicitlyExpiredToken($user))
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_fresh_token_links_registration_to_account(): void
    {
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$this->freshToken($user))
            ->postJson('/api/registrations', $this->registerPayload($user))
            ->assertCreated();

        $this->assertSame(
            (string) $user->uid,
            (string) Registration::query()->where('email', $user->email)->value('user_uid')
        );
    }

    public function test_explicitly_expired_token_does_not_link_registration(): void
    {
        // Wave-26: token kedaluwarsa -> 401 (registrasi wajib akun valid),
        // tidak ada baris sama sekali — lebih ketat dari era optional-link.
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$this->explicitlyExpiredToken($user))
            ->postJson('/api/registrations', $this->registerPayload($user))
            ->assertUnauthorized();

        $this->assertSame(0, Registration::query()->where('email', $user->email)->count());
    }

    // --- Regression OPFOR80-04 (FAIL di HEAD, PASS pasca-fix) ------------

    public function test_globally_expired_token_does_not_link_registration(): void
    {
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer '.$this->globallyExpiredToken($user))
            ->postJson('/api/registrations', $this->registerPayload($user))
            ->assertUnauthorized();

        $this->assertSame(
            0,
            Registration::query()->where('email', $user->email)->count(),
            'Token kedaluwarsa global (7 hari) tidak boleh membuat pendaftaran.'
        );
    }
}
