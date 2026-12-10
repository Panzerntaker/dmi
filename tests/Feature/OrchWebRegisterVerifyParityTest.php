<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Rules\EmailDomainResolves;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * TODO100 #26 (F-06) — paritas verifikasi email register web vs API.
 *
 * Register API mengantrekan VerifyEmailNotification sebagai job database
 * (OPFOR100-03) bila `mail.delivery_configured` true. Register web
 * (/daftar-akun) TIDAK pernah mengirim apa pun: akun dari jalur web tidak
 * pernah menerima tautan verifikasi, sementara jalur API menerimanya.
 *
 * Test ini membuktikan semantik yang sama di jalur web: sesudah redirect,
 * tepat satu job ter-push ke antrean database dan jatah MailBudget terpakai
 * satu; duplikat tidak mengirim/mengantre/membakar jatah; delivery tidak
 * terkonfigurasi = tidak ada job.
 *
 * RED di HEAD f441025: jobs count tidak berubah (0 job di-push).
 */
class OrchWebRegisterVerifyParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        EmailDomainResolves::fakeDomainResolver(static fn (string $domain): bool => true);
        config([
            'mail.delivery_configured' => true,
            'dmi.mail_daily_budget' => 5,
            'queue.default' => 'database',
        ]);
    }

    protected function tearDown(): void
    {
        EmailDomainResolves::fakeDomainResolver(null);
        parent::tearDown();
    }

    private function payload(string $email): array
    {
        return [
            'name' => 'Calon Peserta Web',
            'email' => $email,
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ];
    }

    public function test_web_registration_queues_verification_job_when_delivery_configured(): void
    {
        Notification::fake();
        $before = app(MailBudget::class)->used();
        $jobsBefore = DB::table('jobs')->count();

        $this->from('/daftar-akun')
            ->post('/daftar-akun', $this->payload('web.baru@gmail.com'))
            ->assertRedirect(route('login'));

        $user = User::query()->where('email', 'web.baru@gmail.com')->firstOrFail();

        $this->assertSame($jobsBefore + 1, DB::table('jobs')->count(), 'Register web baru harus push tepat satu job verifikasi ke tabel jobs (paritas API).');
        $this->assertSame($before + 1, app(MailBudget::class)->used(), 'Register web baru membakar tepat satu jatah MailBudget.');

        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default'])->assertSuccessful();

        Notification::assertSentTo($user, VerifyEmailNotification::class);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_web_duplicate_registration_queues_nothing(): void
    {
        Notification::fake();
        $existing = User::factory()->create(['email' => 'web.dup@gmail.com']);
        $before = app(MailBudget::class)->used();
        $jobsBefore = DB::table('jobs')->count();

        $this->from('/daftar-akun')
            ->post('/daftar-akun', $this->payload('web.dup@gmail.com'))
            ->assertRedirect(route('login'));

        Notification::assertNotSentTo($existing, VerifyEmailNotification::class);
        $this->assertSame($jobsBefore, DB::table('jobs')->count());
        $this->assertSame($before, app(MailBudget::class)->used());
    }

    public function test_web_registration_queues_nothing_when_delivery_not_configured(): void
    {
        config(['mail.delivery_configured' => false]);
        Notification::fake();
        $jobsBefore = DB::table('jobs')->count();

        $this->from('/daftar-akun')
            ->post('/daftar-akun', $this->payload('web.nodeliv@gmail.com'))
            ->assertRedirect(route('login'));

        $this->assertDatabaseHas('users', ['email' => 'web.nodeliv@gmail.com']);
        $this->assertSame($jobsBefore, DB::table('jobs')->count());
        Notification::assertNothingSent();
    }
}
