<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\EmailDomainResolves;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * OPFOR120-02 — sisa timing register: cabang BARU (transaksi + INSERT user +
 * blok verifikasi + log) terukur ~+34–35 ms median di atas cabang duplikat
 * (exists + satu argon dummy), overlap=false pada n=20 interleaved di scratch
 * HTTP (120-opfor-auth4). Pesan/status sudah seragam; selisih kerja in-request
 * inilah oracle enumerasi yang tersisa.
 *
 * Fix: kedua cabang (API + web) membayar `ResponseFloor::pad` yang sama sebelum
 * respons, memakai config `dmi.forgot_response_floor_ms` yang sama dengan
 * forgot — pola yang sudah terbukti di jalur itu. Test ini deterministik:
 * dengan floor di-set 300 ms, elapsed kedua cabang harus ≥ ~floor (pad benar-
 * benar menahan respons), bukan bergantung pada kecepatan mesin.
 *
 * RED di HEAD d2edb15: elapsed cabang duplikat jauh di bawah 300 ms.
 */
class OrchRegisterTimingFloorTest extends TestCase
{
    use RefreshDatabase;

    private const FLOOR_MS = 300;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        EmailDomainResolves::fakeDomainResolver(static fn (string $domain): bool => true);
        config([
            'dmi.forgot_response_floor_ms' => self::FLOOR_MS,
            'mail.delivery_configured' => false,
        ]);
    }

    protected function tearDown(): void
    {
        EmailDomainResolves::fakeDomainResolver(null);
        parent::tearDown();
    }

    private function apiPayload(string $email): array
    {
        return [
            'name' => 'Calon Peserta Timing',
            'email' => $email,
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ];
    }

    public function test_api_register_duplicate_branch_pays_the_floor(): void
    {
        User::factory()->create(['email' => 'timing.dup@gmail.com']);

        $start = microtime(true);
        $this->postJson('/api/auth/register', $this->apiPayload('timing.dup@gmail.com'))
            ->assertCreated();
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(
            self::FLOOR_MS - 50,
            $elapsedMs,
            "Register API duplikat harus dibayar lantai respons (elapsed {$elapsedMs} ms)."
        );
    }

    public function test_api_register_new_branch_pays_the_floor(): void
    {
        $start = microtime(true);
        $this->postJson('/api/auth/register', $this->apiPayload('timing.baru@gmail.com'))
            ->assertCreated();
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(
            self::FLOOR_MS - 50,
            $elapsedMs,
            "Register API baru harus dibayar lantai respons (elapsed {$elapsedMs} ms)."
        );
        $this->assertNotNull(User::query()->where('email', 'timing.baru@gmail.com')->first());
    }

    public function test_web_register_duplicate_branch_pays_the_floor(): void
    {
        User::factory()->create(['email' => 'timing.webdup@gmail.com']);

        $start = microtime(true);
        $this->from('/daftar-akun')
            ->post('/daftar-akun', $this->apiPayload('timing.webdup@gmail.com'))
            ->assertRedirect(route('login'));
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(
            self::FLOOR_MS - 50,
            $elapsedMs,
            "Register web duplikat harus dibayar lantai respons (elapsed {$elapsedMs} ms)."
        );
    }

    public function test_web_register_new_branch_pays_the_floor(): void
    {
        $start = microtime(true);
        $this->from('/daftar-akun')
            ->post('/daftar-akun', $this->apiPayload('timing.webbaru@gmail.com'))
            ->assertRedirect(route('login'));
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(
            self::FLOOR_MS - 50,
            $elapsedMs,
            "Register web baru harus dibayar lantai respons (elapsed {$elapsedMs} ms)."
        );
        $this->assertNotNull(User::query()->where('email', 'timing.webbaru@gmail.com')->first());
    }
}
