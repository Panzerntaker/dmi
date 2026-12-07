# Deploy ke VPS 1-2 GB RAM / 10 GB Storage

Backend **Laravel 12 (PHP 8.3) + Sanctum**, frontend **React 19 + Vite** disajikan dari `public/dist` pada domain yang sama. API tersedia di `/api` (`VITE_API_BASE_URL=/api`), jadi tidak ada CORS dan tidak perlu domain terpisah.

Target: Ubuntu 22.04/24.04, 1 vCPU, 1-2 GB RAM, 10 GB disk.

---

## 0. Ringkasan kebutuhan

| Komponen | Versi | Catatan |
|---|---|---|
| PHP | 8.3+ (PHP 8.2 sudah EOL 31 Des 2026) | ekstensi: `ctype fileinfo json mbstring openssl pdo pdo_mysql tokenizer xml curl bcmath` |
| Composer | 2.x | `--no-dev` saat produksi |
| MySQL / MariaDB | 8.0+ / 10.6+ | SQLite didukung untuk uji lokal |
| Node.js | 20+ | hanya untuk `npm ci && npm run build` (tidak dipakai di runtime) |
| Nginx | 1.18+ | konfigurasi: [`deploy/nginx.conf`](../deploy/nginx.conf) |

Perkiraan pemakaian memori: `nginx` ~40 MB, `php-fpm` (2 worker, `pm.max_children=4`) ~180 MB, `mysqld` (tuned) ~180 MB. Total stabil di bawah 500 MB; sisa RAM dipakai page cache.

---

## 1. Paket sistem

```bash
sudo apt update
sudo apt install -y nginx mysql-server unzip curl git \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml \
  php8.3-curl php8.3-bcmath php8.3-zip php8.3-gd
# Node 20 (untuk build frontend)
curl -fsSL https://deb.nodesource.com/setup_20.x | sudo -E bash -
sudo apt install -y nodejs
```

## 2. Ambil kode

```bash
sudo mkdir -p /var/www && sudo chown -R "$USER":www-data /var/www
git clone https://github.com/Panzerntaker/dmi.git /var/www/dharmasagi
cd /var/www/dharmasagi
git checkout feat/laravel-vps   # branch Laravel
```

## 3. Database

```bash
sudo mysql -e "CREATE DATABASE dharmasagi_tuk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysql -e "CREATE USER 'dharmasagi'@'localhost' IDENTIFIED BY 'GANTI_PASSWORD_KUAT';"
sudo mysql -e "GRANT ALL PRIVILEGES ON dharmasagi_tuk.* TO 'dharmasagi'@'localhost'; FLUSH PRIVILEGES;"
```

### Tuning MariaDB/MySQL untuk 1 GB RAM

Edit `/etc/mysql/mysql.conf.d/mysqld.cnf`:

```ini
[mysqld]
innodb_buffer_pool_size = 128M
innodb_log_file_size    = 32M
max_connections         = 30
performance_schema      = OFF
table_open_cache        = 200
```

```bash
sudo systemctl restart mysql
```

## 4. Konfigurasi aplikasi

```bash
cp .env.example .env
nano .env
```

Isi wajib:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://dharmasagi.example.com
DB_DATABASE=dharmasagi_tuk
DB_USERNAME=dharmasagi
DB_PASSWORD=GANTI_PASSWORD_KUAT
ADMIN_EMAIL=admin@domain-anda.id
ADMIN_PASSWORD=Minimal8Karakter!
HASH_DRIVER=bcrypt          # 1 GB RAM: hemat memori vs argon2id
MAIL_MAILER=smtp            # "log" = verifikasi email dimatikan (akun langsung terverifikasi)
```

Generate kunci:

```bash
php artisan key:generate
```

## 5. Install dependency & build frontend

```bash
composer install --no-dev --optimize-autoloader --no-interaction

# Frontend (butuh Node; hasil masuk public/dist)
npm ci
VITE_API_BASE_URL=/api npm run build

