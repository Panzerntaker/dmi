<?php

return [
    /*
    |--------------------------------------------------------------------------
    | better-auth service PoC (Node/TS) — terpisah dari auth lama DMI
    |--------------------------------------------------------------------------
    | Auth existing (Blade + Sanctum) tidak berubah. Route PoC di bawah
    | /api/better-auth/* memakai token sesi dari service better-auth.
    | Token dikirim sebagai Authorization: Bearer lalu diintrospeksi ke
    | endpoint get-session better-auth (source of truth).
    */
    'base_url' => rtrim((string) env('BETTER_AUTH_URL', 'http://127.0.0.1:3011'), '/'),
    'session_path' => (string) env('BETTER_AUTH_SESSION_PATH', '/api/auth/get-session'),
    'timeout' => (int) env('BETTER_AUTH_TIMEOUT', 5),
];
