# Deploy ke STB Armbian (Laravel murni, tanpa React)

Target terpasang: **Fiberhome HG680-P · Armbian 26.11 bookworm · aarch64 · 4 core · 1.8 GB RAM**
Node: `stb-print` `100.79.26.53` (LAN `192.168.1.19`) · Path aplikasi `/var/www/dharmasagi`

Arsitektur: **Laravel 12 (Blade + session) saja**. Tidak ada React, tidak ada Vite, tidak ada
Node.js di server, tidak ada `<script>` pada HTML hasil render. CSS berupa satu berkas statis
`public/css/dmi.css` (23 KB) yang disajikan nginx langsung.

---

## 1. Paket sistem (sekali)

PHP 8.2 sudah EOL (security support berakhir 31 Desember 2026), jadi repo
Sury dipakai untuk memasang PHP 8.3 — versi yang masih menerima patch
keamanan sampai akhir 2027.

```bash
apt-get update
apt-get install -y nginx unzip git rsync mariadb-server curl ca-certificates gnupg  # MARIA wave-20: JANGAN sqlite3 (sudah dipurge wave-16)

# Repo PHP 8.3 (Sury) untuk Debian bookworm
curl -fsSL https://packages.sury.org/php/apt.gpg \
  | gpg --dearmor -o /usr/share/keyrings/sury-php.gpg
chmod 644 /usr/share/keyrings/sury-php.gpg
echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ bookworm main" \
  > /etc/apt/sources.list.d/sury-php.list
apt-get update
# MARIA wave-20: php8.3-mysql (pdo_mysql), BUKAN php8.3-sqlite3.
# Jangan taruh komentar setelah backslash lanjutan: backslash meng-escape
# spasi, sehingga baris berikutnya dijalankan sebagai perintah terpisah.
apt-get install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring \
  php8.3-xml php8.3-curl php8.3-bcmath php8.3-zip php8.3-gd php8.3-intl
# php8.3-intl: defense in depth untuk Normalizer/Transliterator di
# LoginLockout::normalizeEmail (pelipatan aksen kunci lockout). Kode TIDAK
# bergantung padanya — tabel PHP murni selalu jalan, sudah ada —
# tapi pasang agar jalur utama aktif dan konsisten dengan host ber-intl.

curl -sS https://getcomposer.org/installer -o /tmp/ci.php
php8.3 /tmp/ci.php --install-dir=/usr/local/bin --filename=composer
```

Verifikasi: `php8.3 -v` harus melaporkan 8.3.x dan
`php8.3 -r 'echo defined("PASSWORD_ARGON2ID") ? "ok" : "no";'` harus `ok`.

## 2. Kode

```bash
mkdir -p /var/www/dharmasagi
rsync -az --exclude-from=deploy/rsync-exclude.txt \
      -e ssh ./ root@100.79.26.53:/var/www/dharmasagi/
ssh root@100.79.26.53
cd /var/www/dharmasagi
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader
```

`deploy/rsync-exclude.txt` menahan `node_modules`, `vendor`, `.env`,
serta berkas mesin-pengembang (`tests/`, `phpunit.xml`, `dsh-runs/`).
Server produksi hanya menerima kode yang benar-benar dijalankan.

MARIA-P2-5 wave-20: STB produksi memakai **MariaDB** (`dharmasagi` di
`127.0.0.1:3306`, user `dmi_app`). SQLite hanya untuk uji lokal di mesin
pengembang. Jangan pasang `sqlite3`/`php8.3-sqlite3` di STB.

## 3. Basis data (MariaDB produksi — wave-20, BUKAN SQLite)

