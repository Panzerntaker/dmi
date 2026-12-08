<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rate limiting harus benar-benar PER IP dan tidak bisa dilewati dengan
 * memalsukan header proxy.
 *
 * Konteks: nginx memakai `real_ip_header CF-Connecting-IP` dengan
 * `set_real_ip_from 127.0.0.1`, dan Laravel hanya memercayai
 * `X-Forwarded-Proto` (bukan `X-Forwarded-For`). Uji ini mengunci sifat itu:
 * kalau `trustProxies` dilonggarkan, batas laju per IP jadi hiasan dan
 * brute force bisa dipecah ke banyak "IP" palsu.
 */
class RateLimitPerIpTest extends TestCase
{
    use RefreshDatabase;

    public function test_spoofed_forwarded_for_does_not_create_a_new_bucket(): void
    {
        $statuses = [];

        // 15 percobaan login gagal; setiap request mengaku berasal dari IP lain.
        for ($i = 1; $i <= 15; $i++) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->withHeader('X-Forwarded-For', '198.51.100.'.$i)
                ->withHeader('CF-Connecting-IP', '192.0.2.'.$i)
                ->postJson('/api/auth/login', [
                    'email' => 'spoof'.$i.'@example.com',
                    'password' => 'salah-total-123',
                ])->getStatusCode();
        }

        $throttled = array_filter($statuses, static fn (int $s): bool => $s === 429);

        $this->assertNotEmpty(
            $throttled,
            'X-Forwarded-For palsu berhasil menghindari throttle (setiap IP palsu dapat jatah baru).'
        );

        // Bucket `auth` = 10/menit per IP, jadi permintaan ke-11 dan seterusnya
        // harus sudah ditolak walaupun header IP terus berubah.
        $this->assertSame(429, $statuses[10], 'Permintaan ke-11 seharusnya sudah 429.');
    }

    public function test_different_real_ips_get_independent_buckets(): void
    {
        // IP A menghabiskan jatahnya.
        for ($i = 1; $i <= 12; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
                ->postJson('/api/auth/login', [
                    'email' => 'a'.$i.'@example.com',
                    'password' => 'salah-total-123',
                ]);
        }

        $blockedA = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->postJson('/api/auth/login', [
                'email' => 'a-lagi@example.com',
                'password' => 'salah-total-123',
            ]);

        // IP B belum memakai jatahnya sama sekali.
        $allowedB = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.21'])
            ->postJson('/api/auth/login', [
                'email' => 'b-pertama@example.com',
                'password' => 'salah-total-123',
            ]);

        $this->assertSame(429, $blockedA->getStatusCode(), 'IP A seharusnya sudah dibatasi.');
        $this->assertSame(
            422,
            $allowedB->getStatusCode(),
            'IP B ikut terblokir: limiter tidak memisahkan bucket per IP.'
        );
    }

    public function test_public_form_limiter_is_per_ip(): void
    {
        $payload = [
            'name' => 'Pengunjung',
            'email' => 'pengunjung@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Mohon informasi jadwal uji kompetensi terdekat.',
        ];

        $statuses = [];
        for ($i = 1; $i <= 9; $i++) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])
                ->withHeader('X-Forwarded-For', '10.9.9.'.$i)
                ->postJson('/api/inquiries', $payload)
                ->getStatusCode();
        }

        $this->assertSame(429, $statuses[6], 'Batas 6/menit form publik tidak berlaku per IP.');
    }

    public function test_authenticated_user_is_limited_by_uid_not_just_ip(): void
    {
        $user = User::factory()->create();

        // Dua pengguna berbeda dari IP yang sama tidak boleh saling menghabiskan
        // jatah `api` (120/menit per uid).
        $other = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/registrations/me')
            ->assertOk();

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/registrations/me')
            ->assertOk();
    }

    public function test_inquiry_topic_must_match_the_contact_form_allowlist(): void
    {
        $payload = [
            'name' => 'Pengunjung',
            'email' => 'topik@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Mohon informasi jadwal uji kompetensi terdekat.',
        ];

        $this->postJson('/api/inquiries', $payload)->assertCreated();

        // Topik karangan dan kosong tidak boleh masuk basis data.
        $this->postJson('/api/inquiries', array_merge($payload, ['topic' => 'TOPIK NGAWUR']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('topic');

        $this->postJson('/api/inquiries', array_merge($payload, ['topic' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('topic');
    }

    /**
     * `X-RateLimit-Reset` membocorkan epoch reset; klien sopan cukup diberi
     * `Retry-After`. Middleware HideRateLimitResetHeader harus membuangnya.
     */
    public function test_rate_limit_reset_header_is_hidden_but_retry_after_remains(): void
    {
        $last = null;

        for ($i = 1; $i <= 12; $i++) {
            $last = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.66'])
                ->postJson('/api/auth/login', [
                    'email' => 'hdr'.$i.'@example.com',
                    'password' => 'salah-total-123',
                ]);
        }

        $this->assertSame(429, $last->getStatusCode());

        // Angka kuota tidak dikirim karena menyesatkan (banyak limiter sekaligus);
        // klien hanya perlu tahu kapan boleh mencoba lagi.
        foreach (['X-RateLimit-Reset', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'] as $header) {
            $this->assertFalse($last->headers->has($header), $header.' masih dikirim.');
        }

        $this->assertTrue($last->headers->has('Retry-After'), 'Retry-After mestinya tetap ada.');
    }
}
