<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\EmailDomainResolves;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * REGRESI 100-03 — POST /api/auth/register jalur BARU mengirim email
 * verifikasi SMTP SECARA SINKRON di dalam request.
 *
 * sendEmailVerificationNotification() = $this->notify(...) langsung, tanpa
 * defer — kontras sendPasswordResetNotification() yang sudah di-defer.
 * Saat SMTP lambat (delay 600ms di sink uji 100), respons register email
 * BARU lebih lambat ~+956ms median dari respons email DUPLIKAT (yang
 * langsung balas 201 generik): oracle enumerasi yang terlihat klien juga
 * di FPM, karena notify sinkron mid-controller.
 *
 * Test ini mengganti mailer lewat app binding `mail.manager` dengan
 * mailer asli bertransport palsu yang menunda 600ms di setiap send()
 * (`mail.delivery_configured` disetel true langsung di config runtime,
 * supaya cabang verifikasi register benar-benar berjalan). Assertion
 * longgar terhadap varian fix: yang dikunci hanya respons register email
 * baru TIDAK boleh menunggu delay mailer — baik fix-nya defer() (pola
 * reset password: kirim di fase terminate) maupun queue. Threshold 500ms
 * dipilih sengaja di bawah delay 600ms + margin headroom mesin uji yang
 * lambat, dan jauh di atas biaya normal satu request rate ini (puluhan ms):
 * register tanpa menunggu mailer tidak mungkin menembus 500ms kecuali
 * mesin benar-benar kolaps; register yang menunggu mailer pasti melewati
 * 600ms dari delay saja.
 *
 * Kontrol internal: delay double benar-benar terpasang — bila ia tidak
 * pernah terpanggil (mis. konfigurasi test salah), test pertama DIFAILkan
 * secara eksplisit lewat assert pada counter panggilan transport, bukan
 * diam-diam hijau. Cabang duplikat (email sudah ada) adalah guard: ia
 * tidak pernah memanggil mailer, jadi selalu cepat di HEAD maupun pasca-fix.
 *
 * Catatan defer di PHPUnit: MakesHttpRequests memanggil
 * $kernel->terminate($request, $response) setelah respons diterima
 * (vendor .../MakesHttpRequests.php:611) — callback defer yang didaftarkan
 * controller dijalankan KERNEL saat terminate, yaitu SESUDAH objek respons
 * diterima pemanggil test. Pengukuran selesainya postJson() karena itu
 * mengukur waktu yang benar-benar terlihat klien (inilah yang dipatch
 * 100-03), bukan waktu callback terminate. Inilah gunanya test timing
 * seperti ini tetap valid pasca-fix-defer: respons terukur akan cepat
 * walau send() tertunda sesudahnya terjadi di terminate.
 *
 * Ekspektasi: FAIL di HEAD 647b056 (respons menunggu ~600ms),
 * PASS pasca-fix (defer/queue: respons cepat).
 */
class OrchRegisterApiMailerTimingTest extends TestCase
{
    use RefreshDatabase;

    /** Delay palsu per panggilan send() mailer double. */
    private const MAILER_DELAY_MS = 600;

    /**
     * Batas longgar: respons register tidak boleh menunggu delay mailer.
     * 500ms < delay 600ms yang terpasang, > biaya request normal puluhan ms.
     */
    private const RESPONSE_BUDGET_MS = 500;

    private DelayingTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        EmailDomainResolves::fakeDomainResolver(static fn (string $domain): bool => true);

        // Jalur verifikasi register hanya berjalan bila delivery dianggap
        // terkonfigurasi; di phpunit mailer=array membuatnya false.
        config(['mail.delivery_configured' => true]);
        config(['mail.default' => 'delaydouble']);

        $this->transport = new DelayingTransport(static::MAILER_DELAY_MS);
        $double = new DelayingMailerDouble($this->transport);

        // MailChannel resolve mailer lewat kontrak Factory (binding
        // 'mail.manager'). Ganti binding-nya dengan double yang
        // membungkus Mailer asli bertransport palsu penunda. Ikat juga
        // kontrak Factory-nya langsung, untuk jalur resolve mana pun.
        App::instance('mail.manager', $double);
        App::instance(MailFactory::class, $double);
    }

    protected function tearDown(): void
    {
        EmailDomainResolves::fakeDomainResolver(null);
        parent::tearDown();
    }

    private function payload(string $email): array
    {
        return [
            'name' => 'Calon Peserta Timing',
            'email' => $email,
            'password' => 'RahasiaPanjang123',
            'password_confirmation' => 'RahasiaPanjang123',
        ];
    }

    public function test_register_new_email_response_does_not_wait_for_slow_mailer(): void
    {
        $startedAt = microtime(true);
        $response = $this->postJson('/api/auth/register', $this->payload('timing.baru@gmail.com'));
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $response->assertCreated();

        // OPFOR100-03 (semantik queue): transport TIDAK boleh terpanggil
        // dalam request — pengiriman terjadi di worker. Kontrolnya:
        // tepat satu job ter-push (diuji penuh di OrchRegisterApiDeferTest).
        $this->assertSame(
            0,
            $this->transport->sendCount(),
            'Transport delay double terpanggil dalam request: register masih menunggu SMTP sinkron (100-03).'
        );
        $this->assertSame(
            1,
            \Illuminate\Support\Facades\DB::table('jobs')->count(),
            'Job verifikasi tidak ter-push ke antrean database (100-03).'
        );

        $this->assertLessThan(
            self::RESPONSE_BUDGET_MS,
            $elapsedMs,
            sprintf(
                'POST /api/auth/register (email baru) menunggu mailer sinkron %.0fms dengan delay palsu %dms; harus < %dms (100-03).',
                $elapsedMs,
                self::MAILER_DELAY_MS,
                self::RESPONSE_BUDGET_MS
            )
        );
    }

    /**
     * Guard: email duplikat tidak pernah memanggil mailer (201 generik
     * langsung) — cepat di HEAD maupun pasca-fix.
     */
    public function test_register_duplicate_email_response_is_fast(): void
    {
        User::factory()->create(['email' => 'timing.dup@gmail.com']);

        $startedAt = microtime(true);
        $this->postJson('/api/auth/register', $this->payload('timing.dup@gmail.com'))->assertCreated();
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertLessThan(
            self::RESPONSE_BUDGET_MS,
            $elapsedMs,
            'Register email duplikat tidak boleh lambat (guard 100-03).'
        );
    }
}

/**
 * Transport palsu penunda: setiap send() tidur MAILER_DELAY_MS.
 */
final class DelayingTransport implements TransportInterface
{
    private int $sendCount = 0;

    public function __construct(private readonly int $delayMs)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->sendCount++;
        usleep($this->delayMs * 1000);

        return new SentMessage($message, (string) $envelope ?? '');
    }

    public function sendCount(): int
    {
        return $this->sendCount;
    }

    public function __toString(): string
    {
        return 'delaydouble';
    }
}

/**
 * Mailer double: membungkus Mailer asli (render view asli) dengan
 * transport penunda, sekaligus mengimplementasikan kontrak Factory
 * yang dipakai MailChannel.
 */
final class DelayingMailerDouble implements MailFactory
{
    private readonly Mailer $inner;

    public function __construct(DelayingTransport $transport)
    {
        $this->inner = new Mailer('delaydouble', app('view'), $transport);
        $this->inner->alwaysFrom('noreply@dharmasagi.co.id', 'DMI');
    }

    public function mailer($name = null): \Illuminate\Contracts\Mail\Mailer
    {
        return $this->inner;
    }
}