php artisan migrate --force
php artisan db:seed --force          # admin (dari env) + program + sertifikat
```

`database/seed-data/*.json` adalah sumber tunggal seed program & sertifikat (diturunkan dari `src/data/seedData.ts`). Seed aman dijalankan ulang: seeder memakai `updateOrInsert`.

## 6. Permission

```bash
sudo chown -R "$USER":www-data storage bootstrap/cache public/dist
sudo find storage bootstrap/cache -type d -exec chmod 775 {} \;
sudo find storage bootstrap/cache -type f -exec chmod 664 {} \;
sudo chmod 640 .env
```

## 7. Nginx

```bash
sudo cp deploy/nginx.conf /etc/nginx/sites-available/dharmasagi
# ganti domain + jalur root + versi PHP-FPM di file tersebut
sudo ln -s /etc/nginx/sites-available/dharmasagi /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

TLS:

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo mkdir -p /var/www/certbot
sudo certbot --nginx -d dharmasagi.example.com
```

## 8. PHP-FPM untuk RAM kecil

Edit `/etc/php/8.3/fpm/pool.d/www.conf`:

```ini
pm = dynamic
pm.max_children = 4
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 500
```

```bash
sudo systemctl restart php8.3-fpm
```

## 9. Optimasi produksi Laravel

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan optimize
```

Cache driver `file` (bukan Redis) agar tidak menambah proses. Queue driver `database`; jalankan worker ringan bila diperlukan:

```bash
php artisan queue:work --sleep=3 --tries=2 --max-time=3600
```

Satukan dengan systemd (opsional) atau cron `schedule:run`:

```cron
* * * * * cd /var/www/dharmasagi && php artisan schedule:run >> /dev/null 2>&1
```

## 10. Verifikasi

```bash
curl -s -o /dev/null -w "root=%{http_code}\n"  https://dharmasagi.example.com/
curl -s -o /dev/null -w "api=%{http_code}\n"   -H 'Accept: application/json' https://dharmasagi.example.com/api/programs
curl -s -o /dev/null -w "cert=%{http_code}\n"  https://dharmasagi.example.com/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA
```

Cek header keamanan:

```bash
curl -sI https://dharmasagi.example.com/ | grep -iE "content-security|x-frame|strict-transport|referrer"
```

## 11. Alur rilis berikutnya

```bash
cd /var/www/dharmasagi
git pull origin feat/laravel-vps
composer install --no-dev --optimize-autoloader
npm ci
VITE_API_BASE_URL=/api npm run build
php artisan migrate --force
php artisan optimize
sudo systemctl reload php8.3-fpm nginx
```

---

## Perilaku keamanan server (jangan dilonggarkan)

1. `totalPrice` **selalu** dihitung ulang dari `programs.price`; nilai dari klien diabaikan (`ProgramPricingService`).
2. `status` pendaftaran baru **selalu** `pending`, `inquiries` **selalu** `new`; nilai kiriman klien diabaikan.
3. `userId` (`registrations.user_uid`) dan `issuedByUid` diambil dari user Sanctum yang login, bukan dari body.
4. `regCode`, `id` inquiry, label tanggal sertifikat dibuat server (`IdentifierService`).
5. Kuota `seats` didekrementasi dalam `DB::transaction` + `lockForUpdate()`; batch penuh -> HTTP 422 dan rollback (`SeatQuotaService`).
6. Endpoint admin butuh **dua** syarat: `role = admin` **dan** baris di tabel `admins` (`EnsureAdmin`).
7. Rate limit: `auth` 10/menit per IP + 5/menit per email, `public-forms` 6/menit, `api` 120/menit per user; ditambah `limit_req` di nginx.
8. Pencabutan admin menghapus baris `admins`, menurunkan `role`, dan mencabut seluruh token aktifnya.
9. `security headers` (CSP, HSTS, nosniff, frame-ancestors, dll.) dipasang `SecurityHeaders` dan nginx.
10. Frontend: saat `VITE_API_BASE_URL` terisi, tab **Uji Admin** dan fallback seed dummy dimatikan total.

## Backup

```bash
# Harian 02.00, retensi 7 hari (data kecil, hemat 10 GB disk)
mysqldump --single-transaction dharmasagi_tuk | gzip > /var/backups/dmi-$(date +%F).sql.gz
find /var/backups -name 'dmi-*.sql.gz' -mtime +7 -delete
```

## Troubleshooting

| Gejala | Penyebab umum | Tindakan |
|---|---|---|
| `404` di `/` | `public/dist` belum dibangun | `VITE_API_BASE_URL=/api npm run build` |
| Aset 404 setelah rilis | cache nginx / hash berubah | `npm run build`, reload nginx, hard-refresh |
| `419`/CSRF | request membawa cookie session | pakai header `Authorization: Bearer <token>` |
| `503` saat seeding besar | RAM habis | naikkan sementara `pm.max_children`, atau seed program saja |
| Admin tidak bisa masuk | `admins` kosong / role salah | `php artisan db:seed --class=AdminSeeder --force` |
| Email verifikasi tak terkirim | `MAIL_MAILER=log` | isi SMTP; dengan `log` akun otomatis terverifikasi |
