<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordResetLinkJob;
use App\Jobs\SendVerificationEmailJob;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrchWave41AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function makeAdmin(string $email = 'admin.w41@gmail.com', string $uid = 'usr_admin_w41_main'): User
    {
        $admin = User::factory()->create([
            'uid' => $uid,
            'email' => $email,
            'display_name' => 'Admin W41',
            'role' => User::ROLE_ADMIN,
        ]);

        Admin::create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'label' => 'Administrator TUK',
            'added_by' => 'seed',
        ]);

        return $admin;
    }

    private function makeMember(string $email = 'peserta.w41@gmail.com', string $password = 'RahasiaKuat123'): User
    {
        return User::factory()->create([
            'email' => $email,
            'display_name' => 'Peserta W41',
            'password' => $password,
            'role' => User::ROLE_MEMBER,
        ]);
    }

    public function test_admin_can_disable_and_enable_member_and_kills_existing_sessions_and_tokens(): void
    {
        $admin = $this->makeAdmin();
        $member = $this->makeMember();
        $token = $member->createToken('test-client', ['member'])->plainTextToken;

        DB::table('password_reset_tokens')->insert([
            'email' => $member->email,
            'token' => 'reset-tok-1',
            'created_at' => now(),
        ]);

        // Precondition: token works before disable.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/me')
            ->assertOk();

        // Nonaktifkan lewat panel web admin dengan payload HTML (harus di-strip).
        $this->actingAs($admin)
            ->patch('/admin/pengguna/'.$member->uid.'/disable', [
                'reason' => '<b>Pelanggaran</b> scraping berulang',
                // Step-up S-02: aksi destruktif admin wajib konfirmasi sandi.
                'current_password' => 'password',
            ])
            ->assertRedirect();

        $member->refresh();
        $this->assertTrue($member->isDisabled());
        $this->assertSame('Pelanggaran scraping berulang', $member->disabled_reason);
        $this->assertSame($admin->uid, $member->disabled_by_uid);
        $this->assertSame(0, $member->tokens()->count());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $member->email]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.disabled',
            'target_id' => $member->uid,
        ]);

        // Anti-enumeration oracle: password SALAH pada akun disabled TIDAK boleh bocorkan status disabled!
        app('auth')->forgetGuards();
        $wrongWeb = $this->post('/masuk', [
            'email' => $member->email,
            'password' => 'SalahTotal999',
        ]);
        $wrongWeb->assertSessionHasErrors('email');
        $this->assertStringNotContainsString('dinonaktifkan', (string) session('errors')->first('email'));

        $wrongApi = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'SalahTotal999',
        ])->assertStatus(422);
        $this->assertStringNotContainsString('dinonaktifkan', json_encode($wrongApi->json()));

        // Password BENAR pada akun disabled: ditolak dengan pesan dinonaktifkan (Web 422 / API 403).
        $this->post('/masuk', [
            'email' => $member->email,
            'password' => 'RahasiaKuat123',
        ])->assertSessionHasErrors('email');
        $this->assertStringContainsString('dinonaktifkan', (string) session('errors')->first('email'));
        $this->assertGuest();

        $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'RahasiaKuat123',
        ])->assertStatus(403)->assertJsonPath('message', 'Akun ini telah dinonaktifkan oleh administrator. Alasan: Pelanggaran scraping berulang');

        // Bearer lama mati total (401), dan actingAs in-memory ke route ber-not.disabled / web ditolak.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->actingAs($member)
            ->getJson('/api/auth/me')
            ->assertStatus(403);

        $this->actingAs($member)
            ->get('/akun')
            ->assertRedirect('/masuk');
        $this->assertGuest();

        // W41-SEC-01: 2 tebakan salah awal + 2 lagi (total 4) + tebakan benar pada akun disabled
        // TIDAK boleh menghapus lockout counter; tebakan salah ke-5 harus memicu lock (429 pada percobaan berikutnya).
        app('auth')->forgetGuards();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/auth/login', ['email' => $member->email, 'password' => 'SalahLock'.$i])->assertStatus(422);
        }
        // Tebakan benar pada akun disabled -> tetap 403 dan TIDAK me-reset counter lockout:
        $this->postJson('/api/auth/login', ['email' => $member->email, 'password' => 'RahasiaKuat123'])->assertStatus(403);
        // Tebakan salah ke-5 -> harus mencapai ambang lockout (percobaan ke-6 -> 429).
        $this->postJson('/api/auth/login', ['email' => $member->email, 'password' => 'SalahLock5'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => $member->email, 'password' => 'RahasiaKuat123'])->assertStatus(429);

        // Aktifkan kembali lewat API admin -> user kembali bisa masuk (enable juga clears lockout).
        $this->actingAs($admin)
            ->patchJson('/api/users/'.$member->uid.'/enable')
            ->assertOk()
            ->assertJsonPath('user.disabled', false);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.enabled',
            'target_id' => $member->uid,
        ]);

        $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'RahasiaKuat123',
        ])->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_disabled_user_cannot_reset_password_or_burn_email_jobs(): void
    {
        Mail::fake();
        config(['mail.delivery_configured' => true, 'app.url' => 'https://dharmasagi.example.com']);

        $admin = $this->makeAdmin();
        $member = $this->makeMember('disabled.mail@gmail.com');

        // Buat token reset SEBELUM dinonaktifkan, lalu nonaktifkan.
        $rawToken = Password::broker()->createToken($member);

        $this->actingAs($admin)
            ->patch('/admin/pengguna/'.$member->uid.'/disable', [
                'reason' => 'Spam',
                'current_password' => 'password',
            ])
            ->assertRedirect();

        // Job reset & verifikasi harus refund budget tanpa mengirim email.
        $budget = app(MailBudget::class);
        $b1 = $budget->reserve();
        $b2 = $budget->reserve();
        $this->assertNotNull($b1);
        $this->assertNotNull($b2);
        $usedBefore = $budget->used();

        (new SendVerificationEmailJob((int) $member->getKey(), $b1))->handle($budget);
        (new SendPasswordResetLinkJob($member->email, $b2))->handle($budget);

        $this->assertSame($usedBefore - 2, $budget->used());
        Mail::assertNothingSent();

        // Reset password dengan token yang sudah ada pun ditolak dengan pesan generik.
        app('auth')->forgetGuards();
        $this->postJson('/api/auth/reset-password', [
            'token' => $rawToken,
            'email' => $member->email,
            'password' => 'SandiBaruKuat123',
            'password_confirmation' => 'SandiBaruKuat123',
        ])->assertStatus(422);

        $member->refresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('RahasiaKuat123', $member->password));
    }

    public function test_admin_guards_protect_admins_self_and_hide_surface_from_non_admins(): void
    {
        $admin = $this->makeAdmin('admin.utama@gmail.com', 'usr_admin_utama');
        $otherAdmin = $this->makeAdmin('admin.kedua@gmail.com', 'usr_admin_kedua');
        $member = $this->makeMember('biasa.w41@gmail.com');

        // Guest & member: API admin -> 401/404, OPTIONS /api/users -> 404.
        $this->json('OPTIONS', '/api/users')->assertNotFound();
        $this->getJson('/api/users')->assertUnauthorized();
        $this->actingAs($member)->getJson('/api/users')->assertNotFound();
        $this->actingAs($member)->get('/admin/pengguna')->assertNotFound();

        // Tidak boleh disable/delete diri sendiri atau sesama admin yang masih aktif di allowlist.
        $this->actingAs($admin)
            ->patchJson('/api/users/'.$admin->uid.'/disable')
            ->assertStatus(422);

        $this->actingAs($admin)
            ->patchJson('/api/users/'.$otherAdmin->uid.'/disable')
            ->assertStatus(422);

        $this->actingAs($admin)
            ->deleteJson('/api/users/'.$otherAdmin->uid)
            ->assertStatus(422);

        // Setelah akses admin dicabut lewat /admin/akses, baru bisa dinonaktifkan & dihapus.
        $this->actingAs($admin)
            ->delete('/admin/akses/'.$otherAdmin->uid, ['current_password' => 'password'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->patchJson('/api/users/'.$otherAdmin->uid.'/disable', ['reason' => 'Resign'])
            ->assertOk()
            ->assertJsonPath('user.disabled', true);
    }

    public function test_self_delete_releases_pending_hold_seats_anonymizes_history_and_frees_email(): void
    {
        $member = $this->makeMember('hapus.mandiri@gmail.com', 'SandiHapus123');
        $program = Program::query()->with('batches')->firstOrFail();
        /** @var ProgramBatch $batch */
        $batch = $program->batches->firstOrFail();
        $seatsBefore = (int) $batch->seats;

        // Buat 1 hold pending (mengurangi kursi 1) + 1 riwayat cancelled lama.
        $batch->decrement('seats');
        $pendingReg = Registration::create([
            'reg_code' => 'DMI-REG-202612-W41-HOLD1',
            'user_uid' => $member->uid,
            'program_id' => $program->id,
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Nama Pribadi Pending',
            'email' => $member->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'total_price' => 500000,
            'status' => Registration::STATUS_PENDING,
            'hold_expires_at' => now()->addMinutes(30),
        ]);
        $oldCancelled = Registration::create([
            'reg_code' => 'DMI-REG-202612-W41-CANC1',
            'user_uid' => $member->uid,
            'program_id' => $program->id,
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Nama Pribadi Lama',
            'email' => $member->email,
            'phone' => '081234567890',
            'affiliation' => 'Perusahaan',
            'total_price' => 500000,
            'status' => Registration::STATUS_CANCELLED,
        ]);

        // Salah password ditolak & akun utuh.
        $this->actingAs($member)
            ->delete('/akun', [
                'current_password' => 'Salah123456',
                'confirm_delete' => '1',
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('users', ['uid' => $member->uid]);

        // Password benar + konfirmasi: hapus permanen.
        $this->actingAs($member)
            ->delete('/akun', [
                'current_password' => 'SandiHapus123',
                'confirm_delete' => '1',
            ])
            ->assertRedirect('/masuk');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['uid' => $member->uid]);

        // Kursi hold kembali persis ke jumlah awal.
        $batch->refresh();
        $this->assertSame($seatsBefore, (int) $batch->seats);

        // Kedua registrasi dibatalkan/dianonimkan tanpa PII tersisa.
        $pendingReg->refresh();
        $oldCancelled->refresh();
        foreach ([$pendingReg, $oldCancelled] as $r) {
            $this->assertSame(Registration::STATUS_CANCELLED, $r->status);
            $this->assertSame('', $r->user_uid);
            $this->assertSame('Pengguna Dihapus', $r->full_name);
            $this->assertStringEndsWith('@deleted.invalid', $r->email);
            $this->assertSame('0000000000', $r->phone);
            $this->assertSame('', $r->phone_norm);
            $this->assertSame('', $r->consent_ip_hash);
            $this->assertSame('', $r->admin_note);
        }

        // Audit log mencatat penghapusan tanpa email telanjang.
        $audit = AuditLog::query()->where('action', 'user.self_deleted')->where('target_id', $member->uid)->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('hapus.mandiri@gmail.com', json_encode($audit->toArray()));

        // Email kini bebas didaftarkan ulang sebagai akun baru.
        $this->post('/daftar-akun', [
            'name' => 'Akun Baru',
            'email' => 'hapus.mandiri@gmail.com',
            'password' => 'SandiBaruKuat123',
            'password_confirmation' => 'SandiBaruKuat123',
        ])->assertRedirect('/masuk');
        $this->assertDatabaseHas('users', ['email' => 'hapus.mandiri@gmail.com']);
    }

    public function test_paid_enrolled_user_cannot_be_deleted_via_self_or_admin_endpoints(): void
    {
        $admin = $this->makeAdmin('admin.paidchk@gmail.com', 'usr_admin_paidchk');
        $member = $this->makeMember('lunas.w41@gmail.com', 'SandiLunas123');
        $program = Program::query()->with('batches')->firstOrFail();
        $batch = $program->batches->firstOrFail();

        Registration::create([
            'reg_code' => 'DMI-REG-202612-W41-PAID1',
            'user_uid' => $member->uid,
            'program_id' => $program->id,
            'program_title' => $program->title,
            'scheme' => $program->scheme,
            'batch_label' => $batch->label,
            'batch_place' => $batch->place,
            'full_name' => 'Peserta Lunas',
            'email' => $member->email,
            'phone' => '081299998888',
            'affiliation' => 'Umum',
            'total_price' => 500000,
            'status' => Registration::STATUS_PAID,
        ]);

        // Self-delete API ditolak 422.
        $this->actingAs($member)
            ->deleteJson('/api/auth/account', ['current_password' => 'SandiLunas123'])
            ->assertStatus(422);

        // Admin delete API ditolak 422, tetapi admin disable tetap diizinkan.
        $this->actingAs($admin)
            ->deleteJson('/api/users/'.$member->uid)
            ->assertStatus(422);

        $this->actingAs($admin)
            ->patchJson('/api/users/'.$member->uid.'/disable', ['reason' => 'Akses dibekukan sementara'])
            ->assertOk()
            ->assertJsonPath('user.disabled', true);

        $this->assertDatabaseHas('users', ['uid' => $member->uid]);
        $this->assertDatabaseHas('registrations', ['reg_code' => 'DMI-REG-202612-W41-PAID1', 'status' => Registration::STATUS_PAID]);
    }

    public function test_admin_users_page_portal_delete_ui_and_privasi_links_render_cleanly(): void
    {
        $admin = $this->makeAdmin('admin.ui41@gmail.com', 'usr_admin_ui41');
        $member = $this->makeMember('ui.member41@gmail.com');

        $adminHtml = $this->actingAs($admin)
            ->get('/admin/pengguna?q=ui.member41')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('ui.member41@gmail.com', $adminHtml);
        $this->assertStringContainsString('/admin/pengguna/'.$member->uid.'/disable', $adminHtml);
        $this->assertStringContainsString('/admin/pengguna/'.$member->uid, $adminHtml);

        $portalHtml = $this->actingAs($member)
            ->get('/akun')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Hapus Akun &amp; Data Pribadi', $portalHtml);
        $this->assertStringContainsString('Hapus Akun Saya Permanen', $portalHtml);

        $privasiHtml = $this->get('/privasi')->assertOk()->getContent();
        $this->assertStringContainsString(route('account'), $privasiHtml);
        $this->assertStringContainsString('/akun', $privasiHtml);
    }
}
