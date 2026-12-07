<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kembalikan kursi dari hold yang kedaluwarsa. Dijalankan tiap 5 menit:
// cukup rapat agar kuota tidak "menggantung" lama, cukup jarang agar tidak
// membebani STB. `withoutOverlapping` mencegah tumpang tindih bila proses
// sebelumnya belum selesai pada perangkat lambat.
Schedule::command('registrations:expire-holds')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();
