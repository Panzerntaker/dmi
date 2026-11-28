<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_returns_camel_case_user_and_token(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Peserta Baru',
            'email' => 'Peserta.Baru@Example.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['user' => ['uid', 'email', 'displayName', 'role', 'emailVerified'], 'token'])
            ->assertJsonPath('user.email', 'peserta.baru@example.com')
            ->assertJsonPath('user.role', 'member')
            ->assertJsonPath('user.displayName', 'Peserta Baru');

        $this->assertDatabaseHas('users', ['email' => 'peserta.baru@example.com', 'role' => 'member']);
    }

    public function test_register_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'ganda@example.com']);

        $this->postJson('/api/auth/register', [
            'name' => 'Peserta Ganda',
            'email' => 'ganda@example.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_register_rejects_password_confirmation_mismatch(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Peserta Salah',
            'email' => 'salah@example.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'BedaSekali456!',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_login_me_logout_cycle(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.com',
            'password' => 'Rahasia123!',
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => 'login@example.com',
            'password' => 'Rahasia123!',
        ])->assertOk();

        $token = $login->json('token');
        $this->assertIsString($token);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.uid', $user->uid)
            ->assertJsonPath('user.email', 'login@example.com');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create(['email' => 'salahsandi@example.com', 'password' => 'Rahasia123!']);

        $this->postJson('/api/auth/login', [
            'email' => 'salahsandi@example.com',
            'password' => 'KataSandiSalah!',
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_login_is_throttled_after_repeated_failures(): void
    {
        User::factory()->create(['email' => 'brute@example.com', 'password' => 'Rahasia123!']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => 'brute@example.com',
                'password' => 'SalahTerus!',
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', [
            'email' => 'brute@example.com',
            'password' => 'SalahTerus!',
        ])->assertStatus(429);
    }

    public function test_forgot_password_does_not_leak_account_existence(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada@example.com'])->assertOk();

        $this->assertSame($known->json('message'), $unknown->json('message'));
    }

    public function test_resend_verification_is_noop_for_verified_account(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/resend-verification')
            ->assertOk()
            ->assertJsonStructure(['message']);
    }
}
