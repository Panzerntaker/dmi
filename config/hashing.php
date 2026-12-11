<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Hash Driver
    |--------------------------------------------------------------------------
    | argon2id tetap dipakai (lebih tahan brute force daripada bcrypt), tetapi
    | parameternya diturunkan ke batas minimum OWASP untuk perangkat kecil.
    |
    | Kondisi perangkat (STB Armbian, 4 core, 1.7 GB RAM, php-fpm pm=static
    | max_children=6, memory_limit 160M) membuat biaya lama m=65536 t=4
    | menjadi pengali DoS: satu request login menahan satu child worker
    | selama ~1.3 detik DAN memakan 64 MB RAM. Enam login paralel = 384 MB
    | + 6 worker sibuk, sementara total RAM hanya 1.7 GB.
    |
    | Nilai sekarang (terukur di perangkat, PHP 8.3):
    |   m=19456 t=2 -> hash 199 ms, verify 190 ms, 19 MB per hash
    |   (sebelumnya m=65536 t=4 -> 1339 ms / 1314 ms / 64 MB)
    |
    | m=19456 KiB, t=2, p=1 adalah konfigurasi argon2id minimum yang
    | direkomendasikan OWASP Password Storage Cheat Sheet. Turun di bawah ini
    | (mis. m=12288) sudah melemahkan ketahanan terhadap cracking offline.
    |
    | CATATAN: `App\Http\Controllers\Api\AuthController::DUMMY_HASH` dan
    | `App\Http\Controllers\Web\AuthController::DUMMY_HASH` WAJIB memakai
    | parameter yang sama. Kalau tidak, jalur "email tidak terdaftar" menjadi
    | lebih lambat daripada jalur normal dan timing oracle terbuka kembali.
    | Test `test_login_takes_similar_time_for_unknown_email` menjaga ini.
    |
    | Hash lama (m=65536) tetap bisa diverifikasi karena parameternya
    | tersimpan di dalam string hash. Kenaikan parameter TIDAK otomatis:
    | kedua jalur login memeriksa Hash::needsRehash() secara manual dan
    | me-rehash eksplisit (lihat AuthController web/api).
    */

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => (int) env('BCRYPT_ROUNDS', 12),
        'verify' => true,
    ],

    'argon' => [
        'memory' => (int) env('ARGON_MEMORY', 19456),
        'threads' => (int) env('ARGON_THREADS', 1),
        'time' => (int) env('ARGON_TIME', 2),
        'verify' => true,
    ],

    'rehash_on_login' => true,

];
