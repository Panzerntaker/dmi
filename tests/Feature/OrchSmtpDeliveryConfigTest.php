<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * ORCH-0652-RESEND — konfigurasi pengiriman email harus provider-agnostic.
 *
 * Keputusan Hans (round10-plan §1): satu mailer SMTP aktif. Brevo adalah target
 * primer (smtp-relay.brevo.com, SMTP key) dan Resend alternatif setara
 * (smtp.resend.com, password = API key). Config TIDAK boleh mengandung nama
 * provider; `mail.delivery_configured` hanya boleh true bila kredensial provider
 * yang dipilih benar-benar lengkap: username, password, dan alamat From.
 *
 * Mailer `failover` (smtp -> log) tidak boleh dianggap tersedia: kegagalan SMTP
 * akan berubah menjadi email yang ditelan log tanpa error ke pengguna.
 *
 * Nilai config dihitung dari env saat config dimuat, jadi tes ini mengevaluasi
 * config/mail.php di proses terpisah dengan env yang dikendalikan.
 *
 * Ekspektasi: 4 kasus FAIL di 75d7ec7 (delivery_configured=true padahal
 * kredensial kosong / failover), PASS setelah patch 7269.
 */
class OrchSmtpDeliveryConfigTest extends TestCase
{
    use RefreshDatabase;

    /** From harus domain terverifikasi provider, bukan gmail.com. */
    private const FROM = 'no-reply@dmi.example.com';

    private function deliveryConfigured(array $env): bool
    {
        $script = <<<'PHP'
require 'vendor/autoload.php';
$env = json_decode(getenv('ORCH_ENV_JSON'), true);
foreach ($env as $k => $v) {
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
$config = require 'config/mail.php';
echo json_encode([
    'delivery' => (bool) $config['delivery_configured'],
    'default' => $config['default'] ?? null,
]);
PHP;

        $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
            'ORCH_ENV_JSON' => json_encode($env),
        ]);
        $process->setTimeout(20);
        $process->mustRun();

        $decoded = json_decode(trim($process->getOutput()), true);
        $this->assertIsArray($decoded, 'Output config/mail.php tidak valid: '.$process->getOutput().$process->getErrorOutput());

        return (bool) $decoded['delivery'];
    }

    /**
     * Profil kredensial lengkap untuk provider mana pun — nama host hanya
     * parameter, bukan cabang logika.
     */
    private function fullCredentials(string $host, string $username, string $password = 'kunci_uji_tidak_nyata'): array
    {
        return [
            'MAIL_MAILER' => 'smtp',
            'MAIL_HOST' => $host,
            'MAIL_PORT' => '587',
            'MAIL_SCHEME' => 'smtp',
            'MAIL_USERNAME' => $username,
            'MAIL_PASSWORD' => $password,
            'MAIL_FROM_ADDRESS' => self::FROM,
            'MAIL_FROM_NAME' => 'Dharma Masagi',
        ];
    }

    public function test_brevo_smtp_with_full_credentials_is_configured(): void
    {
        $this->assertTrue($this->deliveryConfigured(
            $this->fullCredentials('smtp-relay.brevo.com', 'brevo-login@smtp-brevo.com')
        ));
    }

    public function test_resend_smtp_with_full_credentials_is_configured(): void
    {
        $this->assertTrue($this->deliveryConfigured(
            $this->fullCredentials('smtp.resend.com', 'resend')
        ));
    }

    public function test_missing_password_is_not_configured_for_either_provider(): void
    {
        foreach ([
            ['smtp-relay.brevo.com', 'brevo-login@smtp-brevo.com'],
            ['smtp.resend.com', 'resend'],
        ] as [$host, $username]) {
            $this->assertFalse(
                $this->deliveryConfigured($this->fullCredentials($host, $username, '')),
                "delivery_configured tidak boleh true tanpa password ({$host})."
            );
        }
    }

    public function test_missing_username_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured(
            $this->fullCredentials('smtp-relay.brevo.com', '')
        ));

        $this->assertFalse($this->deliveryConfigured(
            $this->fullCredentials('smtp.resend.com', '')
        ));
    }

    public function test_missing_from_address_is_not_configured(): void
    {
        $env = $this->fullCredentials('smtp-relay.brevo.com', 'brevo-login@smtp-brevo.com');
        $env['MAIL_FROM_ADDRESS'] = '';

        $this->assertFalse($this->deliveryConfigured($env));
    }

    /**
     * `failover` = smtp lalu log: kegagalan SMTP berubah menjadi email yang
     * ditelan log tanpa error ke pengguna. Dilarang dianggap tersedia
     * (round10-plan §1.1).
     */
    public function test_failover_mailer_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured([
            'MAIL_MAILER' => 'failover',
            'MAIL_USERNAME' => 'resend',
            'MAIL_PASSWORD' => 'kunci_uji_tidak_nyata',
            'MAIL_FROM_ADDRESS' => self::FROM,
        ]));
    }

    public function test_log_and_array_mailers_are_not_configured(): void
    {
        foreach (['log', 'array'] as $mailer) {
            $this->assertFalse($this->deliveryConfigured([
                'MAIL_MAILER' => $mailer,
                'MAIL_USERNAME' => 'resend',
                'MAIL_PASSWORD' => 'kunci_uji_tidak_nyata',
                'MAIL_FROM_ADDRESS' => self::FROM,
            ]));
        }
    }

    /**
     * Secret tidak boleh muncul di respons HTTP yang memicu jalur email
     * (forgot-password) maupun di berkas log.
     */
    public function test_mail_password_never_leaks_into_response_or_log(): void
    {
        $secret = 'SMTP_UJI_SECRET_9f3a7c';
        config([
            'mail.default' => 'smtp',
            'mail.delivery_configured' => true,
            'mail.mailers.smtp.host' => 'smtp-relay.brevo.com',
            'mail.mailers.smtp.password' => $secret,
            'mail.mailers.smtp.username' => 'brevo-login@smtp-brevo.com',
            'mail.from.address' => self::FROM,
            'app.url' => 'https://dmi.example.com',
            'auth.resets.url' => 'https://dmi.example.com/reset-password',
            'dmi.forgot_response_floor_ms' => 10,
        ]);
        Mail::fake();
        User::factory()->create(['email' => 'rahasia.uji@example.com']);

        $response = $this->postJson('/api/auth/forgot-password', [
            'email' => 'rahasia.uji@example.com',
        ])->assertOk();

        $this->assertStringNotContainsString($secret, $response->getContent());

        $log = '';
        foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
            $log .= (string) file_get_contents($file);
        }
        $this->assertStringNotContainsString($secret, $log, 'MAIL_PASSWORD bocor ke berkas log.');
    }
}
