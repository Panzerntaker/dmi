<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Token anti-bot untuk formulir kontak WEB (F-05).
 *
 * Token = base64url(JSON {t, n}) . HMAC-SHA256(payload, key turunan APP_KEY).
 * - t: unix timestamp saat halaman dirender.
 * - n: nonce acak 16 byte (hex) agar setiap render menghasilkan token berbeda.
 *
 * Token sengaja TIDAK single-use: retry setelah gagal validasi memakai token
 * yang sama. Batas waktu dicek dari timestamp yang ditandatangani, bukan dari
 * input pengguna, sehingga tidak bisa dipalsukan tanpa APP_KEY.
 */
class ContactFormToken
{
    public const INPUT = '_contact_token';

    public const HONEYPOT = 'website';

    /** Minimal umur token (detik) sebelum form boleh dikirim. */
    public const MIN_AGE_SECONDS = 2;

    /** Maksimal umur token (detik); 30 menit. */
    public const MAX_AGE_SECONDS = 1800;

    public function issue(?int $timestamp = null): string
    {
        $payload = $this->base64UrlEncode((string) json_encode([
            't' => $timestamp ?? Carbon::now()->getTimestamp(),
            'n' => bin2hex(random_bytes(16)),
        ]));

        return $payload.'.'.hash_hmac('sha256', $payload, $this->key());
    }

    public function isValid(?string $token): bool
    {
        return $this->problem($token) === null;
    }

    /**
     * Alasan token ditolak, atau null bila valid.
     *
     * @return 'missing'|'invalid'|'too_fast'|'expired'|null
     */
    public function problem(?string $token): ?string
    {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') {
            return 'missing';
        }

        if (! str_contains($token, '.')) {
            return 'invalid';
        }

        [$payload, $signature] = explode('.', $token, 2);
        if ($payload === '' || $signature === '') {
            return 'invalid';
        }

        if (! hash_equals(hash_hmac('sha256', $payload, $this->key()), $signature)) {
            return 'invalid';
        }

        $decodedRaw = $this->base64UrlDecode($payload);
        if ($decodedRaw === null) {
            return 'invalid';
        }

        $decoded = json_decode($decodedRaw, true);
        if (! is_array($decoded)) {
            return 'invalid';
        }

        $timestamp = $decoded['t'] ?? null;
        $nonce = $decoded['n'] ?? null;
        if (! is_int($timestamp) || ! is_string($nonce) || $nonce === '') {
            return 'invalid';
        }

        $age = Carbon::now()->getTimestamp() - $timestamp;
        if ($age < self::MIN_AGE_SECONDS) {
            return 'too_fast';
        }
        if ($age > self::MAX_AGE_SECONDS) {
            return 'expired';
        }

        return null;
    }

    /**
     * Kunci HMAC diturunkan dari APP_KEY dengan domain separation agar token
     * kontak tidak bisa dipertukarkan dengan token HMAC lain di aplikasi.
     */
    private function key(): string
    {
        return hash('sha256', 'dmi-contact-form-token|'.(string) config('app.key'), true);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
