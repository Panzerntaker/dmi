<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Jalur pemulihan saat reset lewat email tidak tersedia: admin menyetel kata
 * sandi sementara dari panel.
 *
 * Yang dijaga tes ini:
 *   - kata sandi benar-benar berubah (di-hash, bukan plaintext);
 *   - semua token API lama dicabut;
 *   - tidak ada baris password_reset_tokens yang dibuat (ini bukan alur token);
 *   - audit_logs mencatat aksi tanpa memuat kata sandi;
 *   - non-admin tidak bisa memakainya.
 */
class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'SandiSementara123';

    public function test_admin_can_set_a_temporary_password(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create([
            'email' => 'peserta.lupa@example.com',
            'password' => 'SandiLamaYangPanjang1',
        ]);
        $target->createToken('lama');

        $this->actingAs($admin)
            ->post('/admin/akses/sandi', [
                'email' => 'peserta.lupa@example.com',
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasNoErrors();

        $fresh = $target->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password), 'Kata sandi tidak berubah.');
        $this->assertFalse(Hash::check('SandiLamaYangPanjang1', $fresh->password));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $target->id)->count());
    }

    public function test_it_does_not_create_a_reset_token(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'peserta.lupa@example.com']);

        $this->actingAs($admin)->post('/admin/akses/sandi', [
            'email' => 'peserta.lupa@example.com',
            'current_password' => 'password',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_password_is_never_written_to_the_audit_log(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'peserta.lupa@example.com']);

        $this->actingAs($admin)->post('/admin/akses/sandi', [
            'email' => 'peserta.lupa@example.com',
            'current_password' => 'password',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        $entries = AuditLog::query()->where('action', 'admin.password_reset')->get();
        $this->assertCount(1, $entries);

        foreach ($entries as $entry) {
            $blob = json_encode($entry->toArray());
            $this->assertStringNotContainsString(self::NEW_PASSWORD, $blob, 'Kata sandi bocor ke audit_logs.');
        }
    }

    public function test_non_admin_cannot_use_the_recovery_endpoint(): void
    {
        $member = User::factory()->create();
        User::factory()->create(['email' => 'peserta.lupa@example.com']);

        $this->actingAs($member)
            ->post('/admin/akses/sandi', [
                'email' => 'peserta.lupa@example.com',
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertNotFound();

        $this->assertFalse(Hash::check(self::NEW_PASSWORD, User::query()->where('email', 'peserta.lupa@example.com')->first()->password));
    }

    public function test_unknown_email_is_rejected_with_a_clear_message(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post('/admin/akses/sandi', [
                'email' => 'tidak.ada@example.com',
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasErrors('email');
    }

    public function test_weak_password_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create(['email' => 'peserta.lupa@example.com']);

        $this->actingAs($admin)
            ->post('/admin/akses/sandi', [
                'email' => 'peserta.lupa@example.com',
                'current_password' => 'password',
                'password' => 'pendek',
                'password_confirmation' => 'pendek',
            ])
            ->assertSessionHasErrors('password');
    }
}
