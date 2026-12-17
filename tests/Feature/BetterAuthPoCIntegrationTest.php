<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Feature test PoC better-auth (additive, bukan pengganti auth Sanctum).
 *
 * Setiap test yang butuh service better-auth menyalakan instance sendiri di
 * port dinamis + SQLite sementara, lalu mematikannya di finally. Dengan begitu
 * test aman dijalankan paratest -p 4 (tidak berebut port 3011 / DB).
 */
class BetterAuthPoCIntegrationTest extends TestCase
{
    public function test_ping_is_public(): void
    {
        $this->getJson('/api/better-auth/ping')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('service', 'better-auth-poc');
    }

    public function test_me_without_token_returns_401(): void
    {
        $this->getJson('/api/better-auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_me_with_malformed_token_format_returns_401_without_outbound(): void
    {
        config(['better_auth.base_url' => 'http://127.0.0.1:1']);

        $this->withToken('not-a-32-char-token')
            ->getJson('/api/better-auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_me_with_bogus_32_char_token_returns_401(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            config(['better_auth.base_url' => $baseUrl]);

            $this->withToken(str_repeat('a', 32))
                ->getJson('/api/better-auth/me')
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Unauthenticated.');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_malformed_http_request_returns_400_and_service_stays_alive(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $port = (int) parse_url($baseUrl, PHP_URL_PORT);
            $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2);
            $this->assertIsResource($sock, "Tidak bisa konek ke auth-service: {$errstr}");
            fwrite($sock, "GET http://[ HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
            stream_set_timeout($sock, 2);
            $raw = (string) stream_get_contents($sock);
            fclose($sock);
            $this->assertStringContainsString('400 Bad Request', $raw);
            $this->assertStringContainsString('Invalid request target', $raw);

            // Service harus tetap hidup setelah request malformed.
            $health = Http::timeout(2)->get($baseUrl.'/health');
            $this->assertTrue($health->successful());
            $this->assertSame('ok', $health->body());

            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken(str_repeat('a', 32))
                ->getJson('/api/better-auth/me')
                ->assertUnauthorized();
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_placeholder_secret_is_rejected_at_startup(): void
    {
        $authDir = realpath(base_path('auth-service'));
        $this->assertNotFalse($authDir);
        $dir = sys_get_temp_dir().'/dmi-better-auth-secret-'.getmypid().'-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);

        try {
            $env = array_merge(getenv() ?: [], [
                'BETTER_AUTH_SECRET' => 'replace-with-openssl-rand-hex-32',
                'AUTH_DB_PATH' => $dir.'/auth.sqlite',
            ]);
            $migrate = new Process(['node', '--import', 'tsx', 'src/migrate.ts'], $authDir, $env, null, 30);
            $migrate->run();
            $output = $migrate->getOutput().$migrate->getErrorOutput();

            $this->assertFalse($migrate->isSuccessful(), 'Placeholder secret harus ditolak.');
            $this->assertStringContainsString('BETTER_AUTH_SECRET', $output);

            $example = (string) file_get_contents($authDir.'/.env.example');
            $this->assertStringNotContainsString('replace-with-openssl-rand-hex-32', $example);
            $this->assertStringContainsString('BETTER_AUTH_SECRET=', $example);
        } finally {
            $this->removeDir($dir);
        }
    }

    public function test_sign_in_rate_limit_returns_429_after_10_attempts(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'ratelimit-'.Str::lower(Str::random(10)).'@gmail.com';

            $signUp = Http::acceptJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-up/email', [
                    'email' => $email,
                    'password' => 'SandiKuat123!',
                    'name' => 'Rate Limit User',
                ]);
            $this->assertTrue($signUp->successful(), 'sign-up gagal: '.$signUp->body());

            for ($i = 1; $i <= 10; $i++) {
                $res = Http::acceptJson()
                    ->withHeaders(['Origin' => $origin])
                    ->post($baseUrl.'/api/auth/sign-in/email', [
                        'email' => $email,
                        'password' => 'SalahTerus999!',
                    ]);
                $this->assertSame(401, $res->status(), "percobaan ke-{$i} harus 401");
            }

            $limited = Http::acceptJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-in/email', [
                    'email' => $email,
                    'password' => 'SalahTerus999!',
                ]);
            $this->assertSame(429, $limited->status(), 'percobaan ke-11 harus 429');
            $this->assertTrue($limited->hasHeader('X-Retry-After'));
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_body_limit_and_name_email_validation(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $url = $baseUrl.'/api/auth/sign-up/email';
            $password = 'SandiKuat123!';

            $huge = Http::asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($url, [
                    'email' => 'huge@gmail.com',
                    'password' => $password,
                    'name' => str_repeat('x', 1024 * 1024),
                ]);
            $this->assertSame(413, $huge->status(), 'body >64KB harus 413');

            $emptyName = Http::asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($url, ['email' => 'empty@gmail.com', 'password' => $password, 'name' => '']);
            $this->assertSame(400, $emptyName->status(), 'name kosong harus 400');

            $controlName = Http::asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($url, ['email' => 'ctrl@gmail.com', 'password' => $password, 'name' => "A\x00B\nC"]);
            $this->assertSame(400, $controlName->status(), 'name control char harus 400');

            $longEmail = Http::asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($url, [
                    'email' => str_repeat('a', 310).'@gmail.com',
                    'password' => $password,
                    'name' => 'Nama Valid',
                ]);
            $this->assertSame(400, $longEmail->status(), 'email >254 harus 400');

            $normal = Http::asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($url, [
                    'email' => 'normal-'.Str::lower(Str::random(8)).'@gmail.com',
                    'password' => $password,
                    'name' => 'Nama Normal',
                ]);
            $this->assertSame(200, $normal->status(), 'flow normal harus tetap 200');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_session_token_is_not_exposed_in_get_session_or_list_sessions(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'strip-'.Str::lower(Str::random(10)).'@gmail.com';
            $signUp = Http::acceptJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-up/email', [
                    'email' => $email,
                    'password' => 'SandiKuat123!',
                    'name' => 'Strip User',
                ]);
            $this->assertTrue($signUp->successful(), 'sign-up gagal: '.$signUp->body());
            $token = (string) $signUp->json('token');
            $this->assertGreaterThanOrEqual(20, strlen($token));

            $session = Http::acceptJson()->withToken($token)->get($baseUrl.'/api/auth/get-session');
            $this->assertSame(200, $session->status());
            $json = $session->json();
            $this->assertIsArray($json);
            $this->assertArrayNotHasKey('token', $json['session'] ?? []);
            $this->assertStringNotContainsString($token, $session->body());

            $list = Http::acceptJson()->withToken($token)->get($baseUrl.'/api/auth/list-sessions');
            $this->assertSame(404, $list->status(), 'list-sessions harus dinonaktifkan');
            $this->assertStringNotContainsString($token, $list->body());
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_me_with_valid_session_token_returns_200_and_logout_revokes_it(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            config(['better_auth.base_url' => $baseUrl]);

            $email = 'poc-'.Str::lower(Str::random(12)).'@gmail.com';
            $password = 'SandiKuat123!';
            $origin = (string) config('app.url');

            $signUp = Http::acceptJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-up/email', [
                    'email' => $email,
                    'password' => $password,
                    'name' => 'PoC User',
                ]);
            $this->assertTrue($signUp->successful(), 'sign-up gagal: '.$signUp->status().' '.$signUp->body());

