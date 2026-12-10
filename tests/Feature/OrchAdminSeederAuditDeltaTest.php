<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REGRESI 101-05 — AdminSeeder mempromosikan member menjadi admin +
 * memverifikasi email + melahirkan baris allowlist, TANPA audit_logs.
 *
 * Setiap jalur promosi lain (panel web storeAdmin, API store) mencatat
 * AuditLog; seeder adalah jalur promosi dengan kekuasaan sama (termasuk
 * cabang user-baru yang langsung lahir ber-role admin terverifikasi)
 * tetapi tidak menulis satu baris audit pun (delta 0, termasuk re-run).
 * Yang dikunci di sini bukan bentuk barisnya — cukup: delta audit_logs
 * > 0 DAN ada baris audit yang menunjuk tindakan promosi/penyediaan
 * admin untuk email target. Cukup longgar untuk varian fix mana pun
 * (record lewat AuditLogger::record atau create langsung) selama jejak
 * promosinya tercatat dan bisa dicari per email/uid target.
 *
 * Catatan harness: phpunit.xml menyetel ADMIN_EMAIL='' agar seeder tanpa
 * env adalah no-op; test ini menyuntik $_ENV langsung (sumber yang dibaca
 * AdminSeeder) dan memulihkannya sesudahnya.
 *
 * Ekspektasi: FAIL di HEAD 647b056 (delta 0), PASS pasca-fix 101-05.
 */
class OrchAdminSeederAuditDeltaTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ADMIN_EMAIL', 'ADMIN_NAME', 'ADMIN_PASSWORD', 'ADMIN_FORCE_UPDATE', 'ADMIN_LABEL'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function seedEnv(string $email): void
    {
        $_ENV['ADMIN_EMAIL'] = $email;
        $_ENV['ADMIN_NAME'] = 'Calon Admin Uji';
        $_ENV['ADMIN_PASSWORD'] = '';
        $_ENV['ADMIN_FORCE_UPDATE'] = 'false';
        unset($_ENV['ADMIN_LABEL']);
    }

    public function test_seeder_promotion_of_existing_member_writes_audit_row(): void
    {
        $email = 'calon-admin-seeder@example.com';
        $user = User::factory()->unverified()->create([
            'email' => $email,
            'role' => User::ROLE_MEMBER,
            'email_verified_at' => null,
        ]);
        $auditBefore = AuditLog::query()->count();

        $this->seedEnv($email);
        (new AdminSeeder)->run();

        $user->refresh();
        $this->assertSame(User::ROLE_ADMIN, $user->role, 'Setup: promosi seeder tidak terjadi.');
        $this->assertTrue(Admin::query()->where('uid', $user->uid)->exists(), 'Setup: baris allowlist tidak lahir.');

        $auditAfter = AuditLog::query()->count();
        $this->assertGreaterThan(
            $auditBefore,
            $auditAfter,
            'AdminSeeder mempromosikan tanpa satu pun baris audit_logs (101-05).'
        );

        // Jejaknya harus bisa ditemukan per target (email atau uid promosi).
        $found = AuditLog::query()
            ->where('id', '>', 0)
            ->get()
            ->contains(function (AuditLog $log) use ($email, $user): bool {
                $haystack = json_encode([
                    $log->action, $log->target_type, $log->target_id, $log->actor_email,
                    $log->before, $log->after, $log->meta,
                ]);

                return str_contains((string) $haystack, $email) || str_contains((string) $haystack, (string) $user->uid);
            });
        $this->assertTrue($found, 'Tidak ada baris audit yang menunjuk promosi admin untuk target seeder.');
    }

    public function test_seeder_creation_of_brand_new_admin_writes_audit_row(): void
    {
        $email = 'baru-admin-seeder@example.com';
        $_ENV['ADMIN_EMAIL'] = $email;
        $_ENV['ADMIN_NAME'] = 'Admin Baru Uji';
        $_ENV['ADMIN_PASSWORD'] = 'SandiAdminBaru123';
        $_ENV['ADMIN_FORCE_UPDATE'] = 'false';
        unset($_ENV['ADMIN_LABEL']);

        $auditBefore = AuditLog::query()->count();
        (new AdminSeeder)->run();

        $this->assertTrue(User::query()->where('email', $email)->where('role', User::ROLE_ADMIN)->exists(), 'Setup: admin baru tidak lahir.');
        $this->assertGreaterThan(
            $auditBefore,
            AuditLog::query()->count(),
            'AdminSeeder membuat admin baru tanpa audit_logs (101-05).'
        );
    }
}
