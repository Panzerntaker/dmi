<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * I-01: rute PoC better-auth (/api/better-auth/*) digated flag config
 * better_auth.routes_enabled; default false dan tidak menyentuh service.
 */
class BetterAuthRoutesFlagTest extends TestCase
{
    public function test_routes_are_disabled_when_flag_is_false(): void
    {
        config(['better_auth.routes_enabled' => false]);

        $this->getJson('/api/better-auth/ping')
            ->assertNotFound()
            ->assertJsonPath('message', 'Sumber daya tidak ditemukan.');

        $this->getJson('/api/better-auth/me')
            ->assertNotFound()
            ->assertJsonPath('message', 'Sumber daya tidak ditemukan.');
    }

    public function test_ping_and_me_are_uniformly_hidden_when_flag_is_false(): void
    {
        config(['better_auth.routes_enabled' => false]);

        // Token valid-format sekalipun tidak boleh memicu introspeksi service.
        $this->withToken(str_repeat('a', 32))
            ->getJson('/api/better-auth/me')
            ->assertNotFound()
            ->assertJsonPath('message', 'Sumber daya tidak ditemukan.');

        $this->withToken(str_repeat('a', 32))
            ->getJson('/api/better-auth/ping')
            ->assertNotFound()
            ->assertJsonPath('message', 'Sumber daya tidak ditemukan.');
    }

    public function test_ping_returns_ok_when_flag_is_true(): void
    {
        config(['better_auth.routes_enabled' => true]);

        $this->getJson('/api/better-auth/ping')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('service', 'better-auth-poc');
    }

    public function test_me_without_token_returns_401_when_flag_is_true(): void
    {
        config(['better_auth.routes_enabled' => true]);

        // Tanpa token, EnsureBetterAuthSession menolak sebelum outbound.
        $this->getJson('/api/better-auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_config_parses_boolean_env_values(): void
    {
        $cases = [
            'false' => false,
            '0' => false,
            '' => false,
            'true' => true,
            '1' => true,
            'TRUE' => true,
        ];

        foreach ($cases as $raw => $expected) {
            $state = $this->captureEnv(['BETTER_AUTH_ROUTES_ENABLED']);

            try {
                $this->setEnv('BETTER_AUTH_ROUTES_ENABLED', (string) $raw);
                $parsed = require config_path('better_auth.php');
            } finally {
                $this->restoreEnv($state);
            }

            $this->assertSame(
                $expected,
                $parsed['routes_enabled'],
                'Nilai env BETTER_AUTH_ROUTES_ENABLED='.var_export($raw, true).' salah diparse.'
            );
        }
    }

    public function test_config_default_is_disabled_when_env_absent(): void
    {
        $state = $this->captureEnv(['BETTER_AUTH_ROUTES_ENABLED']);

        try {
            // Hapus variabel dari semua sumber yang dibaca env().
            unset($_ENV['BETTER_AUTH_ROUTES_ENABLED'], $_SERVER['BETTER_AUTH_ROUTES_ENABLED']);
            putenv('BETTER_AUTH_ROUTES_ENABLED');

            $parsed = require config_path('better_auth.php');
        } finally {
            $this->restoreEnv($state);
        }

        $this->assertFalse($parsed['routes_enabled']);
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
