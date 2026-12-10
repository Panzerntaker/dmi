> STATUS: ARSIP historis (pra-Laravel-port). Sumber kebenaran kini: audit_dmi/watch-log.md + audit/TODO100.md + audit/round*.md di repo ini. Isi di bawah dipertahankan sebagai jejak, JANGAN jadikan acuan operasional.

# Deploy dmi (Laravel 12 + React) → STB 100.79.26.53

- repo `Panzerntaker/dmi` branch `main` = frontend React/Vite ONLY (no composer.json/artisan); branch `feat/laravel-vps` = Laravel 12 + Sanctum | GitHub API trees + branches
- local clone `/home/hansa/Documents/projekt/dharma-masagi-web` = feat/laravel-vps, clean, node v26.7.0, php 8.3.6 | git status empty
- STB `stb-print` 100.79.26.53: Armbian 26.11 bookworm, aarch64, 4 core, 1792 MB RAM (1422 avail), / 6.0G 3.7G free | ssh root key auth OK
- STB listening: 22, 631 (cupsd), 111, 53, tailscaled only. php/nginx/composer/node/sqlite/mysql ALL MISSING | ss -tlnp
- plan: build dist on fihserver, sqlite instead of mysql (RAM), nginx :80, php8.2-fpm (bookworm)
- Repo dmi `main` = frontend React/Vite saja; branch `feat/laravel-vps` = Laravel 12 + Sanctum | GitHub API
- STB terpasang: nginx 1.22.1, php8.2.36 (fpm), sqlite 3.40, composer 2.11.3, kode di /var/www/dharmasagi | dpkg+command -v
- Migrasi + seed OK: programs=6, users=1, certificates=2 | artisan tinker
- Porting Laravel murni: routes/web.php (Blade), Web\SiteController/AuthController/AdminController/RegistrationController/InquiryController, config/dmi.php, public/css/dmi.css (23 KB), 13 blade view | file list
- HTTP terukur: / /katalog /katalog/bi-analyst /verifikasi /kontak /masuk = 200; /admin = 302 | curl -w
- Form: POST /kontak & /daftar = 302 + baris DB tersimpan; PATCH admin/pendaftaran = confirmed | curl + tinker
- Render tanpa JS: scripts=0, 6 kartu program, 6 personel, 14 mitra, font DM Sans aktif | browser DOM
- Gotcha: opcache.validate_timestamps=0 menyajikan kode lama (404 semua route) -> set 1; rsync database.sqlite menimpa DB server -> exclude
