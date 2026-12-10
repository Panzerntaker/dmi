<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PATCHER-2 111 @647b056: regresi OPFOR101-02..06.
 */
class Security2Admin111Test extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::factory()->admin()->create();
    }

    private function makeReg(string $code, string $status, array $over = []): Registration
    {
        return Registration::create(array_merge([
            'reg_code' => $code,
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => 'Batch Uji 111 · 14-15 Des 2099',
            'batch_place' => 'Kampus Uji',
            'batch_start_date' => '2099-12-14',
            'batch_end_date' => '2099-12-15',
            'full_name' => 'Peserta '.$code,
            'email' => strtolower($code).'@example.com',
            'phone' => '0812000000111',
            'phone_norm' => '0812000000111',
            'affiliation' => 'Umum',
            'total_price' => 100000,
            'status' => $status,
            'admin_note' => '',
        ], $over));
    }

    // (a) OPFOR101-02: filter=overdue tidak lagi 500; hanya overdue tampil; paginator ada.
    public function test_overdue_filter_no_longer_500_and_paginates(): void
    {
        $admin = $this->makeAdmin();
        // overdue: pending + batch lewat (ISO lampau)
        $this->makeReg('REG-OD-001', Registration::STATUS_PENDING, [
            'batch_start_date' => '2020-01-01', 'batch_end_date' => '2020-01-02',
            'batch_label' => 'Batch Lama · 01-02 Jan 2020',
        ]);
        $this->makeReg('REG-OD-002', Registration::STATUS_CONFIRMED, [
            'batch_start_date' => '2020-02-01', 'batch_end_date' => '2020-02-02',
            'batch_label' => 'Batch Lama 2 · 01-02 Feb 2020',
        ]);
        // tidak overdue: batch masa depan
        $this->makeReg('REG-OD-003', Registration::STATUS_PENDING);
        // paid lewat — bukan intake, tidak boleh muncul di overdue
        $this->makeReg('REG-OD-004', Registration::STATUS_PAID, [
            'batch_start_date' => '2020-01-01', 'batch_end_date' => '2020-01-02',
        ]);

        $res = $this->actingAs($admin)->get('/admin/pendaftaran?filter=overdue');
        $res->assertOk();
        $html = (string) $res->getContent();
        $this->assertStringContainsString('REG-OD-001', $html);
        $this->assertStringContainsString('REG-OD-002', $html);
        $this->assertStringNotContainsString('REG-OD-003', $html);
        $this->assertStringNotContainsString('REG-OD-004', $html);

        // halaman 2 kosong tapi tetap 200 (bukan 500)
        $this->actingAs($admin)->get('/admin/pendaftaran?filter=overdue&page=2')->assertOk();

        // default filter juga 200 (sebelumnya orderByDesc('id') ikut rusak)
        $this->actingAs($admin)->get('/admin/pendaftaran')->assertOk();
    }

    // (b) OPFOR101-03: enrolled paginasi grup nyata — peserta halaman lain tidak termuat.
    public function test_enrolled_paginates_groups_really(): void
    {
        $admin = $this->makeAdmin();
        Program::create([
            'id' => 'prog-111', 'reg_code' => 'PX', 'title' => 'Program 111',
            'scheme' => 'mandiri', 'scheme_label' => 'Pelatihan Mandiri',
            'scheme_code' => 'X', 'cat' => 'data', 'cat_label' => 'Data & BI',
            'price' => 100000, 'fee_uji' => 0, 'fee_latih' => 100000, 'jp' => 8,
            'unit_group' => 'J.620100', 'audience' => 'Umum', 'outcome' => 'Mampu',
            'delivery' => 'Online', 'requirements_json' => [], 'units_json' => [],
            'curriculum_json' => [], 'active' => true,
        ]);

        // 25 grup x 3 peserta = 75 paid. Halaman 1 = 20 grup (60 peserta).
        $now = now()->toDateTimeString();
        $rows = [];
        for ($g = 1; $g <= 25; $g++) {
            for ($i = 1; $i <= 3; $i++) {
                $rows[] = [
                    'reg_code' => sprintf('REG-EN111-G%02d-%d', $g, $i),
                    'user_uid' => '', 'program_id' => 'prog-111',
                    'program_title' => 'Program 111', 'scheme' => 'mandiri',
                    'batch_label' => sprintf('Batch Grup %02d', $g),
                    'batch_place' => 'Kampus 111',
                    'batch_start_date' => '2099-01-01', 'batch_end_date' => '2099-01-02',
                    'full_name' => 'Peserta G'.$g.'-'.$i,
                    'email' => 'g'.$g.'i'.$i.'@example.com', 'phone' => '0812',
                    'phone_norm' => '0812', 'affiliation' => 'Umum',
                    'total_price' => 100000, 'status' => 'paid', 'admin_note' => '',
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        DB::table('registrations')->insert($rows);

        $res1 = $this->actingAs($admin)->get('/admin/enrolled');
        $res1->assertOk();
        $html1 = (string) $res1->getContent();
        $this->assertStringContainsString('REG-EN111-G01-1', $html1);
        $this->assertStringContainsString('Batch Grup 20', $html1);
        $this->assertStringContainsString('page=2', $html1, 'links paginasi grup harus ada');
        // grup 21-25 peserta TIDAK dimuat di halaman 1
        $this->assertStringNotContainsString('REG-EN111-G21-1', $html1);
        $this->assertStringNotContainsString('Batch Grup 21', $html1);
        $this->assertLessThan(5 * 1024 * 1024, strlen($html1), 'HTML enrolled halaman 1 harus <5MB');

        $res2 = $this->actingAs($admin)->get('/admin/enrolled?page=2');
        $res2->assertOk();
        $html2 = (string) $res2->getContent();
        $this->assertStringContainsString('REG-EN111-G21-1', $html2);
        $this->assertStringContainsString('Batch Grup 25', $html2);
        $this->assertStringNotContainsString('REG-EN111-G01-1', $html2);

        // q peserta: hanya peserta cocok yang tampil
        $resQ = $this->actingAs($admin)->get('/admin/enrolled?q='.urlencode('Peserta G7-2'));
        $resQ->assertOk();
        $htmlQ = (string) $resQ->getContent();
        $this->assertStringContainsString('REG-EN111-G07-2', $htmlQ);
        $this->assertStringNotContainsString('REG-EN111-G07-1', $htmlQ);
        $this->assertStringNotContainsString('REG-EN111-G07-3', $htmlQ);

        // fase & program filter tetap bekerja
        $this->actingAs($admin)->get('/admin/enrolled?phase=past')->assertOk()
            ->assertDontSee('REG-EN111-G01-1', false);
        $this->actingAs($admin)->get('/admin/enrolled?phase=upcoming')->assertOk()
            ->assertSee('REG-EN111-G01-1', false);
        $this->actingAs($admin)->get('/admin/enrolled?programId=prog-111')->assertOk()
            ->assertSee('REG-EN111-G01-1', false);
        $this->actingAs($admin)->get('/admin/enrolled?programId=tidak-ada')->assertOk()
            ->assertDontSee('REG-EN111-G01-1', false);
    }

    // (b2) banner registrations: count agregat (peserta paid upcoming ikut, past tidak)
    public function test_registrations_banner_counts_paid_by_phase_via_aggregate(): void
    {
        $admin = $this->makeAdmin();
        $this->makeReg('REG-BAN-FUT', Registration::STATUS_PAID); // 2099 -> upcoming
        $this->makeReg('REG-BAN-PAST', Registration::STATUS_PAID, [
            'batch_start_date' => '2020-01-01', 'batch_end_date' => '2020-01-02',
            'batch_label' => 'Batch Lama · 01-02 Jan 2020',
        ]);
        $res = $this->actingAs($admin)->get('/admin/pendaftaran');
        $res->assertOk();
        // banner harus menyebut 1 Aktif (hanya future)
        $this->assertStringContainsString('(1 Aktif)', (string) $res->getContent());
    }

    // (c) OPFOR101-04: API DELETE yatim super-admin-bootstrap ditolak (bukan 204).
    public function test_api_delete_orphan_allowlist_rejected(): void
    {
        $admin = $this->makeAdmin();
        Admin::query()->create([
            'uid' => 'super-admin-bootstrap', 'email' => 'yatim111@example.com',
            'label' => 'Yatim 111', 'added_by' => 'test',
        ]);

        $res = $this->actingAs($admin, 'sanctum')->deleteJson('/api/admins/super-admin-bootstrap');
        $res->assertUnprocessable();
        $this->assertTrue(Admin::query()->where('uid', 'super-admin-bootstrap')->exists(), 'Baris yatim harus tetap ada');

        // delete normal tetap 204
        $member = User::factory()->create();
        Admin::query()->create([
            'uid' => $member->uid, 'email' => $member->email,
            'label' => 'Normal 111', 'added_by' => 'test',
        ]);
        $member->forceFill(['role' => User::ROLE_ADMIN])->save();
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/admins/'.$member->uid)->assertNoContent();
        $this->assertFalse(Admin::query()->where('uid', $member->uid)->exists());
    }

    // (d) OPFOR101-05: seeder promosi user existing menulis audit_logs (delta=1); re-run delta 0.
    public function test_admin_seeder_promotion_writes_audit(): void
    {
        $email = 'calon-admin111@example.com';
        $user = User::factory()->unverified()->create([
            'email' => $email, 'role' => User::ROLE_MEMBER, 'email_verified_at' => null,
        ]);
        $before = AuditLog::query()->count();

        $_ENV['ADMIN_EMAIL'] = $email;
        $_ENV['ADMIN_NAME'] = 'Calon Admin 111';
        $_ENV['ADMIN_PASSWORD'] = '';
        $_ENV['ADMIN_FORCE_UPDATE'] = 'false';
        unset($_ENV['ADMIN_LABEL']);

        try {
            (new AdminSeeder)->run();
            $user->refresh();
            $this->assertSame(User::ROLE_ADMIN, $user->role);
            $this->assertNotNull($user->email_verified_at);
            $this->assertSame($before + 1, AuditLog::query()->count(), 'Seeder promosi harus menulis tepat 1 audit_logs');
            $log = AuditLog::query()->where('action', 'admin.seeder_promoted')->first();
            $this->assertNotNull($log);
            $this->assertSame('system', $log->actor_uid);
            $this->assertSame((string) $user->uid, $log->target_id);

            (new AdminSeeder)->run();
            $this->assertSame($before + 1, AuditLog::query()->count(), 'Re-run idempoten tidak boleh menulis audit ganda');
        } finally {
            unset($_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_NAME'], $_ENV['ADMIN_PASSWORD'], $_ENV['ADMIN_FORCE_UPDATE']);
        }
    }

    // (e) OPFOR101-06: expire-holds menulis 1 audit ringkasan per run bila ada expired.
    public function test_expire_holds_writes_one_summary_audit(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin)->post('/admin/program', [
            'id' => 'expire-111', 'reg_code' => 'EX', 'title' => 'Program Expire 111',
            'scheme' => 'mandiri', 'cat' => 'data', 'price' => 100000,
            'fee_uji' => 0, 'fee_latih' => 100000, 'jp' => 8,
            'unit_group' => 'J.620100', 'audience' => 'Umum', 'outcome' => 'Mampu',
            'delivery' => 'Online', 'active' => '1',
            'batch_label' => 'Batch Expire 111', 'batch_place' => 'Kampus Uji', 'batch_seats' => 10,
        ])->assertRedirect();
        $batch = ProgramBatch::query()->where('program_id', 'expire-111')->firstOrFail();
        $batch->forceFill(['seats' => 8, 'capacity' => 10])->save();

        $mk = function (string $code, $hold) {
            return Registration::create([
                'reg_code' => $code, 'user_uid' => '', 'program_id' => 'expire-111',
                'program_title' => 'Program Expire 111', 'scheme' => 'mandiri',
                'batch_label' => 'Batch Expire 111', 'batch_place' => 'Kampus Uji',
                'full_name' => 'Peserta '.$code, 'email' => strtolower($code).'@example.com',
                'phone' => '0812000000', 'phone_norm' => '0812000000', 'affiliation' => 'Umum',
                'total_price' => 100000, 'status' => Registration::STATUS_PENDING,
                'hold_expires_at' => $hold, 'consent_at' => now(),
            ]);
        };
        $mk('REG-EXP111-A', now()->subHour());
        $mk('REG-EXP111-B', now()->subHour());
        $mk('REG-EXP111-C', now()->addHour());

        $before = AuditLog::query()->where('action', 'registration.holds_expired')->count();
        $exit = Artisan::call('registrations:expire-holds');
        $this->assertSame(0, $exit);
        $this->assertSame(Registration::STATUS_EXPIRED, Registration::query()->whereKey('REG-EXP111-A')->value('status'));
        $this->assertSame(Registration::STATUS_PENDING, Registration::query()->whereKey('REG-EXP111-C')->value('status'));
        $this->assertSame($before + 1, AuditLog::query()->where('action', 'registration.holds_expired')->count(), 'Expire-holds harus menulis tepat 1 audit ringkasan');
        $log = AuditLog::query()->where('action', 'registration.holds_expired')->first();
        $this->assertSame('system', $log->actor_uid);
        $this->assertSame(2, (int) ($log->after['count'] ?? 0));

        // run kedua tanpa expired baru: tidak ada audit tambahan
        Artisan::call('registrations:expire-holds');
        $this->assertSame($before + 1, AuditLog::query()->where('action', 'registration.holds_expired')->count());
    }
}
