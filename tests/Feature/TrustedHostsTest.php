<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S-06: middleware TrustHosts membatasi Host header ke allowlist persis.
 *
 * Catatan: Illuminate\Http\Middleware\TrustHosts sengaja no-op saat
 * environment local/testing (`shouldSpecifyTrustedHosts()`), jadi helper
 * request di test ini menurunkan environment ke "staging" sementara agar
 * middleware yang terdaftar di bootstrap/app.php benar-benar menegakkan
 * allowlist. Setelah request, environment dikembalikan ke "testing".
 */
class TrustedHostsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Rute probe ringan tanpa DB/sesi; getHost() memicu validasi
        // Symfony terhadap trusted hosts yang disetel middleware.
        Route::get('/__audit/trusted-host-probe', static function (Request $request) {
            return response()->json(['host' => $request->getHost()]);
        });
    }

    public function test_default_allowlist_contains_expected_exact_hosts(): void
    {
        $allowed = config('trusted_hosts.allowed');

        $this->assertIsArray($allowed);

        foreach (['localhost', '127.0.0.1', '[::1]', '100.79.26.53', 'stb-print', '192.168.1.19'] as $host) {
            $this->assertContains($host, $allowed, "Host default {$host} harus diizinkan.");
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $this->assertIsString($appHost);
        $this->assertContains(strtolower($appHost), $allowed, 'Host APP_URL harus diizinkan.');
    }

    public function test_allowed_hosts_pass(): void
    {
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $this->assertIsString($appHost);

        $hosts = array_values(array_unique([
            'localhost',
            '127.0.0.1',
            '100.79.26.53',
            'stb-print',
            '192.168.1.19',
            '[::1]',
            strtolower($appHost),
        ]));

        foreach ($hosts as $host) {
            $response = $this->requestWithHost($host);

            $response->assertOk();
            $this->assertSame($host, $response->json('host'), "Host {$host} seharusnya lolos.");
        }
    }

    public function test_host_port_is_ignored_for_allowlist_matching(): void
    {
        $this->requestWithHost('localhost:8000')
            ->assertOk()
            ->assertJsonPath('host', 'localhost');
    }

    public function test_unknown_host_is_rejected_with_400(): void
    {
        $response = $this->requestWithHost('evil.test');

        $this->assertSame(400, $response->getStatusCode(), 'Host asing harus ditolak (400).');
    }

    public function test_subdomain_of_allowed_host_is_not_trusted(): void
    {
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        $this->assertSame(400, $this->requestWithHost('sub.localhost')->getStatusCode());
        $this->assertSame(400, $this->requestWithHost('sub.'.$appHost)->getStatusCode());
    }

    public function test_trusted_hosts_env_adds_exact_host_and_ignores_wildcard(): void
    {
        $state = $this->captureEnv(['TRUSTED_HOSTS']);

        try {
            $this->setEnv('TRUSTED_HOSTS', 'tunnel.example.test, *.evil.test, https://extra.example.test/path');
            $parsed = require config_path('trusted_hosts.php');
        } finally {
            $this->restoreEnv($state);
        }

        $this->assertContains('tunnel.example.test', $parsed['allowed']);
        $this->assertContains('extra.example.test', $parsed['allowed']);
        $this->assertNotContains('*.evil.test', $parsed['allowed']);
        $this->assertNotContains('evil.test', $parsed['allowed']);

        // Terapkan hasil parsing env ke config runtime yang dibaca middleware.
        config(['trusted_hosts.hosts' => $parsed['hosts']]);

        $this->requestWithHost('tunnel.example.test')
            ->assertOk()
            ->assertJsonPath('host', 'tunnel.example.test');

        // Subdomain dan wildcard yang diminta tidak ikut tepercaya.
        $this->assertSame(400, $this->requestWithHost('sub.tunnel.example.test')->getStatusCode());
        $this->assertSame(400, $this->requestWithHost('x.evil.test')->getStatusCode());
    }

    public function test_app_url_host_is_parsed_from_url_with_path(): void
    {
        $state = $this->captureEnv(['APP_URL', 'TRUSTED_HOSTS']);

        try {
            $this->setEnv('APP_URL', 'https://public.example.test/some/path');
            $this->setEnv('TRUSTED_HOSTS', '');
            $parsed = require config_path('trusted_hosts.php');
        } finally {
            $this->restoreEnv($state);
        }

        $this->assertContains('public.example.test', $parsed['allowed']);
        $this->assertNotContains('/some/path', $parsed['allowed']);
        $this->assertNotContains('https://public.example.test/some/path', $parsed['allowed']);
    }

    private function requestWithHost(string $host): TestResponse
    {
        $previousEnv = $this->app['env'];

        try {
            // Paksa TrustHosts aktif: Laravel melewatinya di local/testing.
            $this->app['env'] = 'staging';

            // URL absolut wajib: URI relatif akan diperluas dengan APP_URL
            // sehingga Host header-nya kembali ke host APP_URL.
            return $this->get('http://'.$host.'/__audit/trusted-host-probe');
        } finally {
            $this->app['env'] = $previousEnv;
        }
    }

    /**
     * @param  list<string>  $keys
     * @return array{env: array<string, mixed>, server: array<string, mixed>, getenv: array<string, string|false>}
     */
    private function captureEnv(array $keys): array
    {
        $state = ['env' => [], 'server' => [], 'getenv' => []];

        foreach ($keys as $key) {
            $state['env'][$key] = $_ENV[$key] ?? null;
            $state['server'][$key] = $_SERVER[$key] ?? null;
            $state['getenv'][$key] = getenv($key);
        }

        return $state;
    }

    private function setEnv(string $key, string $value): void
    {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    /**
     * @param  array{env: array<string, mixed>, server: array<string, mixed>, getenv: array<string, string|false>}  $state
     */
    private function restoreEnv(array $state): void
    {
        foreach ($state['env'] as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        foreach ($state['server'] as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        foreach ($state['getenv'] as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key.'='.$value);
            }
        }
    }
}
