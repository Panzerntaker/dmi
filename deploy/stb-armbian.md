# Deploy ke STB Armbian (Laravel murni, tanpa React)

Target terpasang: **Fiberhome HG680-P · Armbian 26.11 bookworm · aarch64 · 4 core · 1.8 GB RAM**
Node: `stb-print` `100.79.26.53` (LAN `192.168.1.19`) · Path aplikasi `/var/www/dharmasagi`

Arsitektur: **Laravel 12 (Blade + session) saja**. Tidak ada React, tidak ada Vite, tidak ada
Node.js di server, tidak ada `<script>` pada HTML hasil render. CSS berupa satu berkas statis
`public/css/dmi.css` (23 KB) yang disajikan nginx langsung.

---

## 1. Paket sistem (sekali)

```bash
apt-get update
apt-get install -y nginx php8.2-fpm php8.2-cli php8.2-sqlite3 php8.2-mbstring \
  php8.2-xml php8.2-curl php8.2-bcmath php8.2-zip php8.2-gd unzip git rsync sqlite3 curl
curl -sS https://getcomposer.org/installer -o /tmp/ci.php
php /tmp/ci.php --install-dir=/usr/local/bin --filename=composer
```

## 2. Kode

```bash
mkdir -p /var/www/dharmasagi
rsync -az --exclude-from=deploy/rsync-exclude.txt \
      -e ssh ./ root@100.79.26.53:/var/www/dharmasagi/
ssh root@100.79.26.53
cd /var/www/dharmasagi
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader
```

`deploy/rsync-exclude.txt` menahan `node_modules`, `vendor`, `.env`, `database/database.sqlite`,
sisa toolchain React (`package.json`, `package-lock.json`, `vite.config.ts`, `tsconfig.json`,
`index.html`, `src/`) dan berkas mesin-pengembang (`tests/`, `phpunit.xml`, `dsh-runs/`).
Server produksi hanya menerima kode yang benar-benar dijalankan.

Jangan pernah menyalin `database/database.sqlite` dari mesin pengembang: berkas itu menimpa
basis data server dengan salinan kosong.

## 3. Basis data (SQLite, hemat ~180 MB RAM vs MySQL)

`.env` produksi:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=http://100.79.26.53
APP_TIMEZONE=Asia/Jakarta
DB_CONNECTION=sqlite
DB_DATABASE=/var/www/dharmasagi/database/database.sqlite
SESSION_DRIVER=file
SESSION_SECURE_COOKIE=false   # wajib false: node diakses lewat HTTP/Tailscale
CACHE_STORE=file
QUEUE_CONNECTION=sync
ADMIN_EMAIL=hans@dharmasagi.local
ADMIN_PASSWORD=<isi>
ADMIN_NAME="Hans Administrator"
ADMIN_LABEL="Super Admin Utama"
```

```bash
touch database/database.sqlite
php artisan key:generate --force
php artisan migrate --force --seed      # AdminSeeder membaca $_ENV; jalankan sebelum config:cache
```

## 4. Izin berkas

```bash
chown -R root:www-data /var/www/dharmasagi
chmod -R g+rX /var/www/dharmasagi
chmod 640 /var/www/dharmasagi/.env
chown -R www-data:www-data storage bootstrap/cache database
```

Berkas `routes/api.php` di repo memakai mode `0600`; `chmod -R g+rX` di atas yang membuatnya
terbaca `www-data` (gejala kalau terlewat: 500 dengan `require(...api.php): Permission denied`).

## 5. nginx + PHP-FPM

- Situs: `/etc/nginx/sites-available/dharmasagi` (`listen 80`, root `public/`), default site dimatikan.
- Pool PHP-FPM: `/etc/php/8.2/fpm/pool.d/dmi.conf` — `pm=static`, `max_children=3`,
  `memory_limit=160M`, opcache 64 MB dengan `validate_timestamps=1`, `revalidate_freq=2`.

`validate_timestamps=0` membuat worker menyajikan kode lama setelah deploy; pakai 1 (biaya
stat() dua detik sekali tidak terasa pada kotak ini) atau `systemctl reload php8.2-fpm` setiap deploy.

## 6. Deploy ulang

```bash
rsync -az --exclude-from=deploy/rsync-exclude.txt \
      -e ssh ./ root@100.79.26.53:/var/www/dharmasagi/
ssh root@100.79.26.53 'cd /var/www/dharmasagi \
  && chown -R root:www-data . && chmod -R g+rX . \
  && chown -R www-data:www-data storage bootstrap/cache database \
  && php artisan optimize:clear && php artisan config:cache && php artisan view:cache \
  && systemctl reload php8.2-fpm'
```

Hapus `bootstrap/cache/*.php` bila manifes paket berasal dari mesin yang punya paket `require-dev`
(gejala: `Class "Laravel\Pail\PailServiceProvider" not found`), lalu `php artisan package:discover`.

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
