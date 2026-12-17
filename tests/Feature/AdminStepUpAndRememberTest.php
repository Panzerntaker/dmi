<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S-02: step-up current_password untuk aksi moderasi akun admin dan
 * penonaktifan remember-me 400 hari untuk akun admin.
 */
class AdminStepUpAndRememberTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'SandiAdminStepUp123';

    private function admin(string $email = 'admin.stepup@gmail.com'): User
    {
        return User::factory()->admin()->create([
            'email' => $email,
            'password' => self::ADMIN_PASSWORD,
        ]);
    }

    private function member(string $email = 'peserta.stepup@gmail.com', string $password = 'SandiMember123'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => $password,
        ]);
    }

    /**
     * Cookie recaller yang masih aktif (bukan cookie "forget" yang kedaluwarsa).
     *
     * @return array{0: string, 1: string}|null
     */
    private function activeRememberCookie(TestResponse $response): ?array
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (! str_starts_with($cookie->getName(), 'remember_web_')) {
                continue;
            }

            if ($cookie->getValue() === null || $cookie->getValue() === '') {
                continue;
            }

            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() <= time()) {
                continue;
            }

            return [$cookie->getName(), $cookie->getValue()];
        }

        return null;
    }

    public function test_disable_requires_current_password_and_rejects_missing_or_wrong(): void
    {
        $admin = $this->admin();
        $member = $this->member();

        $this->actingAs($admin)
            ->patch('/admin/pengguna/'.$member->uid.'/disable', [
                'reason' => 'Uji tanpa sandi',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertFalse($member->fresh()->isDisabled());

        $this->actingAs($admin)
            ->patch('/admin/pengguna/'.$member->uid.'/disable', [
                'reason' => 'Uji sandi salah',
                'current_password' => 'SandiSalahSekali123',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertFalse($member->fresh()->isDisabled());

        $this->actingAs($admin)
            ->patch('/admin/pengguna/'.$member->uid.'/disable', [
                'reason' => 'Pelanggaran berulang',
                'current_password' => self::ADMIN_PASSWORD,
            ])
            ->assertRedirect();

        $member->refresh();
        $this->assertTrue($member->isDisabled());
        // reason tetap ikut tersimpan saat step-up valid.
        $this->assertSame('Pelanggaran berulang', $member->disabled_reason);
    }

    public function test_delete_requires_current_password_and_rejects_missing_or_wrong(): void
    {
        $admin = $this->admin('admin.hapus@gmail.com');
        $member = $this->member('peserta.hapus@gmail.com');

        $this->actingAs($admin)
            ->delete('/admin/pengguna/'.$member->uid)
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('users', ['uid' => $member->uid]);

        $this->actingAs($admin)
            ->delete('/admin/pengguna/'.$member->uid, [
                'current_password' => 'SandiSalahSekali123',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('users', ['uid' => $member->uid]);

        $this->actingAs($admin)
            ->delete('/admin/pengguna/'.$member->uid, [
                'current_password' => self::ADMIN_PASSWORD,
            ])
            ->assertRedirect();
        $this->assertDatabaseMissing('users', ['uid' => $member->uid]);
    }

    public function test_admin_users_page_renders_current_password_fields_for_disable_and_delete(): void
    {
        $admin = $this->admin('admin.tampilan@gmail.com');
        $member = $this->member('peserta.tampilan@gmail.com');

        $html = (string) $this->actingAs($admin)
            ->get('/admin/pengguna?q=peserta.tampilan')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="disable-current-password-'.$member->uid.'"', $html);
        $this->assertStringContainsString('id="delete-current-password-'.$member->uid.'"', $html);
        $this->assertStringContainsString('type="password" name="current_password"', $html);
        $this->assertStringContainsString('autocomplete="current-password"', $html);
        $this->assertStringContainsString('name="reason"', $html);
    }

    public function test_member_remember_me_still_issues_a_working_recaller_cookie(): void
    {
        $member = $this->member('peserta.ingat@gmail.com', self::ADMIN_PASSWORD);

        $login = $this->post('/masuk', [
            'email' => $member->email,
            'password' => self::ADMIN_PASSWORD,
            'remember' => '1',
        ]);
        $login->assertRedirect('/akun');

        $cookie = $this->activeRememberCookie($login);
        $this->assertNotNull($cookie, 'Member dengan remember=1 harus tetap mendapat cookie recaller.');

        $this->flushSession();
        Auth::forgetGuards();

        $this->withUnencryptedCookie($cookie[0], $cookie[1])
            ->get('/akun')
            ->assertOk();
    }

    public function test_admin_login_with_remember_does_not_set_recaller_and_rotates_token(): void
    {
        $admin = $this->admin('admin.ingat@gmail.com');
        $tokenBefore = (string) $admin->remember_token;
        $this->assertNotSame('', $tokenBefore);

        $login = $this->post('/masuk', [
            'email' => $admin->email,
            'password' => self::ADMIN_PASSWORD,
            'remember' => '1',
        ]);
        $login->assertRedirect(route('admin.dashboard'));

        $this->assertNull(
            $this->activeRememberCookie($login),
            'Admin tidak boleh mendapat cookie remember-me yang masih aktif.'
        );
        $this->assertNotSame($tokenBefore, (string) $admin->fresh()->remember_token);
    }

    public function test_old_admin_recaller_cookie_cannot_resurrect_a_session_after_admin_login(): void
    {
        $user = $this->member('naik.admin@gmail.com', self::ADMIN_PASSWORD);

        $memberLogin = $this->post('/masuk', [
            'email' => $user->email,
            'password' => self::ADMIN_PASSWORD,
            'remember' => '1',
        ]);
        $memberLogin->assertRedirect('/akun');
        $oldCookie = $this->activeRememberCookie($memberLogin);
        $this->assertNotNull($oldCookie, 'Login member awal harus menghasilkan recaller.');

        // Promosikan akun yang cookie recaller-nya sudah terlanjur dipegang.
        $user->forceFill(['role' => User::ROLE_ADMIN])->save();
        Admin::create([
            'uid' => $user->uid,
            'email' => $user->email,
            'label' => 'Admin Uji',
            'added_by' => 'test',
        ]);

        $this->flushSession();
        Auth::forgetGuards();

        // Login admin (remember=1 diabaikan): token diputar, cookie lama mati.
        $adminLogin = $this->post('/masuk', [
            'email' => $user->email,
            'password' => self::ADMIN_PASSWORD,
            'remember' => '1',
        ]);
        $adminLogin->assertRedirect(route('admin.dashboard'));
        $this->assertNull($this->activeRememberCookie($adminLogin));

        $this->flushSession();
        Auth::forgetGuards();

        $this->withUnencryptedCookie($oldCookie[0], $oldCookie[1])
            ->get('/akun')
            ->assertRedirect('/masuk');
    }

    public function test_promoting_member_invalidates_existing_remember_token(): void
    {
        $admin = $this->admin('super.promote@gmail.com');
        $member = $this->member('member.promote@gmail.com');
        $member->forceFill(['remember_token' => 'tok-member-sebelum-promosi'])->save();

        $this->actingAs($admin)
            ->post('/admin/akses', [
                'current_password' => self::ADMIN_PASSWORD,
                'email' => $member->email,
                'label' => 'Admin Baru',
            ])
            ->assertRedirect();

        $member->refresh();
        $this->assertSame(User::ROLE_ADMIN, $member->role);
        $this->assertNull($member->remember_token);
    }

    public function test_migration_nulls_remember_tokens_for_current_admin_accounts(): void
    {
        $roleAdmin = User::factory()->create([
            'email' => 'role.admin@gmail.com',
            'role' => User::ROLE_ADMIN,
            'remember_token' => 'tok-role-admin',
        ]);

        $listedAdmin = User::factory()->create([
            'email' => 'listed.admin@gmail.com',
            'role' => User::ROLE_MEMBER,
            'remember_token' => 'tok-listed-admin',
        ]);
        Admin::create([
            'uid' => $listedAdmin->uid,
            'email' => $listedAdmin->email,
            'label' => 'Terdaftar di allowlist',
            'added_by' => 'test',
        ]);

        $member = User::factory()->create([
            'email' => 'member.ingat@gmail.com',
            'role' => User::ROLE_MEMBER,
            'remember_token' => 'tok-member',
        ]);

        $migration = require database_path('migrations/2026_12_17_000026_clear_admin_remember_tokens.php');
        $migration->up();

        $this->assertNull($roleAdmin->fresh()->remember_token);
        $this->assertNull($listedAdmin->fresh()->remember_token);
        $this->assertSame('tok-member', $member->fresh()->remember_token);
    }
}
