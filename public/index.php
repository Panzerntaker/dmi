<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

/*
|--------------------------------------------------------------------------
| Frontend React + Vite (hasil `npm run build` di public/dist)
|--------------------------------------------------------------------------
| Laravel menjadi satu-satunya origin sehingga API tersedia di `/api` tanpa
| CORS. Aset hasil build (hashed) disajikan dengan cache immutable, sedangkan
| `/` memakai cache pendek agar rilis baru langsung terlihat.
*/
$distDir = realpath(__DIR__.'/dist');
$requestPath = trim(rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)), '/');

if ($distDir !== false && $requestPath !== '' && ! str_starts_with($requestPath, 'api/')) {
    $candidate = realpath($distDir.DIRECTORY_SEPARATOR.$requestPath);

    if ($candidate !== false
        && is_file($candidate)
        && str_starts_with($candidate, $distDir.DIRECTORY_SEPARATOR)) {
        $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));

        $mimeTypes = [
            'html' => 'text/html; charset=UTF-8',
            'js' => 'text/javascript; charset=UTF-8',
            'mjs' => 'text/javascript; charset=UTF-8',
            'css' => 'text/css; charset=UTF-8',
            'json' => 'application/json; charset=UTF-8',
            'map' => 'application/json; charset=UTF-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            'txt' => 'text/plain; charset=UTF-8',
            'webmanifest' => 'application/manifest+json',
        ];

        $isHashedAsset = $extension !== 'html' && preg_match('/[-.][A-Za-z0-9_]{8,}\./', basename($candidate)) === 1;

        header('Content-Type: '.($mimeTypes[$extension] ?? 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header(
            'Cache-Control: '.($isHashedAsset
                ? 'public, max-age=31536000, immutable'
                : 'no-cache, must-revalidate')
        );
        header('Content-Length: '.(string) filesize($candidate));

        readfile($candidate);
        exit;
    }
}

// Static files lain di public/ (favicon, robots.txt, gambar) ditangani web server / PHP built-in server.

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
