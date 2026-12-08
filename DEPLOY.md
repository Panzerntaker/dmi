# Deploy ke VPS 1-2 GB RAM / 10 GB Storage

Aplikasi **Laravel 12 (PHP 8.3) + Sanctum** dengan seluruh halaman dirender server (Blade). **Tidak ada proses build frontend**: aset statis sudah ada di `public/css`, `public/js`, dan `public/images`, sedangkan unggahan pengguna dilayani lewat symlink `public/storage`. API tersedia di `/api` pada origin yang sama, jadi tidak ada CORS dan tidak perlu domain terpisah.

Target: Ubuntu 22.04/24.04, 1 vCPU, 1-2 GB RAM, 10 GB disk.

---

## 0. Ringkasan kebutuhan

| Komponen | Versi | Catatan |
|---|---|---|
| PHP | 8.3+ (PHP 8.2 sudah EOL 31 Des 2026) | ekstensi: `ctype fileinfo json mbstring openssl pdo pdo_mysql tokenizer xml curl bcmath` |
| Composer | 2.x | `--no-dev` saat produksi |
| MySQL / MariaDB | 8.0+ / 10.6+ | SQLite didukung untuk uji lokal |
| Nginx | 1.18+ | konfigurasi: [`deploy/nginx.conf`](../deploy/nginx.conf) |

Pemakaian memori **terukur** (bukan perkiraan; diukur dengan `docker stats` pada
MySQL 8.0.46 / MariaDB 10.6.28, steady state setelah boot):

| Komponen | RAM |
|---|---|
| `nginx` | ~40 MB |
| `php-fpm` (`pm.max_children=4`) | ~180 MB |
| `mysqld` — MySQL 8 default install | **~458 MB** |
| `mysqld` — MySQL 8 + tuning di bawah | **~128 MB** |
| `mysqld` — MariaDB 10.6 default | **~74 MB** |
| SQLite | 0 MB (tanpa proses) |

Total dengan MySQL 8 tuned: **~350 MB** — aman di 1 GB, lapang di 2 GB.
Tanpa tuning, MySQL 8 sendirian memakan ~458 MB (hampir separuh RAM 1 GB).

Jejak disk `datadir`: MySQL 8 ~168 MB, MariaDB ~151 MB, SQLite 272 KB.
Hampir seluruhnya overhead tetap — database aplikasi ini hanya ~2,5 MB.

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

### Tuning MySQL/MariaDB untuk 1-2 GB RAM

Edit `/etc/mysql/mysql.conf.d/mysqld.cnf`:

```ini
[mysqld]
# Biaya terbesar di MySQL 8 BUKAN buffer pool, melainkan performance_schema.
# Terukur: mematikannya memangkas RSS dari ~458 MB menjadi ~128 MB.
performance_schema      = OFF

innodb_buffer_pool_size = 128M
innodb_log_file_size    = 32M
max_connections         = 30
table_open_cache        = 200
```

```bash
sudo systemctl restart mysql
sudo systemctl status mysql --no-pager
```

**Catatan hasil ukur:** menurunkan buffer pool dari 128M ke 64M hanya
menghemat ~5 MB RSS (buffer pool dialokasikan bertahap, dan data aplikasi ini
hanya ~2,5 MB sehingga tidak pernah terisi penuh). Selisih besar ada di
`performance_schema`. Jadi: matikan `performance_schema`, dan 128M buffer pool
sudah lebih dari cukup.

Bila memakai **MariaDB**, RSS bawaan hanya ~74 MB sehingga tuning ini opsional —
tetap disarankan mematikan `performance_schema` untuk menghemat ~50 MB lagi.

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

## 5. Install dependency & siapkan basis data

```bash
composer install --no-dev --optimize-autoloader --no-interaction

php artisan migrate --force
php artisan db:seed --force          # admin (dari env) + program + sertifikat
```

`database/seed-data/*.json` adalah sumber tunggal seed program & sertifikat. Seed aman dijalankan ulang: seeder memakai `updateOrInsert`.

## 6. Permission

```bash
sudo chown -R "$USER":www-data storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod 775 {} \;
sudo find storage bootstrap/cache -type f -exec chmod 664 {} \;
sudo chmod 640 .env

# Unggahan logo mitra: FPM (www-data) harus bisa menulis, dan URL publiknya
# butuh symlink public/storage -> storage/app/public.
php artisan storage:link
sudo mkdir -p storage/app/public/partners
sudo chown -R www-data:www-data storage/app/public/partners
sudo chmod 775 storage/app/public/partners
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
| `404` di `/` | docroot bukan `public/` | arahkan `root` nginx ke `/var/www/dharmasagi/public` |
| Logo mitra 404 | `public/storage` belum ada | `php artisan storage:link` |
| `419`/CSRF | request membawa cookie session | pakai header `Authorization: Bearer <token>` |
| `503` saat seeding besar | RAM habis | naikkan sementara `pm.max_children`, atau seed program saja |
| Admin tidak bisa masuk | `admins` kosong / role salah | `php artisan db:seed --class=AdminSeeder --force` |
| Email verifikasi tak terkirim | `MAIL_MAILER=log` | isi SMTP; dengan `log` akun otomatis terverifikasi |
