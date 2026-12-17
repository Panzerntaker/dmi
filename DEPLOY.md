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
  php8.3-curl php8.3-bcmath php8.3-zip php8.3-gd php8.3-intl
# php8.3-intl: defense in depth untuk Normalizer/Transliterator di
# LoginLockout::normalizeEmail (pelipatan aksen kunci lockout). Kode TIDAK
# bergantung padanya — tabel PHP murni selalu jalan, sudah ada —
# tapi pasang agar jalur utama aktif dan konsisten di semua host.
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
sudo mysql -e "CREATE DATABASE dharmasagi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysql -e "CREATE USER 'dmi_app'@'127.0.0.1' IDENTIFIED BY 'GANTI_PASSWORD_KUAT';"
sudo mysql -e "GRANT ALL PRIVILEGES ON dharmasagi.* TO 'dmi_app'@'127.0.0.1'; FLUSH PRIVILEGES;""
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
DB_DATABASE=dharmasagi
DB_USERNAME=dmi_app
DB_PASSWORD=GANTI_PASSWORD_KUAT
ADMIN_EMAIL=admin@domain-anda.id
ADMIN_PASSWORD=Minimal8Karakter!
HASH_DRIVER=bcrypt          # 1 GB RAM: hemat memori vs argon2id
MAIL_MAILER=smtp            # "log" = tidak ada email keluar; reset/verifikasi jujur dinonaktifkan
MAIL_HOST=smtp-relay.brevo.com   # atau smtp.resend.com
MAIL_PORT=587
MAIL_SCHEME=smtp
MAIL_USERNAME=<SMTP login provider>
MAIL_PASSWORD=<SMTP key provider>   # Brevo: SMTP key (BUKAN API key); Resend: API key
MAIL_TIMEOUT=10
MAIL_DAILY_BUDGET=90
MAIL_FROM_ADDRESS=no-reply@domain-anda.id   # WAJIB domain terverifikasi provider
```

### Email: satu mailer SMTP, provider-agnostic

Keputusan Hans (9 Des): **Brevo = target utama**, **Resend = alternatif
setara**. Keduanya lewat SMTP dan hanya **satu** yang aktif pada satu waktu.
Konfigurasi tidak menyebut provider: mengganti provider cukup mengubah `MAIL_*`
di `.env` server, tidak ada kode yang berubah.

| Hal | Brevo | Resend |
|---|---|---|
| `MAIL_HOST` | `smtp-relay.brevo.com` | `smtp.resend.com` |
| `MAIL_USERNAME` | login SMTP Brevo | `resend` |
| `MAIL_PASSWORD` | **SMTP key** (bukan API key) | API key Resend |
| Kuota | 300/hari (reset harian) | 3.000/bulan, keras 100/hari |
| Domain | DKIM/DMARC di Brevo | SPF/DKIM di Resend |

Transport native `MAIL_MAILER=resend` **tidak** dipakai: paket
`resend/resend-laravel` tidak ada di `composer.json`. Jalurnya SMTP.

Langkah yang harus diselesaikan Hans di dashboard provider (bukan di repo):

1. Verifikasi domain pengirim (mis. `dharmasagi.id`): record **SPF**, **DKIM**,
   dan **DMARC** (`_dmarc` TXT `v=DMARC1; p=none; rua=mailto:...`) supaya Gmail
   tidak menaruh email di spam.
2. Pastikan `MAIL_FROM_ADDRESS` memakai domain itu. **Jangan** `@gmail.com`:
   SPF/DKIM domain gmail.com tidak akan cocok dengan server kita.
3. Simpan kredensial di `.env` server saja: `chmod 640`, `root:www-data`,
   jangan pernah masuk repo, chat, log, atau laporan.

**Failover `smtp -> log` sudah dihapus** (`config/mail.php`: daftar mailers
failover dikosongkan). Alasannya: kegagalan SMTP berubah menjadi email yang
ditelan log — dan karena `LOG_LEVEL=warning` sementara `LogTransport` menulis di
level `debug`, isinya bahkan tidak tercatat. Pengguna melihat "tautan terkirim"
padahal tidak ada apa pun.

Setelah `MAIL_*` terisi, `mail.delivery_configured` menjadi `true` dengan
sendirinya (`config/mail.php` memeriksa host + username + password + From bukan
domain surel gratis; **tidak** menyebut nama provider) sehingga
`passwordResetAvailable` ikut `true`. Tidak ada kode yang perlu diubah.

`MAIL_DAILY_BUDGET` (default 90) adalah penghitung global per hari di
`App\Support\MailBudget` — pengaman batas keras 100/hari, karena throttle per
IP/email tidak mencegah satu akun terdaftar menghabiskan kuota (~1 email/menit).
Saat anggaran habis, pengiriman dilewati dan UI menyatakan tidak tersedia.

Konsekuensi bila belum diisi: reset kata sandi mandiri tetap mati dan aplikasi
mengatakannya terus terang. Pemulihan akun lewat `POST /admin/akses/sandi` (panel admin; hanya Super Admin, wajib `current_password` step-up, tercatat di audit_logs tanpa kata sandi; target ditandai `must_change_password` dan wajib mengganti di `/akun/sandi`).

### APP_URL wajib domain publik

`auth.resets.url` dibangun dari `APP_URL`, **bukan** dari header `Host`
permintaan (header itu dikendalikan klien sehingga tautan reset bisa dibelokkan
ke domain penyerang). Bila `APP_URL` masih IP privat/loopback, aplikasi
menyatakan `passwordResetAvailable=false` dan tidak membuat token reset.
Domain From provider dan host `APP_URL` tidak wajib sama, tetapi sebaiknya satu
domain agar tautan dan pengirim email konsisten.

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

`database/seed-data/*.json` adalah sumber tunggal seed program & sertifikat. Seed aman dijalankan ulang: seeder memakai `updateOrInsert` — **tetapi di production seeder katalog (Programs/Certificates/Partners) menolak jalan kecuali `ALLOW_PROD_SEED=true`** (TODO100 #76): tanpa opt-in itu, seed ulang deploy menimpa perubahan katalog yang dibuat admin di panel (judul/harga/logo/holder). Untuk bootstrap server kosong: set `ALLOW_PROD_SEED=true`, jalankan `db:seed --force`, lalu matikan lagi. AdminSeeder tidak ikut dijaga (idempoten + teraudit).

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

Cache store `database` (`CACHE_STORE=database`; tabel `cache`/`cache_locks`
di migrasi `0001_01_01_000001`) agar tidak menambah proses Redis. Bukan
`file`: `FileStore::increment()` adalah read-modify-write tanpa kunci,
sehingga penghitung `LoginLockout`/verification bisa kehilangan update
(TODO100 #10). Sesi tetap `file` di SQLite.

**Queue: worker systemd `dmi-queue-worker`** (`deploy/dmi-queue-worker.service`:
`php artisan queue:work database --sleep=3 --tries=3 --timeout=60
--max-time=3600`, `Restart=always`, `MemoryMax=192M`, user `www-data`).
Pasang sekali: `sudo cp deploy/dmi-queue-worker.service /etc/systemd/system/`,
`sudo systemctl daemon-reload && sudo systemctl enable --now dmi-queue-worker`,
setelah `QUEUE_CONNECTION=database`. Kedua email transaksional (reset kata
sandi + verifikasi email) diantrekan eksplisit `->onConnection('database')`
dari request (SMTP disentuh worker, bukan request), dengan fallback berikut
bila worker belum aktif: job menumpuk di tabel `jobs` sampai worker jalan.

`MAIL_TIMEOUT=10` menjaga satu koneksi SMTP yang menggantung tidak menahan
worker terlalu lama. `--timeout=60` wajib < `retry_after` (90) di
`config/queue.php`. Smoke-test satu reset end-to-end **sebelum**
mengaktifkannya di jam sibuk. Jangan mengaktifkan worker diam-diam.
Verifikasi: `systemctl status dmi-queue-worker`, `journalctl -u dmi-queue-worker`,
`php artisan queue:monitor`, `DB::table('jobs')->count()` menuju 0.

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

Server **tidak punya `.git`** — kode dikirim dengan rsync dari laptop. Jangan
`git pull` di server. Gunakan skrip repo:

```bash
./deploy/deploy.sh --check    # lihat selisih dulu, tanpa menulis
./deploy/deploy.sh            # deploy HEAD
```

Yang dilakukan skrip (dan tidak boleh dilakukan manual):

1. gate `php artisan test` — suite merah membatalkan deploy
   (`--skip-tests` hanya untuk darurat);
2. `git archive <ref>` sebagai sumber, jadi perubahan yang belum di-commit
   tidak ikut terbang (checkout dipakai bersama);
3. `rsync -rlptDc --no-owner --no-group` — tanpa itu berkas menjadi
   `UNKNOWN:UNKNOWN` dan `bootstrap/cache` tak bisa ditulis;
4. `chown -R root:root` lalu `.env` disetel `root:www-data 640`; `storage`,
   `bootstrap/cache`, `database` diserahkan ke `www-data`;
5. menghapus `tests/`, `phpunit.xml`, `.phpunit.result.cache` basi di server;
6. `migrate --force` + `optimize:clear`;
7. `systemctl reload php8.3-fpm` — WAJIB, karena pool menyetel
   `opcache.validate_timestamps=0`;
8. smoke `GET /` dan `GET /api/programs`, lalu menulis
   `storage/app/deployed-commit`.

Perubahan dependensi: `--exclude=/vendor/` berarti `composer.lock` yang berubah
TIDAK ikut terpasang. Bila lock berubah, jalankan
`composer install --no-dev --optimize-autoloader` di server secara sadar dan
catat di laporan rilis.

Konfigurasi nginx: `deploy/nginx.conf` disalin manual ke
`/etc/nginx/sites-available/dharmasagi`, dan
`/etc/nginx/sites-enabled/dharmasagi` **harus tetap symlink** ke berkas itu.
Saat ini sempat berupa berkas biasa sehingga mengedit `sites-available` tidak
berpengaruh — pastikan `test -L /etc/nginx/sites-enabled/dharmasagi` benar
sebelum menyimpulkan "nginx tidak sinkron".

---

## Runbook insiden email (TODO100 #91, wave-11)

Satu mailer SMTP aktif pada satu waktu: Brevo (`smtp-relay.brevo.com`, `MAIL_USERNAME` = login SMTP, `MAIL_PASSWORD` = **SMTP key, bukan API key**) atau Resend (`smtp.resend.com`, username `resend`, password = API key). Konfigurasi provider-agnostic di `config/mail.php` dan `.env.example`; transport native `resend` tidak dipakai (paket tidak ada di `composer.json`). Kredensial hanya di `.env` server (`chmod 640`, `root:www-data`) — jangan pernah masuk repo, chat, log, atau laporan.

Perintah baca cepat (semua lewat tinker di server):

```bash
cd /var/www/dharmasagi && php artisan tinker
config('mail.delivery_configured')              # bool: mailer nyata + kredensial lengkap + From bukan domain gratis
config('dmi.mail_daily_budget')                 # dari MAIL_DAILY_BUDGET (config/dmi.php)
$b = app(\App\Support\MailBudget::class); $b->used(); $b->remaining(); $b->limit();
(new \App\Support\PasswordResetAvailability)->reason()   # '' bila reset tersedia; kalimat alasan bila tidak
DB::table('jobs')->count()                      # antrean menunggu worker
```

Setelah mengubah `.env`: `php artisan config:clear`, lalu `php artisan config:cache` bila konfigurasi di-cache (§9), kemudian `sudo systemctl reload php8.3-fpm` (`opcache.validate_timestamps=0`).

Catatan arsitektur: forgot-password dan verifikasi register **mengantrekan job ke koneksi `database`** (`dispatch(...)->onConnection('database')` di kedua `AuthController`). Token reset dan email dibuat saat worker mengambil job; tanpa worker, job menumpuk di tabel `jobs`.

### A. Budget harian habis

- **Gejala.** Forgot membalas pesan reset belum tersedia / `passwordResetAvailable=false` (API) padahal SMTP terkonfigurasi; email verifikasi register ikut berhenti. Satu jatah bersama di `App\Support\MailBudget` (`app/Support/MailBudget.php`, kunci `mail-budget:Y-m-d`) dipakai reset + verifikasi. Tidak ada baris `password_reset_tokens` baru dan tidak ada job baru.
- **Cek.** `$b->used()` / `$b->remaining()` / `$b->limit()` via tinker. Kunci per tanggal aplikasi (timezone aplikasi UTC, `.env.example`), jadi jatah pulih saat tanggal UTC berganti.
- **Tindakan.**
  1. Akun mendesak: setel sandi sementara lewat panel admin `POST /admin/akses/sandi` (`routes/web.php`, `AdminAccessController::setTemporaryPassword`, teraudit di `audit_logs` tanpa kata sandi; hanya Super Admin dan wajib `current_password`; pengguna wajib menggantinya di `/akun/sandi`) — jangan menunggu budget.
  2. Naikkan `MAIL_DAILY_BUDGET` di `.env` server **hanya di bawah batas keras provider** (Resend keras 100/hari — default 90 adalah margin pengaman; Brevo free 300/hari), lalu `config:clear`/`config:cache` + reload FPM.
  3. Pintasan darurat terakhir (menghapus pengaman, jangan rutin): `Cache::forget(app(\App\Support\MailBudget::class)->key())` via tinker, lalu pantau dashboard provider.
  4. Akar penyebab tersembunyi: reservasi hanya di-*refund* saat job diproses. Tanpa worker, percobaan menahan jatah sampai job diambil — periksa antrean `jobs` dan aktifkan worker (D.4).

### B. Rotasi key Brevo/Resend (tanpa downtime berarti)

Prinsip: key baru dibuat dan hidup berdampingan; key lama dicabut terakhir. Tidak ada perubahan kode — hanya `MAIL_*` di `.env` server.

1. Buat key baru di dashboard provider **tanpa mencabut yang lama**. Brevo: SMTP key dari Settings > SMTP & API > SMTP (`.env.example`). Resend: API key baru (`MAIL_USERNAME=resend` tetap).
2. Bila pindah provider, ganti juga `MAIL_HOST`/`MAIL_USERNAME` dan pastikan domain `MAIL_FROM_ADDRESS` sudah terverifikasi di provider tujuan **sebelum** switch. Tujuan Resend: jangan naikkan `MAIL_DAILY_BUDGET` di atas 100.
3. Edit `.env` server → `php artisan config:clear` (+ `config:cache`) → `sudo systemctl reload php8.3-fpm`.
4. Smoke test: minta reset untuk akun admin sendiri end-to-end (skenario D). Email tinker `Mail::raw(...)` **melewati MailBudget** (penghitung hanya di jalur auth) — pakai sekali saja ke inbox sendiri.
5. Setelah smoke lolos, cabut key lama di dashboard provider.

### C. Bounce / deliverability (masuk spam atau ditolak)

- **Gejala.** Dashboard provider melaporkan bounce/complaint, atau email sampai tetapi masuk spam.
- **Cek.**
  1. Pengirim: `MAIL_FROM_ADDRESS` memakai domain terverifikasi provider — bukan domain surel gratis (ditolak `delivery_configured` di `config/mail.php`) dan bukan placeholder `example`.
  2. DNS dengan nilai **persis dari dashboard provider**: SPF di domain pengirim, DKIM pada selector provider, DMARC `_dmarc` TXT: `php -r "print_r(dns_get_record('DOMAIN', DNS_TXT));"` — ulangi untuk selector DKIM dan `_dmarc`.
  3. Dashboard provider: domain verified? Baca event bounce/complaint + kode 5xx. `storage/logs/laravel-*.log` untuk penolakan SMTP saat kirim.
- **Tindakan.** Perbaiki record DNS persis dari dashboard, tunggu propagasi, uji ulang ke Gmail dan satu domain korporat. Aplikasi ini tidak punya handler bounce/webhook — sumber kebenaran bounce adalah dashboard provider.

### D. Reset password tidak sampai — urutan diagnosa

Pesan UI seragam secara desain (anti-enumerasi); diagnosa dari sinyal server, berurutan:

1. **Kirim bisa tidak?** `config('mail.delivery_configured')` via tinker. Bila `false`, periksa `.env`: `MAIL_MAILER=smtp` (bukan `log`/`array`/`failover`), `MAIL_HOST`/`MAIL_USERNAME`/`MAIL_PASSWORD` terisi, `MAIL_FROM_ADDRESS` bukan domain gratis. Alasan tiap syarat tertulis di komentar blok `delivery_configured` pada `config/mail.php`.
2. **Tautan publik?** `(new \App\Support\PasswordResetAvailability)->reason()` via tinker — kosong berarti tersedia. Pesan "`APP_URL` belum memakai domain publik" berarti host berupa IP/`localhost`/`.local`/`.internal` — semua IP ditolak. Perbaiki `APP_URL` ke domain publik.
3. **Budget?** `$b->remaining()` = 0 berarti reservasi ditolak: tidak ada token dan tidak ada job (skenario A).
4. **Worker jalan?** `DB::table('jobs')->count()` yang naik tanpa pengiriman = tidak ada worker. Cek `systemctl list-units | grep -i queue`. Bila belum ada: pasang unit `dmi-queue-worker` (`deploy/dmi-queue-worker.service`: `queue:work database --sleep=3 --tries=3 --timeout=60 --max-time=3600`), pastikan `QUEUE_CONNECTION=database`, smoke-test satu reset end-to-end **sebelum** jam sibuk. Pantau dengan `php artisan queue:monitor`.
5. **Token dibuat?** Bila worker jalan, periksa `DB::table('password_reset_tokens')->where('email', '...')->exists()`. Tidak ada baris padahal job terproses: broker men-throttle pengiriman ulang diam-diam — tunggu sebelum meminta ulang.
6. **SMTP/provider?** Cari exception di `storage/logs/laravel-*.log`; di dashboard provider pastikan event diterima (bukan bounce/spam — skenario C).
7. **Sisi penerima.** Folder spam/promotions dan ejaan alamat.
8. **Fallback.** `POST /admin/akses/sandi` (hanya Super Admin, wajib `current_password`) untuk setel sandi sementara — tercatat di `audit_logs` tanpa kata sandi; target wajib mengganti di `/akun/sandi`.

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
10. Frontend: tidak ada build Vite di repo ini (SPA lama sudah dihapus); halaman dirender Blade + aset `public/js`/`public/css`.

## Backup

```bash
# Satu-satunya prosedur backup: skrip terenkripsi + MANIFEST (MARIA-P2-5).
# Jadwal harian 02:30 WIB via dmi-backup.timer; retensi 14 hari.
/usr/local/bin/dmi-backup.sh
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

## Cutover SQLite → MariaDB (TODO100 wave-14, STB Armbian)

> Status 2026-12-11: **persiapan repo + verifikasi lokal LULUS; STB produksi
> BELUM di-cutover.** Eksekusi cutover = keputusan + jendela maintenance Hans.

Prasyarat (semuanya sudah ada di repo):
- `deploy/mariadb-stb.cnf` — tuning STB 1,8 GB (buffer pool 64M, connections 30);
- perintah `dmi:migrate-sqlite-to-mariadb` (chunked 500, FK-safe, fail-closed);
- `deploy/dmi-backup.sh` dua jalur (mariadb-dump/mysqldump vs sqlite3 .backup);
- suite penuh terverifikasi di MariaDB 10.11 nyata (`./deploy/verify-mysql.sh mariadb`).

### 1. Pasang paket di STB (sekali)

```bash
sudo apt update && sudo apt install -y mariadb-server php8.3-mysql
# Satu nama kanonik: 99-dmi-stb.cnf (dibaca paling akhir -> menang).
# Hapus nama lain supaya tidak ada dua berkas .cnf yang bertabrakan urutan
# alfabet; STB lama memakai 99-dmi-stb.cnf berisi nilai usang
# (max_connections=30, innodb_lock_wait_timeout=50).
sudo rm -f /etc/mysql/mariadb.conf.d/60-dmi-stb.cnf
sudo install -m 644 deploy/mariadb-stb.cnf /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf
sudo systemctl restart mariadb
# Wajib: 40 | 20 | +00:00. Sesi lama tidak ikut berubah — klien yang sudah
# terhubung membawa zona lamanya sampai reconnect.
sudo mariadb -N -B -e 'SELECT @@max_connections, @@innodb_lock_wait_timeout, @@time_zone'
ss -ltnp | grep 3306        # wajib 127.0.0.1:3306 saja (bind loopback di cnf)
php8.3 -m | grep pdo_mysql  # wajib tercantum; bila kosong pasang php8.3-mysql
php8.3 -m | grep intl        # opsional: lockout pakai tabel PHP murni, tapi
                             # tanpa intl, NFKC IdentifierService jadi no-op
```

### 2. Database + user least-privilege

Dua identitas terpisah: `dmi_app` (runtime aplikasi, tanpa DROP/CREATE/GRANT)
dan `dmi_backup` (khusus dump; hanya SELECT + LOCK TABLES). Password tidak
pernah ditulis di repo/chat — hanya di STB `.env` dan
`/etc/dmi-backup.my.cnf` (mode 600).

```sql
CREATE DATABASE dharmasagi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dmi_app'@'127.0.0.1' IDENTIFIED BY '<password-app>';
CREATE USER 'dmi_backup'@'127.0.0.1' IDENTIFIED BY '<password-backup>';
GRANT ALL PRIVILEGES ON dharmasagi.* TO 'dmi_app'@'127.0.0.1';  -- MARIA P2-5: termasuk DDL, wajib agar `artisan migrate` jalan (live diverifikasi ALL)
GRANT SELECT, LOCK TABLES ON dharmasagi.* TO 'dmi_backup'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 3. Skema target + salin data (dalam maintenance)

```bash
cd /var/www/dharmasagi
sudo -u www-data php8.3 artisan down
# arahkan sesi perintah ini ke DB target kosong lalu migrasi:
DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_DATABASE=dharmasagi \
  DB_USERNAME=dmi_app DB_PASSWORD='...' php8.3 artisan migrate --force
php8.3 artisan dmi:migrate-sqlite-to-mariadb --dry-run
php8.3 artisan dmi:migrate-sqlite-to-mariadb          # exit != 0 = STOP, jangan flip .env
php8.3 artisan dmi:migrate-sqlite-to-mariadb --verify-only
```

Catatan: koneksi `sqlite` dan `mariadb` di `config/database.php` sama-sama
membaca `DB_DATABASE` — untuk cutover satu-perintah tambahkan koneksi khusus
`sqlite_source`/`mariadb_target` (env `MARIA_DB_*`, lihat docblock command)
dan pakai `--source=sqlite_source --target=mariadb_target`.

### 4. Flip `.env` aplikasi + smoke test

```dotenv
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=dharmasagi
DB_USERNAME=dmi_app
DB_PASSWORD=<password-app>
```

```bash
sudo -u www-data php8.3 artisan config:clear && sudo -u www-data php8.3 artisan config:cache
sudo -u www-data php8.3 artisan up
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/up   # 200
# login admin, satu pendaftaran uji sampai pending, verifikasi sertifikat publik
```

### 5. Rollback — JALUR SQLITE SUDAH MATI (wave-16/17)

SQLite production di-purge total dari STB pada wave-16 atas persetujuan
Hans: `php8.3-sqlite3` dan CLI `sqlite3` dihapus, file `.sqlite` di
`/var/www` dan `/var/backups` dihapus. Satu-satunya salinan sqlite
pra-cutover ada di arsip off-box
`/home/hansa/backups-stb-archive/pre-mariadb-frozen.sqlite` pada mesin
server lokal (bukan di STB). Mengembalikan pointer `.env` ke sqlite
TIDAK akan bekerja di STB.

Rollback kini berarti restore dari backup MariaDB terenkripsi
(`dmi-backup.sh` -> restore per `deploy/BACKUP-RESTORE.md`), bukan
flip `.env`. Syarat jujur tetap berlaku: restore mengembalikan data
per arsip terakhir; tulisan setelah arsip itu hilang bila direstore
ke titik lama.
