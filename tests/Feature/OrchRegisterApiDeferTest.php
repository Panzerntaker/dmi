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
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * REGRESI SECURITY-1 100-03 — register-API tidak boleh menunggu SMTP sinkron.
 *
 * Di HEAD 647b056 Api/AuthController::register memanggil
 * sendEmailVerificationNotification() sinkron di dalam request: hanya cabang
 * BARU yang membayar SMTP, sehingga dengan mailer aktif + SMTP lambat
 * (sink delay 600 ms) respons baru ~+956 ms median vs duplikat
 * (overlap=false, OPFOR100-03) — oracle enumerasi yang hidup juga di FPM.
 * Fix: verifikasi dikirim sebagai job antrian koneksi `database` yang di-push
 * di dalam request (insert tabel `jobs`, hitungan ms); SMTP hanya disentuh
 * worker. defer()/afterResponse TIDAK dipakai: keduanya jalan di fase
 * terminate dan di php -S socket belum ditutup sampai terminate selesai,
 * sehingga delta tetap ~+1000 ms terlihat klien (terukur HTTP scratch).
 *
 * Test ini membuktikan semantik queue tanpa durasi dinding: sesudah respons
 * 201, notifikasi BELUM terkirim, tepat satu job ter-push ke koneksi database
 * (bukan dieksekusi sinkron), dan jatah MailBudget terpakai tepat satu.
 * Job dijalankan manual (Queue worker disimulasikan) -> notifikasi terkirim.
 * Di HEAD (sinkron) notifikasi sudah terkirim saat respons diterima dan
 * tabel jobs kosong — kedua assertion pertama gagal.
 *
 * Catatan: MailBudgetConsumeTimingTest lama meng-assert notifikasi terkirim
 * sinkron sesudah register; dengan fix queue, assertion itu perlu
 * menjalankan job dulu (lihat catatan di 110-security1-auth-seat-fix.md).
 */
class OrchRegisterApiDeferTest extends TestCase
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
            'name' => 'Calon Peserta Defer',
            'email' => $email,
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ];
    }

    public function test_new_registration_queues_verification_job_instead_of_sending_inline(): void
    {
        Notification::fake();
        $before = app(MailBudget::class)->used();
        $jobsBefore = DB::table('jobs')->count();

        $this->postJson('/api/auth/register', $this->payload('defer.baru@gmail.com'))->assertCreated();

        $user = User::query()->where('email', 'defer.baru@gmail.com')->firstOrFail();

        // Inti fix: TIDAK ada email pada jalur request (respons tidak menunggu SMTP).
        Notification::assertNotSentTo($user, VerifyEmailNotification::class);
        Notification::assertNothingSent();

        // Tepat satu job ter-push ke antrean database; jatah terpakai tepat satu.
        $this->assertSame($jobsBefore + 1, DB::table('jobs')->count(), 'Register baru harus push tepat satu job verifikasi ke tabel jobs.');
        $this->assertSame($before + 1, app(MailBudget::class)->used());

        // Worker disimulasikan: jalankan job dari antrean, notifikasi terkirim.
        $this->artisan('queue:work', ['--once' => true, '--queue' => 'default'])->assertSuccessful();

        Notification::assertSentTo($user, VerifyEmailNotification::class);
        $this->assertSame($before + 1, app(MailBudget::class)->used(), 'Pengiriman job sukses tidak boleh refund/memakai jatah lagi.');
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_duplicate_registration_sends_nothing_queues_nothing_consumes_nothing(): void
    {
        Notification::fake();
        $existing = User::factory()->create(['email' => 'defer.dup@gmail.com']);
        $before = app(MailBudget::class)->used();
        $jobsBefore = DB::table('jobs')->count();

        $this->postJson('/api/auth/register', $this->payload('defer.dup@gmail.com'))->assertCreated();

        Notification::assertNotSentTo($existing, VerifyEmailNotification::class);
        $this->assertSame($jobsBefore, DB::table('jobs')->count());
        $this->assertSame($before, app(MailBudget::class)->used());
    }
}
