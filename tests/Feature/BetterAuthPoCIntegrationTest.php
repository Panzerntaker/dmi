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
 *
 * Cakupan:
 *  - GET /api/better-auth/ping publik 200
 *  - GET /api/better-auth/me tanpa token 401
 *  - token invalid 401
 *  - token sesi hasil sign-up/sign-in better-auth 200
 *  - sign-out -> token yang sama 401 (revoked)
 *  - service auth mati -> 503 (fail closed)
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

    public function test_me_with_bogus_token_returns_401(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            config(['better_auth.base_url' => $baseUrl]);

            $this->withToken('this-is-not-a-valid-better-auth-session-token')
                ->getJson('/api/better-auth/me')
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Unauthenticated.');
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
            $this->assertGreaterThanOrEqual(20, strlen($token));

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

    public function test_service_down_fails_closed_with_503(): void
    {
        // Port 1 tidak ada listener -> ConnectionException -> 503, bukan 200/500.
        config(['better_auth.base_url' => 'http://127.0.0.1:1', 'better_auth.timeout' => 1]);

        $this->withToken('some-token-when-auth-service-is-down')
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

    private function stopAuthService(Process $process, string $dir): void
    {
        $process->stop(3);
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
