<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class WebTrafficLoggingTest extends TestCase
{
    use RefreshDatabase;

    private string $tempLogFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();

        $this->tempLogFile = storage_path('logs/test-web-traffic.log');
        File::delete($this->tempLogFile);

        config([
            'logging.channels.web_traffic_test' => [
                'driver' => 'single',
                'path' => $this->tempLogFile,
                'level' => 'info',
                'replace_placeholders' => false,
            ],
            'logging.web_traffic.channel' => 'web_traffic_test',
        ]);
        Log::forgetChannel('web_traffic_test');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('web_traffic_test');
        File::delete($this->tempLogFile);
        parent::tearDown();
    }

    public function test_web_traffic_logging_is_disabled_by_default(): void
    {
        $this->assertFalse((bool) config('logging.web_traffic.enabled'));

        $this->get('/')->assertOk();

        $this->assertFileDoesNotExist($this->tempLogFile);
    }

    public function test_web_traffic_logging_records_ip_headers_route_and_redacts_secrets(): void
    {
        config(['logging.web_traffic.enabled' => true]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->withHeaders([
                'CF-Connecting-IP' => '203.0.113.99',
                'X-Forwarded-For' => '203.0.113.99, 127.0.0.1',
                'User-Agent' => "StressBot/1.0\r\nInjected",
            ])
            ->get('/verifikasi?cert=DMI-001&token=rahasia123');

        $response->assertOk();
        $this->assertStringContainsString("script-src 'self' 'nonce-", (string) $response->headers->get('Content-Security-Policy'));

        $this->assertFileExists($this->tempLogFile);
        $contents = File::get($this->tempLogFile);

        $this->assertStringContainsString('200 GET /verifikasi?cert=DMI-001&token=%5Bredacted%5D', $contents);
        $this->assertStringContainsString('ip=198.51.100.42', $contents);
        $this->assertStringContainsString('remote=198.51.100.42', $contents);
        $this->assertStringContainsString('cf=203.0.113.99', $contents);
        $this->assertStringContainsString('route=verifikasi', $contents);
        $this->assertStringNotContainsString('rahasia123', $contents);
        $this->assertStringNotContainsString("\r\nInjected", $contents);
    }

    public function test_web_traffic_logging_redacts_reset_token_from_path(): void
    {
        config(['logging.web_traffic.enabled' => true]);

        // Token reset sah berada di PATH (/reset-password/{token}); log
        // tidak boleh merekam token tersebut secara plaintext.
        $this->get('/reset-password/PLAINTOKEN123')
            ->assertOk()
            ->assertViewHas('token', 'PLAINTOKEN123');

        $contents = File::get($this->tempLogFile);
        $this->assertStringContainsString('/reset-password/[redacted]', $contents);
        $this->assertStringNotContainsString('PLAINTOKEN123', $contents);
    }

    public function test_web_traffic_logging_captures_rate_limit_429_hits(): void
    {
        config(['logging.web_traffic.enabled' => true]);

        for ($i = 0; $i < 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
                ->get('/verifikasi')
                ->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->get('/verifikasi')
            ->assertStatus(429);

        $contents = File::get($this->tempLogFile);
        $this->assertStringContainsString('.WARNING: 429 GET /verifikasi', $contents);
        $this->assertStringContainsString('ip=203.0.113.77', $contents);
        $this->assertStringContainsString('retry_after=', $contents);
    }
}