`.env` produksi:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=http://100.79.26.53
APP_TIMEZONE=Asia/Jakarta
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=dharmasagi
DB_USERNAME=dmi_app
DB_PASSWORD=<isi dari /root/.dmi-app-db-pass, jangan tulis di repo>
SESSION_DRIVER=file
SESSION_SECURE_COOKIE=false   # wajib false: node diakses lewat HTTP/Tailscale
CACHE_STORE=database
QUEUE_CONNECTION=database
ADMIN_EMAIL=hans@dharmasagi.local
ADMIN_PASSWORD=<isi>
ADMIN_NAME="Hans Administrator"
ADMIN_LABEL="Super Admin Utama"
```

```bash
php8.3 artisan key:generate --force
php8.3 artisan migrate --force --seed      # AdminSeeder membaca $_ENV; jalankan sebelum config:cache
```

## 4. Izin berkas

```bash
chown -R root:www-data /var/www/dharmasagi
chmod -R g+rX /var/www/dharmasagi
chmod 640 /var/www/dharmasagi/.env
chown -R www-data:www-data storage bootstrap/cache  # MARIA-P2-6: database/ TIDAK disentuh
```

Berkas `routes/api.php` di repo memakai mode `0600`; `chmod -R g+rX` di atas yang membuatnya
terbaca `www-data` (gejala kalau terlewat: 500 dengan `require(...api.php): Permission denied`).

## 5. nginx + PHP-FPM

- Situs: `/etc/nginx/sites-available/dharmasagi` (`listen 80`, root `public/`), default site dimatikan.
- Pool PHP-FPM: `deploy/php-fpm-dmi.conf` -> `/etc/php/8.3/fpm/pool.d/dmi.conf`.
  `pm=dynamic`, `max_children=24` (ukuran dari RSS terukur: ~38 MB/worker di
  kotak 1,8 GB), `memory_limit=192M`, opcache 192 MB / 20.000 berkas,
  `request_terminate_timeout=30s`, slowlog 5 s di `/var/log/php-fpm/dmi-slow.log`.
- `deploy/nginx.conf` memakai `upstream php_dmi` + `fastcgi_keep_conn on`, jadi
  koneksi ke FPM dipakai ulang antar request.
- `/etc/nginx/nginx.conf`: `worker_connections 2048`, `multi_accept on`
  (default Debian 768 terlalu kecil untuk burst + keepalive).
- `limit_conn` dipasang DUA lapis: per IP (20) dan total server (`dmi_total`,
  24 = `pm.max_children`). Tanpa batas total, 6 IP x 20 koneksi = 120 request
  paralel pada 24 worker; sisanya menggantung di antrean FastCGI sampai
  timeout dan klien mencatatnya sebagai `000`. Dengan batas total, kelebihan
  dijawab 429 seketika.

**Hold kursi juga perlu dibatasi per IP.** `dmi.max_holds_per_ip_batch`
(default 1) menolak pendaftaran kedua dari IP yang sama pada batch yang sama.
Tanpa itu, 11 request dari 11 IP mengunci seluruh kuota batch 11 kursi selama
satu jam — hold melindungi dari overbooking tetapi sekaligus menjadi senjata.

**Jangan** menjalankan `php artisan serve` / `php -S` di server ini. Server PHP
bawaan itu satu proses satu request; puluhan request paralel akan antre sampai
melewati timeout dan nginx melaporkannya sebagai 5xx. Yang dipakai selalu
PHP-FPM + soket unix.

`opcache.validate_timestamps=0` membuat worker menyajikan kode lama setelah
deploy — **setiap deploy wajib `systemctl reload php8.3-fpm`** (sudah ada di
prosedur §6). Konsekuensi lain: restart FPM menghanguskan opcache, jadi 1-2
request pertama setelah restart lebih lambat (gejala ini muncul di slowlog
sebagai `bootstrapWith` > 5 s).


### 5a. SQLite dan konkurensi

`config/database.php` menyetel `journal_mode=WAL`, `busy_timeout=10000`,
`synchronous=NORMAL`, `transaction_mode=IMMEDIATE` (bisa dioverride
`DB_JOURNAL_MODE`, `DB_BUSY_TIMEOUT`, `DB_SYNCHRONOUS`, `DB_TRANSACTION_MODE`).
WAL membuat pembaca tidak diblokir penulis — penting karena sekarang ada sampai
24 worker FPM.

**Transaksi harus mengambil kunci tulis lebih awal.** `app/Database/
ImmediateSqliteConnection` membuka transaksi lewat PDO lalu menjalankan satu
UPDATE tanpa hasil agar kunci RESERVED didapat sebelum `SELECT` pertama.
Tanpa itu, alur "cek duplikat (SELECT) lalu potong kursi (UPDATE)" membuat
SQLite harus menaikkan transaksi pembaca menjadi penulis; bila penulis lain
memegang kunci, SQLite mengembalikan SQLITE_BUSY **seketika** dan `busy_timeout`
tidak berlaku — gejalanya 500 "database is locked" pada pendaftaran bersamaan.
Ini tidak bisa diselesaikan dengan menaikkan busy_timeout saja.

`App\Support\DbRetry` menjadi lapisan kedua: transaksi diulang utuh (maks 3
kali, backoff 150/300 ms) bila pesan kunci tetap muncul. Terbukti pada uji
16 proses paralel: 10 sukses, 6 ditolak karena kuota habis, **nol** galat kunci. Backup aman karena `deploy/dmi-backup.sh`
memakai `sqlite3 .backup`, bukan `cp`; menyalin berkas mentah saat mode WAL
justru bisa menghasilkan arsip tanpa isi terbaru.

**Session driver: tetap `file`, jangan `database`.** Di SQLite hanya ada satu
penulis pada satu waktu, jadi menyimpan sesi di tabel berarti setiap request web
mengantre pada kunci tulis global — lebih buruk daripada kunci per-berkas pada
driver `file`. `database` baru masuk akal setelah pindah ke MySQL/Postgres.
Kalau kelak pindah ke Redis: `SESSION_DRIVER=redis`, `CACHE_STORE=redis`,
`QUEUE_CONNECTION=redis`.

Queue memakai koneksi `database` + worker `dmi-queue-worker` (§6b), supaya
SMTP yang lambat tidak menahan worker FPM. `MAIL_MAILER=log` tetap sampai
SMTP diisi; job yang mengantre tanpa worker menumpuk di tabel `jobs`.
Cache memakai store `database` (bukan `file`): increment file tidak atomik
sehingga penghitung lockout/verification bisa kehilangan update di bawah
banyak worker FPM. Sesi tetap `file` (§5a di atas).

## 6. Deploy ulang

```bash
rsync -az --exclude-from=deploy/rsync-exclude.txt \
      -e ssh ./ root@100.79.26.53:/var/www/dharmasagi/
