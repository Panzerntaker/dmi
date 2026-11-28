<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes — menyajikan hasil build React + Vite dari public/dist
|--------------------------------------------------------------------------
| Laravel menjadi satu-satunya origin: aset statis hasil build dilayani
| langsung oleh `public/index.php` (cache immutable), dan route di bawah
| menangani `/` serta deep-link SPA (mis. /katalog) untuk path non-API.
*/

Route::get('/{any?}', function () {
    $spa = public_path('dist/index.html');

    if (! is_file($spa)) {
        abort(404, 'Frontend belum dibangun. Jalankan `VITE_API_BASE_URL=/api npm run build`.');
    }

    return response((string) file_get_contents($spa), 200, [
        'Content-Type' => 'text/html; charset=UTF-8',
        // index.html harus selalu revalidasi agar rilis baru langsung terpakai.
        'Cache-Control' => 'no-cache, must-revalidate',
    ]);
})->where('any', '^(?!api|up|storage|build|dist).*$');
