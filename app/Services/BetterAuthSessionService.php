<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Klien introspeksi sesi better-auth (PoC — additive, tidak menggantikan
 * Sanctum/auth lama DMI).
 *
 * Token sesi dari sign-up/sign-in better-auth dikirim balik sebagai Bearer.
 * Plugin bearer better-auth menerjemahkannya menjadi sesi, lalu get-session
 * memverifikasi baris sesi di SQLite. Sign-out menghapus sesi sehingga token
 * langsung ditolak.
 */
class BetterAuthSessionService
{
    /**
     * @return array{user: array<string, mixed>, session: array<string, mixed>}|null
     */
    public function introspect(string $token): ?array
    {
        $baseUrl = rtrim((string) config('better_auth.base_url'), '/');
        $path = '/'.ltrim((string) config('better_auth.session_path'), '/');
        $timeout = max(1, (int) config('better_auth.timeout', 5));

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout($timeout)
            ->get($baseUrl.$path);

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data)
            || ! isset($data['user'], $data['session'])
            || ! is_array($data['user'])
            || ! is_array($data['session'])
            || empty($data['user']['id'])
            || empty($data['session']['id'])
        ) {
            return null;
        }

        return [
            'user' => $data['user'],
            'session' => $data['session'],
        ];
    }
}
