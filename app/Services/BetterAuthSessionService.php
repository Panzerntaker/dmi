<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Klien introspeksi sesi better-auth (PoC — additive, tidak menggantikan
 * Sanctum/auth lama DMI).
 *
 * Token sesi dari sign-up/sign-in better-auth dikirim balik sebagai Bearer.
 * Plugin bearer better-auth menerjemahkannya menjadi sesi, lalu get-session
 * memverifikasi baris sesi di MariaDB. Sign-out menghapus sesi sehingga token
 * langsung ditolak.
 *
 * Kontrak hasil:
 *  - array{user,session} = sesi valid
 *  - null                = kredensial tidak valid / sesi tidak ada (401)
 *  - RuntimeException     = upstream 3xx/5xx/429/malformed (503 fail-closed)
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
        $timeout = max(1, (int) config('better_auth.timeout', 2));

        // withoutRedirecting: auth-service tidak boleh mengalihkan resource
        // server ke origin lain lalu responsnya dipercaya (SEC-07).
        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout($timeout)
            ->withoutRedirecting()
            ->get($baseUrl.$path);

        $status = $response->status();

        // Kredensial ditolak jelas oleh auth-service -> 401 di middleware.
        if ($status === 401 || $status === 403) {
            return null;
        }

        // 3xx/4xx lain/5xx/429 = kegagalan layanan/upstream, bukan token salah (SEC-05).
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('better-auth upstream status '.$status);
        }

        $body = trim($response->body());
        if ($body === '' || $body === 'null') {
            return null;
        }

        $data = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
            throw new RuntimeException('better-auth malformed response');
        }

        if (! isset($data['user'], $data['session'])
            || ! is_array($data['user'])
            || ! is_array($data['session'])
            || ! is_string($data['user']['id'] ?? null)
            || $data['user']['id'] === ''
            || ! is_string($data['session']['id'] ?? null)
            || $data['session']['id'] === ''
        ) {
            throw new RuntimeException('better-auth malformed session payload');
        }

        // SEC-09/OP-05: hanya akun dengan email terverifikasi yang boleh
        // mengakses resource (defense-in-depth di atas blokir sign-in).
        if (($data['user']['emailVerified'] ?? false) !== true) {
            return null;
        }

        // SEC-06: sesi harus milik user yang sama dan belum kedaluwarsa.
        $sessionUserId = $data['session']['userId'] ?? null;
        if (! is_string($sessionUserId) || $sessionUserId !== $data['user']['id']) {
            return null;
        }

        $expiresRaw = $data['session']['expiresAt'] ?? null;
        if (! is_string($expiresRaw) || $expiresRaw === '') {
            throw new RuntimeException('better-auth malformed session expiry');
        }

        try {
            $expiresAt = Carbon::parse($expiresRaw);
        } catch (\Throwable) {
            throw new RuntimeException('better-auth invalid session expiry');
        }

        if ($expiresAt->isPast()) {
            return null;
        }

        return [
            'user' => $data['user'],
            'session' => $data['session'],
        ];
    }
}
