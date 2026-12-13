<?php

namespace Tests\Feature\Api;

use App\Models\Inquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InquiryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_inquiry_forces_new_status_and_server_id(): void
    {
        $response = $this->postJson('/api/inquiries', [
            'name' => 'Bambang Santoso',
            'email' => 'Kurikulum@Example.com',
            'topic' => 'Aplikasi CBT untuk Institusi',
            'message' => 'Mohon informasi penawaran institusi untuk 64 siswa.',
            'status' => 'resolved',
            'id' => 'inq-palsu',
        ])->assertCreated();

        $response->assertJsonPath('status', 'new')
            ->assertJsonPath('email', 'kurikulum@example.com');

        $this->assertStringStartsWith('inq_', $response->json('id'));
        $this->assertNotSame('inq-palsu', $response->json('id'));
    }

    public function test_inquiry_validation_enforced(): void
    {
        $this->postJson('/api/inquiries', [
            'name' => 'A',
            'email' => 'bukan-email',
            'message' => 'pendek',
        ])->assertStatus(422)->assertJsonValidationErrors(['name', 'email', 'message']);
    }

    public function test_admin_lists_inquiries(): void
    {
        $this->postJson('/api/inquiries', [
            'name' => 'Rizky Hidayat',
            'email' => 'rizky@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Apakah tersedia kelas in-house akhir pekan?',
        ])->assertCreated();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/inquiries')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Rizky Hidayat');
    }

    public function test_admin_updates_inquiry_status(): void
    {
        $this->postJson('/api/inquiries', [
            'name' => 'Rizky Hidayat',
            'email' => 'rizky@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Apakah tersedia kelas in-house akhir pekan?',
        ])->assertCreated();

        $id = Inquiry::query()->firstOrFail()->id;
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/inquiries/{$id}", ['status' => Inquiry::STATUS_IN_PROGRESS])
            ->assertOk()
            ->assertJsonPath('status', 'in_progress');
    }

    public function test_inquiry_status_validation_rejects_unknown_value(): void
    {
        $this->postJson('/api/inquiries', [
            'name' => 'Rizky Hidayat',
            'email' => 'rizky@example.com',
            'topic' => 'Sertifikasi Kompetensi BNSP',
            'message' => 'Apakah tersedia kelas in-house akhir pekan?',
        ])->assertCreated();

        $id = Inquiry::query()->firstOrFail()->id;
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/inquiries/{$id}", ['status' => 'spam'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_member_cannot_read_inbox(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')->getJson('/api/inquiries')->assertStatus(404);
    }

    public function test_public_inquiry_is_rate_limited(): void
    {
        $payload = [
            'name' => 'Spam Bot',
            'email' => 'spam@example.com',
            'topic' => 'Kerja Sama Institusi',
            'message' => 'Pesan berulang untuk menguji pembatasan laju.',
        ];

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/inquiries', $payload)->assertCreated();
        }

        $this->postJson('/api/inquiries', $payload)->assertStatus(429);
    }
}
