<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Memo internal admisi tidak boleh sampai ke peserta lewat portal web.
 *
 * API sudah punya jaminan ini (test_member_never_receives_internal_admin_note
 * di Api/RegistrationApiTest). Portal Blade sempat mencetak `admin_note`
 * langsung, sehingga jaminan itu hanya berlaku di satu pintu.
 */
class PortalAdminNoteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_portal_does_not_render_internal_admin_note(): void
    {
        $user = User::factory()->create(['email' => 'peserta.portal@example.com']);
        $token = $user->createToken('test')->plainTextToken;

        $regCode = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/registrations', [
                'programId' => 'bi-analyst',
                'batchIndex' => 0,
                'name' => 'Peserta Uji',
                'email' => 'peserta.portal@example.com',
                'phone' => '081234567890',
                'affiliation' => 'Umum',
                'consent' => '1',
            ])
            ->assertCreated()
            ->json('regCode');

        $registration = Registration::query()->whereKey($regCode)->firstOrFail();
        $registration->forceFill([
            'admin_note' => 'INTERNAL: jangan dikonfirmasi sebelum pelunasan.',
        ])->save();

        $html = $this->actingAs($user)->get('/akun')->assertOk()->getContent();

        $this->assertStringNotContainsString('INTERNAL', $html, 'Memo internal bocor ke portal peserta.');
        $this->assertStringNotContainsString('Catatan admisi', $html);

        // Pendaftarannya tetap tampil — yang dihilangkan hanya memonya.
        $this->assertStringContainsString($regCode, $html);
    }
}
