<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pencatat permintaan HTTP + IP sementara (mis. saat stress test atau audit trafik).
 *
 * Nonaktif secara default (LOG_WEB_REQUESTS=false). Saat diaktifkan, menulis satu baris
 * ringkas per request ke channel terpisah `web_traffic` (storage/logs/web-traffic-*.log)
 * tanpa menyentuh body/password agar aman dipakai sementara di produksi/demo.
 */
class LogWebTraffic
{
    private const SENSITIVE_QUERY_KEYS = [
        'token',
        'password',
        'password_confirmation',
        'secret',
        'key',
        '_challenge_token',
        '_challenge_answer',
        'cf-turnstile-response',
        'turnstileToken',
        // wave-17 H5-F01: signed URL verifikasi email membawa
        // signature+expires di query — keduanya kredensial sekali pakai.
        'signature',
        'expires',
        'api_key',
        'apikey',
        'access_token',
        'refresh_token',
        'code',
        'sig',
        'auth',
        'session',
        'cookie',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('logging.web_traffic.enabled', false)) {
            return $next($request);
        }

        $startedAt = hrtime(true);
        $response = $next($request);
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        $this->writeEntry($request, $response, $elapsedMs);

        return $response;
    }

    private function writeEntry(Request $request, Response $response, float $elapsedMs): void
    {
        try {
            $status = $response->getStatusCode();
            $method = $this->sanitizeToken($request->getMethod(), 16);
            $uri = $this->sanitizeUri($request);
            $ip = $this->sanitizeToken((string) ($request->ip() ?? '-'), 64);
            $remote = $this->sanitizeToken((string) $request->server('REMOTE_ADDR', '-'), 64);
            $route = $this->sanitizeToken((string) ($request->route()?->getName() ?? '-'), 80);

            $parts = [
                (string) $status,
                $method,
                $uri,
                'ip='.$ip,
                'remote='.$remote,
                sprintf('ms=%.1f', $elapsedMs),
                'route='.$route,
            ];

            $cfIp = $this->sanitizeToken((string) $request->header('CF-Connecting-IP', ''), 64);
            if ($cfIp !== '') {
                $parts[] = 'cf='.$cfIp;
            }

            $xff = $this->sanitizeToken((string) $request->header('X-Forwarded-For', ''), 120);
            if ($xff !== '') {
                $parts[] = 'xff='.$xff;
            }

            if ($status === 429) {
                $retryAfter = $this->sanitizeToken((string) $response->headers->get('Retry-After', ''), 24);
                if ($retryAfter !== '') {
                    $parts[] = 'retry_after='.$retryAfter.'s';
                }
            }

            $ua = $this->sanitizeQuoted((string) ($request->userAgent() ?? '-'), 120);
            $parts[] = 'ua="'.$ua.'"';

            $line = implode(' ', $parts);
            $channel = (string) config('logging.web_traffic.channel', 'web_traffic');

            if ($status === 429 || $status >= 500) {
                Log::channel($channel)->warning($line);
            } else {
                Log::channel($channel)->info($line);
            }
        } catch (\Throwable) {
            // Jangan sampai kegagalan tulis log (mis. disk penuh saat stress test)
            // membuat respons HTTP ikut gagal 500.
        }
    }

    private function sanitizeUri(Request $request): string
    {
        $path = '/'.ltrim($request->path(), '/');

        // TODO100 #47 (OPFOR70-06): token reset hidup di PATH
        // (/reset-password/{token}), bukan query — redaksi query saja
        // membiarkannya tertulis utuh di log trafik.
        $path = preg_replace('#^(/reset-password)/[^/]+#', '$1/[redacted]', $path) ?? $path;
        $path = preg_replace('#^(/api/auth/reset-password)/[^/]+#', '$1/[redacted]', $path) ?? $path;
        // wave-17 H5-F01: hash verifikasi email di path (/email/verify/{id}/{hash}).
        $path = preg_replace('#^(/email/verify/[^/]+)/[^/]+#', '$1/[redacted]', $path) ?? $path;

        $query = $request->query();

        if ($query !== []) {
            $filtered = [];
            foreach ($query as $k => $v) {
                $keyStr = (string) $k;
                if (in_array(strtolower($keyStr), self::SENSITIVE_QUERY_KEYS, true)) {
                    $filtered[$keyStr] = '[redacted]';
                } elseif (is_scalar($v)) {
                    $filtered[$keyStr] = $v;
                } else {
                    $filtered[$keyStr] = '[array]';
                }
            }
            $qs = http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
            if ($qs !== '') {
                $path .= '?'.$qs;
            }
        }

        return $this->sanitizeToken($path, 200);
    }

    private function sanitizeToken(string $value, int $maxLen): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim($value)) ?? '';

        return mb_substr($clean, 0, $maxLen);
    }

    private function sanitizeQuoted(string $value, int $maxLen): string
    {
        $clean = $this->sanitizeToken($value, $maxLen);

        return str_replace('"', "'", $clean);
    }
}
