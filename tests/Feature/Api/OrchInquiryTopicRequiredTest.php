<?php

namespace Tests\Feature\Api;

use App\Models\Inquiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ORCH-0652 / batch E — topik inquiry di API harus konsisten dengan web.
 *
 * Web mewajibkan topik dari allowlist; API membiarkan `topic` kosong sehingga
 * baris dengan topik '' masuk ke basis data. Tidak ada klien di repo yang
 * memanggil /api/inquiries tanpa topik (form web memakai POST /kontak), jadi
 * pengetatan ini aman.
 *
 * Ekspektasi: FAIL di 75d7ec7 (201 topic ''), PASS setelah fix 7269.
 */
class OrchInquiryTopicRequiredTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Bambang Santoso',
            'email' => 'bambang@example.com',
            'message' => 'Mohon informasi jadwal uji kompetensi bulan depan.',
        ], $overrides);
    }

    public function test_topic_is_required_on_api_inquiries(): void
    {
        $this->postJson('/api/inquiries', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('topic');

        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_topic_must_still_come_from_the_allowlist(): void
    {
        $this->postJson('/api/inquiries', $this->payload(['topic' => 'TOPIK NGAWUR']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('topic');
    }

    public function test_valid_topic_is_still_accepted(): void
    {
        $this->postJson('/api/inquiries', $this->payload(['topic' => 'Sertifikasi Kompetensi BNSP']))
            ->assertCreated()
            ->assertJsonPath('topic', 'Sertifikasi Kompetensi BNSP');
    }
}
