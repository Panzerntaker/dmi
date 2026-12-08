<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'miss_threshold' => (int) env('VERIFY_TURNSTILE_THRESHOLD', 5),
        'miss_ttl_minutes' => (int) env('VERIFY_TURNSTILE_TTL', 15),
        'mask_holder' => filter_var(env('VERIFY_MASK_HOLDER', true), FILTER_VALIDATE_BOOLEAN),
        // Kesulitan proof-of-work fallback saat TURNSTILE_* kosong (bit nol di awal hash).
        'pow_bits' => (int) env('VERIFY_POW_BITS', 18),
        // Setelah sekian lookup dari satu IP, kesulitan PoW dinaikkan bertahap
        // (+1 bit per 10 lookup, maksimum 24 bit) agar pemindaian registry
        // menjadi mahal tanpa menghukum pengguna normal.
        'pow_surge_threshold' => (int) env('VERIFY_POW_SURGE_THRESHOLD', 20),
        // Ambang total tebakan salah dari SEMUA IP sebelum tantangan diberlakukan
        // menyeluruh — menutup enumerasi terdistribusi (banyak IP, sedikit tebakan
        // masing-masing) yang lolos dari batas per IP.
        // Ambang lookup BERHASIL per IP. Jauh lebih tinggi dari ambang miss:
        // lima verifikasi sah di balik satu IP NAT tidak boleh memicu PoW,
        // sementara pengujian ID valid bervolume tetap dihentikan.
        'success_threshold' => (int) env('VERIFY_SUCCESS_THRESHOLD', 30),
        'global_miss_threshold' => (int) env('VERIFY_GLOBAL_MISS_THRESHOLD', 150),
        // Wajibkan tantangan pada SETIAP pencarian ID format lama (berurutan),
        // bukan hanya setelah 5 miss. Menutup enumerasi 0001..9999 sepenuhnya.
        //
        // Default false karena sertifikat demo/seed di repo ini memakai format
        // lama; menyalakannya membuat setiap verifikasi contoh butuh dua klik
        // (halaman challenge lalu submit). Untuk instalasi produksi yang sudah
        // punya banyak sertifikat tercetak, nyalakan ini — atau lebih baik,
        // terbitkan ulang dengan format ber-blok acak.
        'challenge_legacy_ids' => filter_var(env('VERIFY_CHALLENGE_LEGACY_IDS', false), FILTER_VALIDATE_BOOLEAN),
    ],

];
