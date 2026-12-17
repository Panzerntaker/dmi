<?php

/**
 * CORS — default hanya origin aplikasi sendiri (APP_URL), tetap allowlist
 * eksplisit tanpa wildcard. Bila frontend dipisah ke domain lain atau browser
 * memanggil route PoC better-auth lintas origin, isi CORS_ALLOWED_ORIGINS /
 * BETTER_AUTH_TRUSTED_ORIGINS (dipisah koma) dan sesuaikan
 * SANCTUM_STATEFUL_DOMAINS bila memakai cookie sesi web.
 */
$normalizeOrigin = static function (string $value): string {
    $trimmed = rtrim(trim($value), '/');
    $parts = parse_url($trimmed);

    if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    return $trimmed;
};

$originsFromEnv = static function (?string $value) use ($normalizeOrigin): array {
    return array_map(
        static fn (string $origin): string => $normalizeOrigin($origin),
        array_filter(array_map('trim', explode(',', (string) $value)))
    );
};

// QA-05: origin aplikasi sendiri (APP_URL) + origin frontend yang di-trust
// better-auth dapat dipakai browser cross-origin. Tetap allowlist eksplisit,
// tanpa wildcard.
$origins = array_values(array_unique(array_filter(array_merge(
    $originsFromEnv(env('CORS_ALLOWED_ORIGINS')),
    $originsFromEnv(env('APP_URL')),
    $originsFromEnv(env('BETTER_AUTH_TRUSTED_ORIGINS')),
))));

return [

    'paths' => ['api/*', 'up'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'X-XSRF-TOKEN'],

    'exposed_headers' => [],

    'max_age' => 600,

    // Bearer token: cookie lintas origin tidak diperlukan.
    'supports_credentials' => false,

];