            $signIn = Http::acceptJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-in/email', [
                    'email' => $email,
                    'password' => $password,
                ]);
            $this->assertTrue($signIn->successful(), 'sign-in gagal: '.$signIn->status().' '.$signIn->body());

            $token = $signIn->json('token');
            $this->assertIsString($token);
            $this->assertSame(32, strlen($token));

            $this->withToken($token)
                ->getJson('/api/better-auth/me')
                ->assertOk()
                ->assertJsonPath('user.email', $email)
                ->assertJsonPath('auth.provider', 'better-auth')
                ->assertJsonStructure([
                    'user' => ['id', 'email', 'name', 'emailVerified'],
                    'auth' => ['provider', 'sessionId', 'expiresAt'],
                ]);

            $signOut = Http::acceptJson()
                ->withToken($token)
                ->withHeaders(['Origin' => $origin])
                ->withBody('{}', 'application/json')
                ->post($baseUrl.'/api/auth/sign-out');
            $this->assertTrue($signOut->successful(), 'sign-out gagal: '.$signOut->status().' '.$signOut->body());

            $this->withToken($token)
                ->getJson('/api/better-auth/me')
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Unauthenticated.');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_upstream_5xx_redirect_expired_and_mismatch_are_handled(): void
    {
        [$baseUrl, $process, $dir] = $this->startDummyAuthServer();

        try {
            config(['better_auth.base_url' => $baseUrl, 'better_auth.timeout' => 2]);
            $token = str_repeat('c', 32);

            config(['better_auth.session_path' => '/500']);
            $this->withToken($token)->getJson('/api/better-auth/me')->assertStatus(503);

            config(['better_auth.session_path' => '/redirect']);
            $this->withToken($token)->getJson('/api/better-auth/me')->assertStatus(503);

            config(['better_auth.session_path' => '/expired']);
            $this->withToken($token)->getJson('/api/better-auth/me')->assertUnauthorized();

            config(['better_auth.session_path' => '/mismatch']);
            $this->withToken($token)->getJson('/api/better-auth/me')->assertUnauthorized();

            config(['better_auth.session_path' => '/good']);
            $this->withToken($token)
                ->getJson('/api/better-auth/me')
                ->assertOk()
                ->assertJsonPath('user.email', 'dummy@example.test');
        } finally {
            $this->stopDummyServer($process, $dir);
        }
    }

    public function test_short_timeout_returns_503(): void
    {
        [$baseUrl, $process, $dir] = $this->startDummyAuthServer();

        try {
            config([
                'better_auth.base_url' => $baseUrl,
                'better_auth.session_path' => '/slow',
                'better_auth.timeout' => 1,
            ]);

            $started = microtime(true);
            $this->withToken(str_repeat('d', 32))
                ->getJson('/api/better-auth/me')
                ->assertStatus(503);
            $elapsed = microtime(true) - $started;
            $this->assertLessThan(3.0, $elapsed, 'timeout pendek harus memutus sekitar 1 detik');
        } finally {
            $this->stopDummyServer($process, $dir);
        }
    }

    public function test_me_route_throttle_returns_429(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/api/better-auth/me')->assertUnauthorized();
        }
        $this->getJson('/api/better-auth/me')->assertStatus(429);
    }

    public function test_ping_route_throttle_returns_429(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/better-auth/ping')->assertOk();
        }
        $this->getJson('/api/better-auth/ping')->assertStatus(429);
    }

    public function test_service_down_fails_closed_with_503(): void
    {
        config(['better_auth.base_url' => 'http://127.0.0.1:1', 'better_auth.timeout' => 1]);

        $this->withToken(str_repeat('b', 32))
            ->getJson('/api/better-auth/me')
            ->assertStatus(503)
            ->assertJsonPath('message', 'Authentication service unavailable.');
    }

    /**
     * @return array{0: string, 1: Process, 2: string}
     */
    private function startAuthService(): array
    {
        $authDir = realpath(base_path('auth-service'));
        $this->assertNotFalse($authDir, 'Folder auth-service tidak ditemukan.');

        $port = $this->freePort();
        $dir = sys_get_temp_dir().'/dmi-better-auth-'.getmypid().'-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $dbPath = $dir.'/auth.sqlite';

        $env = array_merge(getenv() ?: [], [
            'PORT' => (string) $port,
            'BETTER_AUTH_URL' => 'http://127.0.0.1:'.$port,
            'LARAVEL_APP_URL' => (string) config('app.url'),
            'BETTER_AUTH_SECRET' => bin2hex(random_bytes(32)),
            'AUTH_DB_PATH' => $dbPath,
        ]);

        $migrate = new Process(['node', '--import', 'tsx', 'src/migrate.ts'], $authDir, $env, null, 60);
        $migrate->run();
        if (! $migrate->isSuccessful()) {
            $this->removeDir($dir);
            $this->fail("Migrasi better-auth gagal:\n".$migrate->getOutput()."\n".$migrate->getErrorOutput());
        }

        $process = new Process(['node', '--import', 'tsx', 'src/server.ts'], $authDir, $env, null, null);
        $process->start();

        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            if ($this->portOpen($port)) {
                return ['http://127.0.0.1:'.$port, $process, $dir];
            }
            if (! $process->isRunning()) {
                $this->removeDir($dir);
                $this->fail(
                    "Service better-auth berhenti saat start:\n".$process->getOutput()."\n".$process->getErrorOutput()
                );
            }
            usleep(200_000);
        }

        $process->stop(2);
        $this->removeDir($dir);
        $this->fail("Service better-auth tidak listen di port {$port} dalam 20 detik.");
    }

    /**
     * @return array{0: string, 1: Process, 2: string}
     */
    private function startDummyAuthServer(): array
    {
        $port = $this->freePort();
        $dir = sys_get_temp_dir().'/dmi-better-auth-dummy-'.getmypid().'-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $router = $dir.'/router.php';
        file_put_contents($router, <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/500') {
    http_response_code(500);
    echo json_encode(['message' => 'internal']);
    return;
}
if ($path === '/redirect') {
    header('Location: http://127.0.0.1:1/elsewhere', true, 302);
    return;
}
if ($path === '/slow') {
    usleep(3_000_000);
    echo json_encode(['message' => 'slow']);
    return;
}
if ($path === '/expired') {
    echo json_encode(['user' => ['id' => 'u1', 'email' => 'dummy@example.test'], 'session' => ['id' => 's1', 'userId' => 'u1', 'expiresAt' => '2000-01-01T00:00:00Z']]);
    return;
}
if ($path === '/mismatch') {
    echo json_encode(['user' => ['id' => 'u1', 'email' => 'dummy@example.test'], 'session' => ['id' => 's1', 'userId' => 'u2', 'expiresAt' => '2099-01-01T00:00:00Z']]);
    return;
}
if ($path === '/good') {
    echo json_encode(['user' => ['id' => 'u1', 'email' => 'dummy@example.test', 'name' => 'Good', 'emailVerified' => true, 'createdAt' => '2026-01-01T00:00:00Z'], 'session' => ['id' => 's1', 'userId' => 'u1', 'expiresAt' => '2099-01-01T00:00:00Z']]);
    return;
}
http_response_code(404);
echo json_encode(['message' => 'not found']);
PHP);

        $process = new Process(['php', '-S', '127.0.0.1:'.$port, $router], $dir, null, null, null);
        $process->start();

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if ($this->portOpen($port)) {
                return ['http://127.0.0.1:'.$port, $process, $dir];
            }
            if (! $process->isRunning()) {
                $this->removeDir($dir);
                $this->fail('Dummy auth server berhenti saat start.');
            }
            usleep(100_000);
        }

        $process->stop(2);
        $this->removeDir($dir);
        $this->fail("Dummy auth server tidak listen di port {$port}.");
    }

    private function stopAuthService(Process $process, string $dir): void
    {
        $process->stop(3);
        $this->removeDir($dir);
    }

    private function stopDummyServer(Process $process, string $dir): void
    {
        $process->stop(2);
        $this->removeDir($dir);
    }

    private function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($sock, "Gagal cari port kosong: {$errstr}");

        $name = stream_socket_get_name($sock, false);
        fclose($sock);

        $port = (int) substr((string) strrchr((string) $name, ':'), 1);
        $this->assertGreaterThan(0, $port);

        return $port;
    }

    private function portOpen(int $port): bool
    {
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
        if (is_resource($sock)) {
            fclose($sock);

            return true;
        }

        return false;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach ((array) glob($dir.'/*') as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }
}
