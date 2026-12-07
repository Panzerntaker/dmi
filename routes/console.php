<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kembalikan kursi dari hold yang kedaluwarsa. Dijalankan tiap 5 menit:
// cukup rapat agar kuota tidak "menggantung" lama, cukup jarang agar tidak
// membebani STB.
//
// JANGAN pakai ->runInBackground(): unit systemd di sini Type=oneshot dengan
// KillMode=control-group, jadi begitu `schedule:run` selesai systemd membunuh
// SELURUH cgroup — anak latar ikut mati sebelum sempat memanggil
// `schedule:finish`. Mutex `withoutOverlapping` lalu tertinggal terkunci
// sampai TTL-nya habis, dan task ini berhenti total tanpa error apa pun
// (terbukti: hold kedaluwarsa sejak 11:31 UTC tidak pernah dilepas).
// Perintah ini selesai dalam ~20 ms, jadi jalankan inline.
Schedule::command('registrations:expire-holds')
    ->everyFiveMinutes()
    // TTL mutex pendek: kalau proses mati di tengah jalan, kunci hilang
    // sendiri dalam 10 menit, bukan menggantung sehari.
    ->withoutOverlapping(10);
