<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Feature test PoC better-auth (additive, bukan pengganti auth Sanctum).
 *
 * Satu container MariaDB sementara dinyalakan per proses test (Docker,
 * image mariadb:10.11) lalu dihapus setelah class selesai. Setiap test
 * menyalakan service better-auth sendiri di port dinamis dan mematikannya di
 * finally. Dengan begitu test aman dijalankan paratest -p 4 (tidak berebut
 * port 3011 / DB). Bila Docker/MariaDB tidak tersedia, test gagal dengan
 * pesan jelas. Untuk memakai server MariaDB yang sudah ada:
 * BETTER_AUTH_TEST_USE_EXISTING_DB=1 + AUTH_DB_HOST/PORT/NAME/USER/PASSWORD.
 */
class BetterAuthPoCIntegrationTest extends TestCase
{
    private static ?string $mariadbContainer = null;

    /** @var array<string, string> */
    private static array $mariadbEnv = [];

    private static bool $shutdownRegistered = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::ensureMariadb();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopMariadb();
        parent::tearDownAfterClass();
    }

    /**
     * I-01: rute PoC dimatikan secara default; integration test ini menguji
     * perilaku saat rute sengaja diaktifkan.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['better_auth.routes_enabled' => true]);
    }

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
            $env = array_merge(getenv() ?: [], self::$mariadbEnv, [
                'BETTER_AUTH_SECRET' => 'replace-with-openssl-rand-hex-32',
                'AUTH_OUTBOX_PATH' => $dir.'/outbox.jsonl',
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

    public function test_low_entropy_secret_is_rejected_at_startup(): void
    {
        $authDir = realpath(base_path('auth-service'));
        $this->assertNotFalse($authDir);

        $weakSecrets = [
            '0123456789abcdef0123456789abcdef', // 32 char: terlalu pendek
            '0123456789abcdef0123456789abcdef0123456789ab', // 44 char tetapi pola berulang/rangkaian
            str_repeat('0123456789abcdef', 4), // 64 char tetapi periodik/rangkaian
            str_repeat('a1b2c3d4e5f6', 3).'a1b2c3d4e5f', // 43 char, awalan blok berulang
            str_repeat('a', 64), // karakter berulang
            'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789+/', // rangkaian alfabet
        ];

        foreach ($weakSecrets as $index => $weakSecret) {
            $dir = sys_get_temp_dir().'/dmi-better-auth-weak-secret-'.getmypid().'-'.$index.'-'.bin2hex(random_bytes(4));
            mkdir($dir, 0700, true);

            try {
                $env = array_merge(getenv() ?: [], self::$mariadbEnv, [
                    'BETTER_AUTH_SECRET' => $weakSecret,
                    'AUTH_OUTBOX_PATH' => $dir.'/outbox.jsonl',
                ]);
                $migrate = new Process(['node', '--import', 'tsx', 'src/migrate.ts'], $authDir, $env, null, 30);
                $migrate->run();
                $output = $migrate->getOutput().$migrate->getErrorOutput();

                $this->assertFalse($migrate->isSuccessful(), 'Secret lemah harus ditolak: '.$weakSecret);
                $this->assertStringContainsString('BETTER_AUTH_SECRET', $output);
            } finally {
                $this->removeDir($dir);
            }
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
            $email = 'strip-'.Str::lower(Str::random(10)).'@gmail.com';
            $token = $this->createVerifiedUser($baseUrl, $dir, $email, 'SandiKuat123!', 'Strip User');
            $this->assertSame(32, strlen($token));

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
            $token = $this->createVerifiedUser($baseUrl, $dir, $email, $password, 'PoC User');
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
        $limited = $this->getJson('/api/better-auth/me')->assertStatus(429);
        $this->assertSame('Terlalu banyak permintaan. Coba lagi nanti.', $limited->json('message'));
        $this->assertStringNotContainsString('ThrottleRequestsException', (string) $limited->getContent());
        $this->assertStringNotContainsString('/vendor/', (string) $limited->getContent());
    }

    public function test_ping_route_throttle_returns_429(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/better-auth/ping')->assertOk();
        }
        $limited = $this->getJson('/api/better-auth/ping')->assertStatus(429);
        $this->assertSame('Terlalu banyak permintaan. Coba lagi nanti.', $limited->json('message'));
        $this->assertStringNotContainsString('ThrottleRequestsException', (string) $limited->getContent());
        $this->assertStringNotContainsString('/vendor/', (string) $limited->getContent());
    }

    public function test_service_down_fails_closed_with_503(): void
    {
        config(['better_auth.base_url' => 'http://127.0.0.1:1', 'better_auth.timeout' => 1]);

        $this->withToken(str_repeat('b', 32))
            ->getJson('/api/better-auth/me')
            ->assertStatus(503)
            ->assertJsonPath('message', 'Authentication service unavailable.');
    }

    public function test_sign_up_response_is_uniform_for_new_and_existing_email(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'enum-'.Str::lower(Str::random(10)).'@gmail.com';
            $password = 'SandiKuat123!';

            $first = $this->signUpViaService($baseUrl, $email, $password, 'Enum User');
            $this->assertSame(200, $first->status(), $first->body());
            $this->assertNull($first->json('token'), 'sign-up tidak boleh auto-sign-in');
            $this->assertSame($email, $first->json('user.email'));
            $this->assertFalse($first->json('user.emailVerified'));

            // Email terdaftar (case-insensitive) harus mendapat respons 200
            // yang bentuknya sama, bukan 422 "User already exists".
            $duplicate = $this->signUpViaService($baseUrl, strtoupper($email), $password, 'Enum User');
            $this->assertSame(200, $duplicate->status(), $duplicate->body());
            $this->assertNull($duplicate->json('token'));
            $this->assertSame($email, $duplicate->json('user.email'));
            $this->assertStringNotContainsString('USER_ALREADY_EXISTS', $duplicate->body());
            $this->assertStringNotContainsString('already exists', strtolower($duplicate->body()));

            $firstKeys = array_keys($first->json('user'));
            $duplicateKeys = array_keys($duplicate->json('user'));
            sort($firstKeys);
            sort($duplicateKeys);
            $this->assertSame($firstKeys, $duplicateKeys, 'bentuk user harus identik');

            $entries = $this->outboxEntries($dir);
            $verifications = array_values(array_filter(
                $entries,
                fn (array $entry): bool => ($entry['type'] ?? null) === 'verification'
                    && ($entry['email'] ?? null) === $email
            ));
            $this->assertCount(1, $verifications, 'email baru harus mendapat link verifikasi');

            $notices = array_values(array_filter(
                $entries,
                fn (array $entry): bool => ($entry['type'] ?? null) === 'existing-user-sign-up'
                    && ($entry['email'] ?? null) === $email
            ));
            $this->assertCount(1, $notices, 'email terdaftar harus dapat notifikasi lokal');

            foreach ($entries as $entry) {
                $this->assertArrayNotHasKey('password', $entry);
            }
            $this->assertStringNotContainsString($password, (string) file_get_contents($dir.'/outbox.jsonl'));
            $this->assertSame($email, $notices[0]['email']);
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_sign_up_requires_email_verification_and_outbox_token_unlocks_sign_in(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $email = 'verify-'.Str::lower(Str::random(10)).'@gmail.com';
            $password = 'SandiKuat123!';
            $origin = (string) config('app.url');

            $signUp = $this->signUpViaService($baseUrl, $email, $password, 'Verify User');
            $this->assertSame(200, $signUp->status(), $signUp->body());
            $this->assertNull($signUp->json('token'), 'sign-up tidak boleh langsung memberi sesi');
            $this->assertFalse($signUp->json('user.emailVerified'));

            $blocked = $this->signInViaService($baseUrl, $email, $password);
            $this->assertSame(403, $blocked->status(), $blocked->body());
            $this->assertSame('EMAIL_NOT_VERIFIED', $blocked->json('code'));

            $entry = $this->readOutboxEntry($dir, 'verification', $email);
            $this->assertIsString($entry['token'] ?? null);
            $this->assertStringContainsString('token=', (string) ($entry['url'] ?? ''));
            $this->assertStringContainsString('/verify-email', (string) ($entry['url'] ?? ''));

            $verify = Http::get($baseUrl.'/api/auth/verify-email', ['token' => $entry['token']]);
            $this->assertSame(200, $verify->status(), $verify->body());

            $signIn = $this->signInViaService($baseUrl, $email, $password);
            $this->assertSame(200, $signIn->status(), $signIn->body());
            $token = (string) $signIn->json('token');
            $this->assertSame(32, strlen($token));

            // BETTER_AUTH_URL http -> cookie tidak boleh Secure/Secure-prefix.
            $cookie = (string) $signIn->header('Set-Cookie');
            $this->assertNotSame('', $cookie, 'sign-in harus mengeset cookie sesi');
            $this->assertDoesNotMatchRegularExpression('/;\s*Secure(?:;|$)/i', $cookie);

            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken($token)
                ->getJson('/api/better-auth/me')
                ->assertOk()
                ->assertJsonPath('user.email', $email)
                ->assertJsonPath('user.emailVerified', true);

            // SEC-12: outbox dan folder hanya untuk user proses.
            $this->assertSame(0600, fileperms($dir.'/outbox.jsonl') & 0777);
            $this->assertSame(0700, fileperms($dir) & 0777);

            $this->assertNotSame('', $origin);
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_weak_and_common_passwords_are_rejected(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $cases = [
                ['password' => 'short1!', 'code' => 'PASSWORD_TOO_SHORT'],
                ['password' => '123456789012', 'code' => 'WEAK_PASSWORD'],
                ['password' => 'abcdefghijkl', 'code' => 'WEAK_PASSWORD'],
                ['password' => 'Password123!', 'code' => 'WEAK_PASSWORD'],
                ['password' => 'P@ssw0rd1234', 'code' => 'WEAK_PASSWORD'],
                ['password' => 'Passw0rd123!', 'code' => 'WEAK_PASSWORD'],
                ['password' => 'Passwordpasswordpassword', 'code' => 'WEAK_PASSWORD'],
                ['password' => "Xyzkvqpmln12\u{0085}", 'code' => 'WEAK_PASSWORD'],
                ['password' => "Xyzkvqpmln12\u{202E}", 'code' => 'WEAK_PASSWORD'],
            ];

            foreach ($cases as $i => $case) {
                $email = 'weak-'.$i.'-'.Str::lower(Str::random(8)).'@gmail.com';
                $response = $this->signUpViaService($baseUrl, $email, $case['password'], 'Weak User');
                $this->assertSame(400, $response->status(), 'password '.$case['password'].' harus ditolak: '.$response->body());
                $this->assertSame($case['code'], $response->json('code'), $response->body());
            }

            $email = 'strong-'.Str::lower(Str::random(8)).'@gmail.com';
            $strong = $this->signUpViaService($baseUrl, $email, 'SandiKuat123!', 'Strong User');
            $this->assertSame(200, $strong->status(), $strong->body());
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_change_password_keeps_current_session_and_revokes_other_sessions(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'chg-'.Str::lower(Str::random(10)).'@gmail.com';
            $oldPassword = 'SandiKuat123!';
            $newPassword = 'SandiBaru456!';

            $t1 = $this->createVerifiedUser($baseUrl, $dir, $email, $oldPassword, 'Change User');
            $t2Response = $this->signInViaService($baseUrl, $email, $oldPassword);
            $this->assertSame(200, $t2Response->status(), $t2Response->body());
            $t2 = (string) $t2Response->json('token');
            $this->assertSame(32, strlen($t2));

            // Kebijakan password yang sama juga berlaku di change-password.
            $weak = Http::acceptJson()
                ->asJson()
                ->withToken($t1)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/change-password', [
                    'currentPassword' => $oldPassword,
                    'newPassword' => '123456789012',
                ]);
            $this->assertSame(400, $weak->status(), $weak->body());
            $this->assertSame('WEAK_PASSWORD', $weak->json('code'));

            $change = Http::acceptJson()
                ->asJson()
                ->withToken($t1)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/change-password', [
                    'currentPassword' => $oldPassword,
                    'newPassword' => $newPassword,
                ]);
            $this->assertSame(200, $change->status(), $change->body());

            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken($t1)->getJson('/api/better-auth/me')->assertOk();
            $this->withToken($t2)->getJson('/api/better-auth/me')->assertUnauthorized();

            $oldSignIn = $this->signInViaService($baseUrl, $email, $oldPassword);
            $this->assertSame(401, $oldSignIn->status(), 'password lama harus ditolak');
            $newSignIn = $this->signInViaService($baseUrl, $email, $newPassword);
            $this->assertSame(200, $newSignIn->status(), 'password baru harus diterima');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_update_user_and_sign_up_image_are_validated(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'profile-'.Str::lower(Str::random(10)).'@gmail.com';
            $token = $this->createVerifiedUser($baseUrl, $dir, $email, 'SandiKuat123!', 'Profile User');

            $update = fn (array $payload) => Http::acceptJson()
                ->asJson()
                ->withToken($token)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/update-user', $payload);

            $this->assertSame(400, $update(['name' => str_repeat('Y', 50000)])->status(), 'name 50 KB harus 400');
            $this->assertSame(400, $update(['name' => "A\x00B"])->status(), 'name NUL harus 400');
            $this->assertSame(400, $update(['name' => "\u{200B}\u{200B}"])->status(), 'name zero-width harus 400');
            $this->assertSame(400, $update(['name' => "Ali\u{200B}ce"])->status(), 'name zero-width tersisip harus 400');
            $this->assertSame(400, $update(['name' => "Ali\u{0085}ce"])->status(), 'name C1 control harus 400');
            $this->assertSame(400, $update(['name' => "Ali\u{2028}ce"])->status(), 'name line separator harus 400');
            $this->assertSame(400, $update(['name' => "\u{FE0F}"])->status(), 'name hanya variation selector harus 400');
            $this->assertSame(400, $update(['name' => ['a']])->status(), 'name array harus 400 bukan 500');
            $this->assertSame(400, $update(['name' => '<script>alert(1)</script>'])->status(), 'name HTML harus 400');
            $this->assertSame(400, $update(['image' => str_repeat('A', 60000)])->status(), 'image 60 KB harus 400');
            $this->assertSame(400, $update(['image' => 'javascript:alert(1)'])->status(), 'image javascript: harus 400');
            $this->assertSame(400, $update(['image' => 'http://169.254.169.254/latest/meta-data/'])->status(), 'image HTTP metadata harus 400');
            $this->assertSame(400, $update(['image' => 'https://169.254.169.254/latest/meta-data/'])->status(), 'image HTTPS IP metadata harus 400');
            $this->assertSame(400, $update(['image' => 'https://localhost/a.png'])->status(), 'image localhost harus 400');

            $ok = $update(['name' => 'Nama Baru', 'image' => 'https://example.com/a.png']);
            $this->assertSame(200, $ok->status(), $ok->body());
            $session = Http::acceptJson()->withToken($token)->get($baseUrl.'/api/auth/get-session');
            $this->assertSame('Nama Baru', $session->json('user.name'));

            $signUp = fn (string $email, mixed $image) => Http::acceptJson()
                ->asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-up/email', [
                    'email' => $email,
                    'password' => 'SandiKuat123!',
                    'name' => 'Nama Uji',
                    'image' => $image,
                ]);

            $this->assertSame(400, $signUp('img-'.Str::lower(Str::random(8)).'@gmail.com', str_repeat('A', 60000))->status());
            $this->assertSame(400, $signUp('img-'.Str::lower(Str::random(8)).'@gmail.com', 'javascript:alert(1)')->status());
            $this->assertSame(400, $signUp('img-'.Str::lower(Str::random(8)).'@gmail.com', 'http://169.254.169.254/latest/meta-data/')->status());
            $this->assertSame(200, $signUp('img-'.Str::lower(Str::random(8)).'@gmail.com', 'https://example.com/b.png')->status());

            $badName = Http::acceptJson()
                ->asJson()
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/sign-up/email', [
                    'email' => 'xss-'.Str::lower(Str::random(8)).'@gmail.com',
                    'password' => 'SandiKuat123!',
                    'name' => '<img src=x onerror=alert(1)>',
                ]);
            $this->assertSame(400, $badName->status(), 'name HTML saat sign-up harus 400');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_form_urlencoded_signup_and_trace_are_rejected(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'poly-'.Str::lower(Str::random(10)).'@gmail.com';
            $polyglot = json_encode([
                'email' => 'valid.sender@example.com',
                'name' => 'Valid Name',
                'x' => '&email='.$email.'&name=<script>alert(1)</script>&image=javascript:alert(1)&password=SandiKuat123!&z=1',
            ], JSON_UNESCAPED_SLASHES);

            // QA-14: JSON valid yang dikirim sebagai form-urlencoded tidak boleh
            // divalidasi sebagai JSON lalu diparse sebagai form oleh better-auth.
            $form = Http::withHeaders(['Origin' => $origin, 'Accept' => 'application/json'])
                ->withBody((string) $polyglot, 'application/x-www-form-urlencoded')
                ->post($baseUrl.'/api/auth/sign-up/email');
            $this->assertSame(415, $form->status(), $form->body());
            $this->assertSame('UNSUPPORTED_MEDIA_TYPE', $form->json('code'));

            $normalForm = Http::withHeaders(['Origin' => $origin, 'Accept' => 'application/json'])
                ->withBody('email=form@example.com&name=Good&password=SandiKuat123%21', 'application/x-www-form-urlencoded')
                ->post($baseUrl.'/api/auth/sign-in/email');
            $this->assertSame(415, $normalForm->status(), $normalForm->body());

            // JSON normal tetap diterima dan membuat user.
            $ok = $this->signUpViaService($baseUrl, $email, 'SandiKuat123!', 'Nama Uji');
            $this->assertSame(200, $ok->status(), $ok->body());

            // QA-15: TRACE tidak boleh menjadi 500 (atau 200 di /health).
            $port = (int) parse_url($baseUrl, PHP_URL_PORT);
            foreach (['/api/auth/get-session', '/health'] as $path) {
                $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2);
                $this->assertIsResource($sock, "Tidak bisa konek ke auth-service: {$errstr}");
                fwrite($sock, "TRACE {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
                stream_set_timeout($sock, 2);
                $raw = (string) stream_get_contents($sock);
                fclose($sock);
                $this->assertStringContainsString('405', $raw, "TRACE {$path} harus 405: {$raw}");
            }
            $this->assertSame(200, Http::timeout(2)->get($baseUrl.'/health')->status());
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_failed_change_password_does_not_revoke_other_sessions(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'chgfail-'.Str::lower(Str::random(10)).'@gmail.com';
            $password = 'SandiKuat123!';
            $t1 = $this->createVerifiedUser($baseUrl, $dir, $email, $password, 'Change Fail User');
            $signIn = $this->signInViaService($baseUrl, $email, $password);
            $this->assertSame(200, $signIn->status(), $signIn->body());
            $t2 = (string) $signIn->json('token');

            $bad = Http::acceptJson()
                ->asJson()
                ->withToken($t1)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/change-password', [
                    'currentPassword' => 'WrongPass999!',
                    'newPassword' => 'SandiBaru456!',
                ]);
            $this->assertSame(400, $bad->status(), $bad->body());
            $this->assertSame('INVALID_PASSWORD', $bad->json('code'));

            // Password gagal diganti: kedua sesi harus tetap hidup.
            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken($t1)->getJson('/api/better-auth/me')->assertOk();
            $this->withToken($t2)->getJson('/api/better-auth/me')->assertOk();

            $good = Http::acceptJson()
                ->asJson()
                ->withToken($t1)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/change-password', [
                    'currentPassword' => $password,
                    'newPassword' => 'SandiBaru456!',
                ]);
            $this->assertSame(200, $good->status(), $good->body());
            $this->withToken($t1)->getJson('/api/better-auth/me')->assertOk();
            $this->withToken($t2)->getJson('/api/better-auth/me')->assertUnauthorized();
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_revoke_session_rejects_cross_user_or_unknown_token(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $password = 'SandiKuat123!';

            $emailA = 'revoke-a-'.Str::lower(Str::random(8)).'@gmail.com';
            $t1a = $this->createVerifiedUser($baseUrl, $dir, $emailA, $password, 'User A');
            $t1bResponse = $this->signInViaService($baseUrl, $emailA, $password);
            $this->assertSame(200, $t1bResponse->status(), $t1bResponse->body());
            $t1b = (string) $t1bResponse->json('token');

            $emailB = 'revoke-b-'.Str::lower(Str::random(8)).'@gmail.com';
            $t2 = $this->createVerifiedUser($baseUrl, $dir, $emailB, $password, 'User B');

            // Sesi milik sendiri (bukan sesi saat ini) tetap bisa dicabut.
            $own = Http::acceptJson()
                ->asJson()
                ->withToken($t1a)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/revoke-session', ['token' => $t1b]);
            $this->assertSame(200, $own->status(), $own->body());
            $this->assertTrue($own->json('status'));

            // Token user lain dan token tidak ada tidak boleh dibalas sukses.
            $cross = Http::acceptJson()
                ->asJson()
                ->withToken($t1a)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/revoke-session', ['token' => $t2]);
            $this->assertSame(404, $cross->status(), $cross->body());
            $this->assertSame('SESSION_NOT_FOUND', $cross->json('code'));

            $missing = Http::acceptJson()
                ->asJson()
                ->withToken($t1a)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/revoke-session', ['token' => str_repeat('z', 32)]);
            $this->assertSame(404, $missing->status(), $missing->body());

            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken($t1a)->getJson('/api/better-auth/me')->assertOk();
            $this->withToken($t1b)->getJson('/api/better-auth/me')->assertUnauthorized();
            $this->withToken($t2)->getJson('/api/better-auth/me')->assertOk();
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_auth_service_cors_preflight_allows_trusted_origin_only(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $preflight = Http::withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'content-type, authorization',
            ])->send('OPTIONS', $baseUrl.'/api/auth/sign-in/email');

            $this->assertSame(204, $preflight->status(), $preflight->body());
            $this->assertSame($origin, $preflight->header('Access-Control-Allow-Origin'));
            $this->assertSame('true', $preflight->header('Access-Control-Allow-Credentials'));
            $this->assertStringContainsString('POST', (string) $preflight->header('Access-Control-Allow-Methods'));
            $this->assertStringContainsString('Authorization', (string) $preflight->header('Access-Control-Allow-Headers'));

            $actual = Http::withHeaders(['Origin' => $origin])
                ->get($baseUrl.'/api/auth/get-session');
            $this->assertSame($origin, $actual->header('Access-Control-Allow-Origin'));
            $this->assertSame('true', $actual->header('Access-Control-Allow-Credentials'));

            $untrusted = Http::withHeaders([
                'Origin' => 'https://evil.example',
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'content-type',
            ])->send('OPTIONS', $baseUrl.'/api/auth/sign-in/email');
            $this->assertSame(403, $untrusted->status(), $untrusted->body());
            $this->assertFalse($untrusted->hasHeader('Access-Control-Allow-Origin'));
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_laravel_cors_preflight_for_better_auth_route(): void
    {
        $appOrigin = parse_url((string) config('app.url'));
        $this->assertIsArray($appOrigin);
        $appOriginString = $appOrigin['scheme'].'://'.$appOrigin['host']
            .(isset($appOrigin['port']) ? ':'.$appOrigin['port'] : '');
        $this->assertContains($appOriginString, config('cors.allowed_origins'));

        $origin = 'https://spa.example.test';
        config(['cors.allowed_origins' => [$appOriginString, $origin]]);

        $preflight = $this->call('OPTIONS', '/api/better-auth/me', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type',
        ]);
        $this->assertSame(204, $preflight->getStatusCode(), (string) $preflight->getContent());
        $this->assertSame($origin, $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('GET', (string) $preflight->headers->get('Access-Control-Allow-Methods'));
        $this->assertStringContainsString('authorization', strtolower((string) $preflight->headers->get('Access-Control-Allow-Headers')));

        $untrusted = $this->call('OPTIONS', '/api/better-auth/me', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ]);
        $this->assertFalse($untrusted->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_spoofed_forwarded_for_does_not_bypass_sign_in_rate_limit(): void
    {
        // Header proxy dikonfigurasi, tetapi TCP peer klien uji (loopback)
        // BUKAN proxy tepercaya: header harus diabaikan.
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'BETTER_AUTH_IP_HEADERS' => 'x-forwarded-for',
            'BETTER_AUTH_TRUSTED_PROXIES' => '10.0.0.1',
        ]);

        try {
            $origin = (string) config('app.url');

            // Klien tidak boleh memilih bucket IP: server menimpa header
            // internal x-dmi-socket-ip dari socket, dan X-Forwarded-For tidak
            // dipercaya tanpa proxy. Semua percobaan jatuh ke bucket yang sama,
            // jadi percobaan ke-11 tetap 429 meskipun header IP diganti-ganti.
            for ($i = 1; $i <= 10; $i++) {
                $res = Http::acceptJson()
                    ->withHeaders([
                        'Origin' => $origin,
                        'X-Forwarded-For' => '203.0.113.'.$i,
                        'x-dmi-socket-ip' => '198.51.100.'.$i,
                    ])
                    ->post($baseUrl.'/api/auth/sign-in/email', [
                        'email' => 'not-registered@example.com',
                        'password' => 'SalahTerus999!',
                    ]);
                $this->assertSame(401, $res->status(), "percobaan ke-{$i} harus 401");
            }

            $limited = Http::acceptJson()
                ->withHeaders([
                    'Origin' => $origin,
                    'X-Forwarded-For' => '203.0.113.200',
                    'x-dmi-socket-ip' => '198.51.100.200',
                ])
                ->post($baseUrl.'/api/auth/sign-in/email', [
                    'email' => 'not-registered@example.com',
                    'password' => 'SalahTerus999!',
                ]);
            $this->assertSame(429, $limited->status(), 'header IP palsu tidak boleh mem-bypass throttle');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_get_session_proxy_client_is_rate_limited_not_exempt(): void
    {
        // Proxy tepercaya (loopback) + header IP -> klien eksternal ter-resolve
        // sebagai 203.0.113.5; exemption introspeksi Laravel tidak boleh berlaku.
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'BETTER_AUTH_IP_HEADERS' => 'x-forwarded-for',
            'BETTER_AUTH_TRUSTED_PROXIES' => '127.0.0.1,::1',
        ]);

        try {
            $bogus = str_repeat('b', 32);
            $statuses = [];
            for ($i = 0; $i < 61; $i++) {
                $response = Http::acceptJson()
                    ->withToken($bogus)
                    ->withHeaders(['X-Forwarded-For' => '203.0.113.5'])
                    ->get($baseUrl.'/api/auth/get-session');
                $statuses[] = $response->status();
            }
            $this->assertContains(429, $statuses, 'Klien proxy eksternal tidak boleh mendapat exemption get-session.');
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_secure_cookie_flags_when_base_url_is_https(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'BETTER_AUTH_URL' => 'https://auth.example.test',
        ]);

        try {
            $email = 'secure-'.Str::lower(Str::random(8)).'@gmail.com';
            $password = 'SandiKuat123!';

            $signUp = $this->signUpViaService($baseUrl, $email, $password, 'Secure User');
            $this->assertSame(200, $signUp->status(), $signUp->body());

            $entry = $this->readOutboxEntry($dir, 'verification', $email);
            $verify = Http::get($baseUrl.'/api/auth/verify-email', ['token' => $entry['token']]);
            $this->assertSame(200, $verify->status(), $verify->body());

            $signIn = $this->signInViaService($baseUrl, $email, $password);
            $this->assertSame(200, $signIn->status(), $signIn->body());

            $cookie = (string) $signIn->header('Set-Cookie');
            $this->assertMatchesRegularExpression('/;\s*Secure(?:;|$)/i', $cookie, $cookie);
            $this->assertStringContainsString('__Secure-better-auth.session_token', $cookie);
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_me_accepts_signed_session_token_from_set_auth_token_header(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $origin = (string) config('app.url');
            $email = 'signed-'.Str::lower(Str::random(10)).'@gmail.com';
            $password = 'SandiKuat123!';
            $rawToken = $this->createVerifiedUser($baseUrl, $dir, $email, $password, 'Signed User');

            $signIn = $this->signInViaService($baseUrl, $email, $password);
            $this->assertSame(200, $signIn->status(), $signIn->body());

            // Sesi cookie flow (termasuk hasil Google) bisa diteruskan sebagai
            // Bearer memakai nilai set-auth-token: <raw>.<signature>.
            $signed = (string) $signIn->header('set-auth-token');
            $this->assertNotSame('', $signed, 'bearer plugin harus expose set-auth-token');
            $this->assertStringContainsString('.', $signed);
            $this->assertNotSame($rawToken, $signed);
            // Token sesi tidak boleh terbaca JavaScript lintas origin.
            $this->assertStringNotContainsString(
                'set-auth-token',
                strtolower((string) $signIn->header('Access-Control-Expose-Headers'))
            );

            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken($signed)
                ->getJson('/api/better-auth/me')
                ->assertOk()
                ->assertJsonPath('user.email', $email);
            $this->assertNotSame('', $origin);
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_social_sign_in_rejects_control_characters_in_callback_url(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'GOOGLE_CLIENT_ID' => 'test-google-client-id',
            'GOOGLE_CLIENT_SECRET' => 'test-google-client-secret',
        ]);

        try {
            $trustedBase = (string) config('app.url');
            // better-auth default rule: max 3 request /sign-in* per 10 detik;
            // tiga payload ini mewakili C0 (CR/LF), line separator, dan emoji.
            $badCallbacks = [
                $trustedBase."/dashboard\r\nX-Injected: 1",
                $trustedBase."/dashboard\u{2028}",
                $trustedBase."/dashboard\u{FFFE}",
            ];

            foreach ($badCallbacks as $callback) {
                $response = Http::acceptJson()
                    ->asJson()
                    ->withHeaders(['Origin' => (string) config('app.url')])
                    ->post($baseUrl.'/api/auth/sign-in/social', [
                        'provider' => 'google',
                        'callbackURL' => $callback,
                    ]);

                $this->assertSame(400, $response->status(), $response->body());
                $this->assertSame('INVALID_CALLBACK_URL', $response->json('code'));
                $this->assertStringNotContainsString('X-Injected', $response->body());
            }
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_get_session_burst_does_not_lock_valid_bearer_me(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService();

        try {
            $email = 'burst-'.Str::lower(Str::random(10)).'@gmail.com';
            $token = $this->createVerifiedUser($baseUrl, $dir, $email, 'SandiKuat123!', 'Burst User');
            $bogus = str_repeat('a', 32);

            // OP-11: 60 introspeksi gagal dari Laravel (loopback) tidak boleh
            // menghabiskan bucket /get-session dan membuat sesi valid 503.
            for ($i = 0; $i < 60; $i++) {
                $response = Http::acceptJson()
                    ->withToken($bogus)
                    ->get($baseUrl.'/api/auth/get-session');
                $this->assertContains($response->status(), [200, 401, 404], $response->body());
                $this->assertNotSame(429, $response->status(), 'bearer get-session tidak boleh kena bucket global');
            }

            config(['better_auth.base_url' => $baseUrl]);
            $this->withToken($token)
                ->getJson('/api/better-auth/me')
                ->assertOk()
                ->assertJsonPath('user.email', $email);
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_image_url_private_dns_alias_is_rejected_without_allowlist(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'BETTER_AUTH_IMAGE_HOSTS' => '',
        ]);

        try {
            $origin = (string) config('app.url');
            $email = 'dnsalias-'.Str::lower(Str::random(10)).'@gmail.com';
            $token = $this->createVerifiedUser($baseUrl, $dir, $email, 'SandiKuat123!', 'DNS User');

            $response = Http::acceptJson()
                ->asJson()
                ->withToken($token)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/update-user', [
                    'image' => 'https://169.254.169.254.nip.io/a.png',
                ]);
            $this->assertSame(400, $response->status(), $response->body());
            $this->assertSame('INVALID_IMAGE', $response->json('code'));
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_allowlisted_image_host_still_requires_public_dns_resolution(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'BETTER_AUTH_IMAGE_HOSTS' => '.nip.io',
        ]);

        try {
            $origin = (string) config('app.url');
            $email = 'dnsallow-'.Str::lower(Str::random(10)).'@gmail.com';
            $token = $this->createVerifiedUser($baseUrl, $dir, $email, 'SandiKuat123!', 'DNS Allowlist User');

            $response = Http::acceptJson()
                ->asJson()
                ->withToken($token)
                ->withHeaders(['Origin' => $origin])
                ->post($baseUrl.'/api/auth/update-user', [
                    'image' => 'https://169.254.169.254.nip.io/a.png',
                ]);
            $this->assertSame(400, $response->status(), $response->body());
            $this->assertSame('INVALID_IMAGE', $response->json('code'));
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_google_sign_in_social_returns_authorize_url_when_configured(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'GOOGLE_CLIENT_ID' => 'test-google-client-id',
            'GOOGLE_CLIENT_SECRET' => 'test-google-client-secret',
        ]);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['Origin' => (string) config('app.url')])
                ->post($baseUrl.'/api/auth/sign-in/social', [
                    'provider' => 'google',
                    'callbackURL' => '/dashboard',
                ]);

            $this->assertSame(200, $response->status(), $response->body());
            $this->assertTrue($response->json('redirect'));
            $url = (string) $response->json('url');
            $this->assertNotSame('', $url);
            $this->assertStringNotContainsString('test-google-client-secret', $response->body());

            $parts = parse_url($url);
            $this->assertIsArray($parts);
            $this->assertSame('https', $parts['scheme'] ?? null);
            $this->assertSame('accounts.google.com', $parts['host'] ?? null);
            $this->assertSame('/o/oauth2/v2/auth', $parts['path'] ?? null);

            parse_str($parts['query'] ?? '', $query);
            $expectedRedirect = $baseUrl.'/api/auth/callback/google';
            $this->assertSame('test-google-client-id', $query['client_id'] ?? null);
            $this->assertSame($expectedRedirect, $query['redirect_uri'] ?? null);
            $this->assertStringContainsString('redirect_uri='.rawurlencode($expectedRedirect), $url);
            $this->assertNotSame('', $query['state'] ?? '', 'URL Google harus memuat state OAuth');
            $scope = (string) ($query['scope'] ?? '');
            $this->assertStringContainsString('email', $scope);
            $this->assertStringContainsString('profile', $scope);
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    public function test_google_sign_in_social_without_credentials_returns_clear_error(): void
    {
        [$baseUrl, $process, $dir] = $this->startAuthService([
            'GOOGLE_CLIENT_ID' => '',
            'GOOGLE_CLIENT_SECRET' => '',
        ]);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['Origin' => (string) config('app.url')])
                ->post($baseUrl.'/api/auth/sign-in/social', [
                    'provider' => 'google',
                    'callbackURL' => '/dashboard',
                ]);

            $this->assertSame(400, $response->status(), $response->body());
            $this->assertSame('GOOGLE_NOT_CONFIGURED', $response->json('code'));
            $this->assertStringContainsString('GOOGLE_CLIENT_ID', (string) $response->json('message'));

            // Service tetap hidup (bukan crash 500).
            $this->assertSame(200, Http::timeout(2)->get($baseUrl.'/health')->status());
        } finally {
            $this->stopAuthService($process, $dir);
        }
    }

    private function signUpViaService(string $baseUrl, string $email, string $password, string $name): \Illuminate\Http\Client\Response
    {
        return Http::acceptJson()
            ->withHeaders(['Origin' => (string) config('app.url')])
            ->post($baseUrl.'/api/auth/sign-up/email', [
                'email' => $email,
                'password' => $password,
                'name' => $name,
            ]);
    }

    private function signInViaService(string $baseUrl, string $email, string $password): \Illuminate\Http\Client\Response
    {
        return Http::acceptJson()
            ->withHeaders(['Origin' => (string) config('app.url')])
            ->post($baseUrl.'/api/auth/sign-in/email', [
                'email' => $email,
                'password' => $password,
            ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function outboxEntries(string $dir): array
    {
        $path = $dir.'/outbox.jsonl';
        $this->assertFileExists($path, 'outbox lokal harus dibuat');

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);

        return array_map(
            static fn (string $line): array => (array) json_decode($line, true),
            $lines
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function readOutboxEntry(string $dir, string $type, string $email): array
    {
        $entries = array_values(array_filter(
            $this->outboxEntries($dir),
            static fn (array $entry): bool => ($entry['type'] ?? null) === $type
                && ($entry['email'] ?? null) === $email
        ));
        $this->assertNotEmpty($entries, "outbox tidak memuat {$type} untuk {$email}");

        return $entries[count($entries) - 1];
    }

    private function createVerifiedUser(
        string $baseUrl,
        string $dir,
        string $email,
        string $password = 'SandiKuat123!',
        string $name = 'PoC User'
    ): string {
        $signUp = $this->signUpViaService($baseUrl, $email, $password, $name);
        $this->assertSame(200, $signUp->status(), 'sign-up gagal: '.$signUp->status().' '.$signUp->body());
        $this->assertNull($signUp->json('token'), 'sign-up tidak boleh auto-sign-in');

        $entry = $this->readOutboxEntry($dir, 'verification', $email);
        $verify = Http::get($baseUrl.'/api/auth/verify-email', ['token' => $entry['token']]);
        $this->assertSame(200, $verify->status(), 'verifikasi gagal: '.$verify->status().' '.$verify->body());

        $signIn = $this->signInViaService($baseUrl, $email, $password);
        $this->assertSame(200, $signIn->status(), 'sign-in gagal: '.$signIn->status().' '.$signIn->body());

        $token = (string) $signIn->json('token');
        $this->assertSame(32, strlen($token), 'token sesi harus 32 karakter');

        return $token;
    }

    private static function ensureMariadb(): void
    {
        if (getenv('BETTER_AUTH_TEST_USE_EXISTING_DB') === '1' && getenv('AUTH_DB_HOST')) {
            self::$mariadbEnv = [
                'AUTH_DB_HOST' => (string) getenv('AUTH_DB_HOST'),
                'AUTH_DB_PORT' => (string) (getenv('AUTH_DB_PORT') ?: '3306'),
                'AUTH_DB_NAME' => (string) (getenv('AUTH_DB_NAME') ?: 'dharmasagi_auth'),
                'AUTH_DB_USER' => (string) (getenv('AUTH_DB_USER') ?: 'dharmasagi_auth'),
                'AUTH_DB_PASSWORD' => (string) (getenv('AUTH_DB_PASSWORD') ?: ''),
            ];

            return;
        }

        $docker = new Process(['docker', 'info']);
        $docker->run();
        if (! $docker->isSuccessful()) {
            throw new \RuntimeException(
                "Test better-auth butuh MariaDB, tetapi Docker tidak tersedia.\n".
                "Jalankan Docker, atau set BETTER_AUTH_TEST_USE_EXISTING_DB=1 + AUTH_DB_HOST/PORT/NAME/USER/PASSWORD.\n".
                $docker->getErrorOutput()
            );
        }

        $image = (string) (getenv('BETTER_AUTH_TEST_MARIADB_IMAGE') ?: 'mariadb:10.11');
        $port = self::findFreePort();
        $name = 'dmi-auth-test-mariadb-'.getmypid().'-'.bin2hex(random_bytes(4));

        $run = new Process([
            'docker', 'run', '-d', '--rm', '--name', $name,
            '-e', 'MARIADB_ROOT_PASSWORD=rootpw',
            '-e', 'MARIADB_DATABASE=dharmasagi_auth',
            '-e', 'MARIADB_USER=dharmasagi_auth',
            '-e', 'MARIADB_PASSWORD=authpw',
            '-p', "127.0.0.1:{$port}:3306",
            $image,
        ], null, null, null, 180);
        $run->run();
        if (! $run->isSuccessful()) {
            throw new \RuntimeException(
                "Container MariaDB test gagal start ({$image}):\n".
                $run->getOutput().$run->getErrorOutput()
            );
        }
        self::$mariadbContainer = $name;

        $ready = false;
        $deadline = microtime(true) + 90;
        $lastError = '';
        while (microtime(true) < $deadline) {
            $probe = new Process(
                ['docker', 'exec', $name, 'mariadb', '-udharmasagi_auth', '-pauthpw', '-Nse', 'SELECT 1'],
                null,
                null,
                null,
                5
            );
            $probe->run();
            if ($probe->isSuccessful()) {
                $ready = true;
                break;
            }
            $lastError = trim($probe->getErrorOutput().$probe->getOutput());
            usleep(500_000);
        }

        if (! $ready) {
            $logs = new Process(['docker', 'logs', '--tail', '30', $name], null, null, null, 15);
            $logs->run();
            self::stopMariadb();
            throw new \RuntimeException(
                "MariaDB sementara ({$image}) tidak siap dalam 90 detik.\n".
                $lastError."\n".$logs->getOutput().$logs->getErrorOutput()
            );
        }

        self::$mariadbEnv = [
            'AUTH_DB_HOST' => '127.0.0.1',
            'AUTH_DB_PORT' => (string) $port,
            'AUTH_DB_NAME' => 'dharmasagi_auth',
            'AUTH_DB_USER' => 'dharmasagi_auth',
            'AUTH_DB_PASSWORD' => 'authpw',
        ];

        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                self::stopMariadb();
            });
        }
    }

    private static function stopMariadb(): void
    {
        $name = self::$mariadbContainer;
        self::$mariadbContainer = null;
        if ($name === null) {
            return;
        }
        $rm = new Process(['docker', 'rm', '-f', $name], null, null, null, 30);
        $rm->run();
    }

    private static function findFreePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException("Gagal mencari port kosong: {$errstr}");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr((string) strrchr((string) $name, ':'), 1);
        if ($port <= 0) {
            throw new \RuntimeException("Port kosong tidak valid: {$name}");
        }

        return $port;
    }

    /**
     * @return array{0: string, 1: Process, 2: string}
     */
    private function startAuthService(array $envOverrides = []): array
    {
        $authDir = realpath(base_path('auth-service'));
        $this->assertNotFalse($authDir, 'Folder auth-service tidak ditemukan.');

        $port = $this->freePort();
        $dir = sys_get_temp_dir().'/dmi-better-auth-'.getmypid().'-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);

        $env = array_merge(getenv() ?: [], self::$mariadbEnv, [
            'PORT' => (string) $port,
            'BETTER_AUTH_URL' => 'http://127.0.0.1:'.$port,
            'LARAVEL_APP_URL' => (string) config('app.url'),
            'BETTER_AUTH_SECRET' => bin2hex(random_bytes(32)),
            // Host uji publik yang resolve ke alamat publik; allowlist kini
            // hanya mempersempit dan tetap wajib lolos resolusi DNS publik.
            'BETTER_AUTH_IMAGE_HOSTS' => 'example.com',
            'AUTH_OUTBOX_PATH' => $dir.'/outbox.jsonl',
        ], $envOverrides);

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
