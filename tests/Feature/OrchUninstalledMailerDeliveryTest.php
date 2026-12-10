<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * SECURITY-3 / OPFOR84-08 — `mail.delivery_configured` harus false untuk
 * mailer yang paket transport-nya tidak terpasang, walaupun kredensial
 * "lengkap" diisi.
 *
 * Di HEAD 6f98281 config/mail.php:171-214 hanya memverifikasi `smtp` dan
 * (kunci saja) `resend`; sisanya jatuh ke `return true` — termasuk typo
 * administratif `unknown-mailer`. Padahal vendor/aws, paket postmark/
 * mailgun/ses/resend native tidak ada di composer.json (84-08 matriks).
 *
 * Nilai config dihitung dari env saat config dimuat, jadi tes mengevaluasi
 * config/mail.php di proses terpisah (pola OrchSmtpDeliveryConfigTest).
 * OrchSmtpDeliveryConfigTest sudah mengunci smtp/log/array/failover —
 * file ini khusus kelas mailer-tak-terpasang, tanpa duplikasi.
 *
 * Ekspektasi: FAIL di HEAD (true-palsu untuk semua mailer di bawah),
 * PASS pasca-fix (false).
 */
class OrchUninstalledMailerDeliveryTest extends TestCase
{
    use RefreshDatabase;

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
echo json_encode(['delivery' => (bool) $config['delivery_configured']]);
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

    /** Kredensial penuh + From domain non-publik; hanya nama mailer yang berubah. */
    private function envFor(string $mailer): array
    {
        return [
            'MAIL_MAILER' => $mailer,
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => '2525',
            'MAIL_USERNAME' => 'pengirim.uji',
            'MAIL_PASSWORD' => 'kunci_uji_tidak_nyata',
            'MAIL_FROM_ADDRESS' => 'no-reply@dmi.example.com',
            'MAIL_FROM_NAME' => 'Dharma Masagi',
            'RESEND_API_KEY' => 'kunci_uji_tidak_nyata',
            'POSTMARK_TOKEN' => 'kunci_uji_tidak_nyata',
            'MAILGUN_SECRET' => 'kunci_uji_tidak_nyata',
            'AWS_ACCESS_KEY_ID' => 'kunci_uji_tidak_nyata',
            'AWS_SECRET_ACCESS_KEY' => 'kunci_uji_tidak_nyata',
        ];
    }

    public function test_postmark_without_installed_transport_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('postmark')));
    }

    public function test_ses_without_installed_transport_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('ses')));
    }

    public function test_ses_v2_without_installed_transport_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('ses-v2')));
    }

    public function test_mailgun_without_installed_transport_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('mailgun')));
    }

    public function test_resend_native_without_installed_package_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('resend')));
    }

    public function test_roundrobin_without_installed_transports_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('roundrobin')));
    }

    public function test_unknown_mailer_is_not_configured(): void
    {
        $this->assertFalse($this->deliveryConfigured($this->envFor('unknown-mailer')));
    }
}
