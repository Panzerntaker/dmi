<?php

/**
 * CORS — SPA & API berada pada origin yang sama, jadi CORS default tertutup.
 * Bila frontend dipisah ke domain lain, isi CORS_ALLOWED_ORIGINS (dipisah koma)
 * dan pastikan SANCTUM_STATEFUL_DOMAINS ikut diperbarui.
 */
$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));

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
