<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Perlindungan privasi (UU PDP) dan anti-enumerasi pada lookup verifikasi sertifikat publik:
 * - Tracking miss per IP: setelah ~5 pencarian tidak ditemukan, mewajibkan Cloudflare Turnstile
 *   (atau tantangan fallback bertanda tangan HMAC bila kunci Turnstile belum diisi).
 * - Penyamaran nama pemegang sertifikat (mis. "Hans Pratama" -> "Hans P****") untuk
 *   pencarian publik anonim, sementara admin terautentikasi dan cap SHA-256 tetap utuh.
 */
class VerificationSecurityService
{
    public function missThreshold(): int
    {
        return max(1, (int) config('services.turnstile.miss_threshold', 5));
    }

    public function missTtlMinutes(): int
    {
        return max(1, (int) config('services.turnstile.miss_ttl_minutes', 15));
    }

    public function turnstileSiteKey(): string
    {
        return trim((string) config('services.turnstile.site_key', ''));
    }

    public function turnstileSecretKey(): string
    {
        return trim((string) config('services.turnstile.secret_key', ''));
    }

    public function isTurnstileConfigured(): bool
    {
        return $this->turnstileSiteKey() !== '' && $this->turnstileSecretKey() !== '';
    }

    public function shouldMaskHolder(Request $request): bool
    {
        if (! (bool) config('services.turnstile.mask_holder', true)) {
            return false;
        }

        return ! $this->isAdminViewer($request);
    }

    public function isAdminViewer(Request $request): bool
    {
        $user = $request->user() ?? $request->user('sanctum');

        return $user instanceof User && $user->isAdmin();
    }

    public function maskHolderName(string $name): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
        if ($clean === '') {
            return '';
        }

        $words = preg_split('/\s+/u', $clean) ?: [];
        $count = count($words);

        if ($count === 1) {
            $single = $words[0];
            $keep = mb_strlen($single) >= 5 ? 2 : 1;

            return mb_substr($single, 0, $keep).'****';
        }

        $first = $words[0];
        $maskedTail = [];
        for ($i = 1; $i < $count; $i++) {
            $word = $words[$i];
            if ($word === '') {
                continue;
            }
            $maskedTail[] = mb_substr($word, 0, 1).'****';
        }

        return $maskedTail === [] ? $first : $first.' '.implode(' ', $maskedTail);
    }

    public function certificateDigestHex(Certificate $certificate): string
    {
        $payload = implode('|', [
            strtoupper((string) $certificate->cert_id),
            (string) $certificate->holder,
            (string) $certificate->scheme,
            (string) $certificate->unit_group,
            $certificate->issued?->format('Y-m-d') ?? '',
            (string) $certificate->reg_bnsp,
        ]);

        return strtoupper(hash('sha256', $payload));
    }

    public function formatGroupedDigest(string $hex): string
    {
        return trim(chunk_split(strtoupper(trim($hex)), 8, ' '));
    }

    public function missCount(string $ip): int
    {
        return (int) Cache::get($this->missKey($ip), 0);
    }

    public function requiresChallenge(string $ip): bool
    {
        return $this->missCount($ip) >= $this->missThreshold();
    }

    public function recordMiss(string $ip): int
    {
        $key = $this->missKey($ip);
        Cache::add($key, 0, now()->addMinutes($this->missTtlMinutes()));

        return (int) Cache::increment($key);
    }

    public function clearMisses(string $ip): void
    {
        Cache::forget($this->missKey($ip));
    }

    public function verifyChallenge(Request $request): bool
    {
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if ($this->isTurnstileConfigured()) {
            $rawToken = $request->input('cf-turnstile-response')
                ?? $request->input('turnstileToken')
                ?? $request->header('X-Turnstile-Token');
            $token = is_string($rawToken) ? trim($rawToken) : '';

            return $this->verifyTurnstileToken($token, $ip);
        }

        $rawChallengeToken = $request->input('_challenge_token')
            ?? $request->header('X-Verify-Challenge-Token');
        $rawChallengeAnswer = $request->input('_challenge_answer')
            ?? $request->header('X-Verify-Challenge-Answer');

        $challengeToken = is_string($rawChallengeToken) ? trim($rawChallengeToken) : '';
        $challengeAnswer = is_string($rawChallengeAnswer) ? trim($rawChallengeAnswer) : '';

        if ($challengeToken === '' || $challengeAnswer === '') {
            return false;
        }

        return $this->verifyFallbackChallenge($challengeToken, $challengeAnswer, $ip);
    }

    /**
     * Buat tantangan fallback bertanda tangan HMAC saat TURNSTILE_* belum diisi.
     *
     * @return array{question: string, token: string}
     */
    public function makeFallbackChallenge(string $ip): array
    {
        $a = random_int(2, 9);
        $b = random_int(1, 9);
        $payload = $this->base64UrlEncode((string) json_encode([
            'a' => $a,
            'b' => $b,
            'exp' => time() + 600,
            'ip' => sha1($ip),
        ]));
        $sig = hash_hmac('sha256', $payload, (string) config('app.key'));

        return [
            'question' => "Berapa hasil {$a} + {$b}?",
            'token' => $payload.'.'.$sig,
        ];
    }

    private function verifyTurnstileToken(string $token, string $ip): bool
    {
        if ($token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $this->turnstileSecretKey(),
                    'response' => $token,
                    'remoteip' => $ip,
                ]);

            return $response->successful() && (bool) $response->json('success', false);
        } catch (\Throwable) {
            return false;
        }
    }

    private function verifyFallbackChallenge(string $token, string $answer, string $ip): bool
    {
        if (! str_contains($token, '.') || ! preg_match('/^\d+$/', $answer)) {
            return false;
        }

        [$payload, $sig] = explode('.', $token, 2);
        $expectedSig = hash_hmac('sha256', $payload, (string) config('app.key'));
        if (! hash_equals($expectedSig, $sig)) {
            return false;
        }

        $decoded = json_decode($this->base64UrlDecode($payload), true);
        if (! is_array($decoded)) {
            return false;
        }

        if ((int) ($decoded['exp'] ?? 0) < time()) {
            return false;
        }

        if (! hash_equals((string) ($decoded['ip'] ?? ''), sha1($ip))) {
            return false;
        }

        $expectedSum = ((int) ($decoded['a'] ?? -1)) + ((int) ($decoded['b'] ?? -1));

        return (int) $answer === $expectedSum;
    }

    private function missKey(string $ip): string
    {
        return 'dmi:verify:misses:'.sha1($ip !== '' ? $ip : '127.0.0.1');
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): string
    {
        $pad = strlen($encoded) % 4;
        if ($pad > 0) {
            $encoded .= str_repeat('=', 4 - $pad);
        }

        return (string) base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