# MARIA-P2-6: `database/` TIDAK diberi hak tulis www-data — di produksi
# MariaDB direktori itu hanya berisi kode migrasi.
ssh root@100.79.26.53 'cd /var/www/dharmasagi \
  && chown -R root:www-data . && chmod -R g+rX . \
  && chown -R www-data:www-data storage bootstrap/cache \
  && php8.3 artisan optimize:clear && php8.3 artisan config:cache && php8.3 artisan view:cache \
  && systemctl reload php8.3-fpm'
```

Hapus `bootstrap/cache/*.php` bila manifes paket berasal dari mesin yang punya paket `require-dev`
(gejala: `Class "Laravel\Pail\PailServiceProvider" not found`), lalu `php8.3 artisan package:discover`.

### 6a. Scheduler (hold kursi pendaftaran)

Unit `dmi-scheduler.service` + `dmi-scheduler.timer` ada di `deploy/`. Pasang sekali:

```bash
install -m 644 deploy/dmi-scheduler.service deploy/dmi-scheduler.timer /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now dmi-scheduler.timer
```

**Jangan pernah memakai `->runInBackground()` di `routes/console.php`.** Unit ini
`Type=oneshot` dengan `KillMode=control-group`: saat `schedule:run` selesai, systemd
mematikan seluruh cgroup, anak latar ikut terbunuh sebelum memanggil `schedule:finish`,
dan mutex `withoutOverlapping` tertinggal terkunci. Gejalanya senyap — hold
kedaluwarsa tidak pernah dilepas (pernah kejadian: 5 baris `pending` menahan kursi
lebih dari 8 jam, `/daftar` tetap menolak "batch penuh"). Perintah hold selesai
dalam ~20 ms, jadi jalankan inline dengan `->withoutOverlapping(10)`.

Cek cepat: `journalctl -u dmi-scheduler.service -n 5` harus memuat
`Running ['artisan' registrations:expire-holds] ... DONE`, bukan
`No scheduled commands are ready to run` terus-menerus.

**Jangan jalankan `php artisan` sebagai root** di direktori ini. Berkas cache
hasil perintah root menjadi milik root dan `www-data` gagal menulis
(`LockableFile.php: Failed to open stream: Permission denied` → unit scheduler
gagal start). Setelah perintah artisan manual sebagai root, jalankan
`chown -R www-data:www-data storage bootstrap/cache`.


### 6b. Queue worker (email transaksional)

Unit `dmi-queue-worker.service` ada di `deploy/`. Prasyarat di `.env` server:
`QUEUE_CONNECTION=database` dan `CACHE_STORE=database` (tabel `jobs`/`cache`
sudah dibuat migrasi). Setelah mengubah `.env`: `php8.3 artisan config:clear`,
`php8.3 artisan config:cache`, `systemctl reload php8.3-fpm`. Pasang sekali:

```bash
install -m 644 deploy/dmi-queue-worker.service /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now dmi-queue-worker
```

Worker adalah daemon `Type=simple` dengan `Restart=always` — **bukan**
oneshot seperti scheduler: tidak ada `.timer`, berhenti/terbunuh nanti
dinyalakan lagi oleh systemd. `--max-time=3600` membuat worker mendaur ulang
diri tiap jam (restart di journal itu normal, bukan galat);
`--timeout=60` harus tetap < `retry_after` 90 detik (`config/queue.php`).

Jangan jalankan `php artisan` sebagai root (lihat §6a): unit ini berjalan
sebagai `www-data` (`MemoryMax=192M`).

Cek cepat: `systemctl status dmi-queue-worker`,
`journalctl -u dmi-queue-worker -n 20 --no-pager`, lalu antrean harus
terkuras — `php8.3 artisan queue:monitor` dan tinker
`DB::table('jobs')->count()` menuju 0. Uji satu reset kata sandi end-to-end
sebelum mengaktifkannya di jam sibuk; jangan aktifkan diam-diam.

## 7. Verifikasi

```bash
for u in / /katalog /katalog/bi-analyst /verifikasi /kontak /masuk; do
  curl -s -o /dev/null -w "%{http_code} $u\n" "http://100.79.26.53$u"
done
```

Hasil terukur: seluruh halaman `200`, `/admin` → `302` ke `/masuk` untuk tamu,
`read -r` pendaftaran & pesan tersimpan, PATCH status pendaftaran tersimpan.

## 8. Ekspos ke publik untuk pengujian (Cloudflare quick tunnel)

```bash
curl -fsSL -o /tmp/cf https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-arm64
install -m755 /tmp/cf /usr/local/bin/cloudflared
install -m644 deploy/dmi-tunnel.service /etc/systemd/system/dmi-tunnel.service
systemctl daemon-reload && systemctl enable --now dmi-tunnel
journalctl -u dmi-tunnel --no-pager | grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' | tail -1
```

Quick tunnel tidak butuh akun Cloudflare, tapi **hostname berubah setiap service restart** dan
tidak ada SLA — cukup untuk pengujian, bukan untuk produksi.

Dua penyesuaian yang wajib menyertai tunnel:

1. `bootstrap/app.php` → `$middleware->trustProxies(at: '*')`. Tanpa ini Laravel melihat
   request sebagai `http` dan `asset()` mencetak `http://…` → CSS diblokir browser sebagai
   mixed content.
2. nginx site: `set_real_ip_from 127.0.0.1; real_ip_header CF-Connecting-IP;`. Tanpa ini
   seluruh trafik tunnel terlihat datang dari `127.0.0.1`, sehingga `limit_req` (30r/s publik,
   10r/m login) memakai satu ember bersama untuk semua klien.

## 9. Backup harian (WAJIB)

Backup terenkripsi otomatis sudah dipasang. Detail lengkap, termasuk prosedur
pemulihan langkah demi langkah, ada di [`deploy/BACKUP-RESTORE.md`](BACKUP-RESTORE.md).

```bash
install -m 700 deploy/dmi-backup.sh /usr/local/bin/dmi-backup.sh
install -m 644 deploy/dmi-backup.service deploy/dmi-backup.timer /etc/systemd/system/
mkdir -p /root/.config/dmi && openssl rand -base64 48 > /root/.config/dmi/backup.key
chmod 600 /root/.config/dmi/backup.key
systemctl daemon-reload && systemctl enable --now dmi-backup.timer
systemctl start dmi-backup.service && journalctl -u dmi-backup.service -n 20 --no-pager
```

Arsip ditulis ke `/var/backups/dharmasagi/`, dienkripsi AES-256 dengan kunci
`/root/.config/dmi/backup.key`, disimpan 14 hari, dan diverifikasi
`PRAGMA integrity_check` setelah ditulis. Simpan salinan kunci di luar server —
tanpa kunci, arsip tidak bisa dibuka.

## 10. Cutover SQLite → MariaDB (wave-14)

Detail lengkap ada di `DEPLOY.md` §"Cutover SQLite → MariaDB". Ringkas STB:

```bash
# 1) paket + tuning (sekali) — pdo_mysql WAJIB sebelum flip
sudo apt install -y mariadb-server php8.3-mysql
php8.3 -m | grep pdo_mysql   # wajib: tanpa ini aplikasi tidak bisa konek
php8.3 -m | grep intl        # opsional: lockout pakai tabel PHP murni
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
# Pin UTC juga wajib di sisi aplikasi: migrasi 000021 (backfill +7 jam kolom
# kelas-P) harus Ran SEBELUM rilis yang mem-pin sesi '+00:00' melayani trafik.
# deploy.sh otomatis backup + maintenance bila ada pending. Verifikasi:
#   SELECT MAX(created_at), UNIX_TIMESTAMP(MAX(created_at)) FROM audit_logs;
# epoch-nya harus waktu nyata (bukan 7 jam mundur dari jam dinding WIB).
sudo -u www-data php8.3 artisan migrate:status | grep 000021_backfill

# 2) backup pra-cutover + simpan salinan .env hidup
cp .env .env.pre-mariadb-$(date +%Y%m%d%H%M%S)
dmi-backup.sh   # jalur sqlite yang lama; arsip terverifikasi sebelum lanjut

# 3) skema target + salin data (fail-closed; exit != 0 = STOP)
sudo -u www-data php8.3 artisan down
DB_CONNECTION=mariadb DB_DATABASE=dharmasagi DB_USERNAME=dmi_app \
  php8.3 artisan migrate --force
php8.3 artisan dmi:migrate-sqlite-to-mariadb --dry-run
php8.3 artisan dmi:migrate-sqlite-to-mariadb
php8.3 artisan dmi:migrate-sqlite-to-mariadb --verify-only

# 4) unit systemd menunggu mariadb (sudah di repo wave-14):
#    dmi-queue-worker / dmi-scheduler / dmi-backup kini After+Wants mariadb.service
systemctl daemon-reload
```

Rollback (wave-17): jalur sqlite MATI di STB sejak purge wave-16 — restore dari backup MariaDB terenkripsi, clear
config, `up`, cek `/up` 200 — lihat `DEPLOY.md`. Catatan backup §9: setelah
flip, `dmi-backup.sh` otomatis memakai jalur `mariadb-dump`;
`PRAGMA integrity_check` hanya berlaku jalur SQLite.
