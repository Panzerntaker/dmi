# Dharma Masagi Web (`dharma-masagi-web`)

Aplikasi web resmi dan REST API internal untuk **PT. Dharma Masagi Indonesia** (Lembaga Pelatihan & TUK). Dibangun di atas Laravel 12 dengan frontend Blade SSR dan aset JS statis tanpa pipeline bundler Node di produksi.

## Ruang Lingkup Aplikasi

- **Katalog & Jadwal Pelatihan** (`/`, `/katalog`, `/katalog/{program}`, `GET /api/programs`, `GET /api/partners`): skema BNSP (SKKNI) dan pelatihan mandiri beserta kuota kursi per batch.
- **Pendaftaran Peserta** (`POST /daftar`, `POST /api/registrations`): wajib memakai akun terautentikasi, penahanan kursi sementara (`holding` + `hold_expires_at`), kunci kuota atomik di transaksi MariaDB, serta proteksi CAPTCHA PoW HMAC-SHA256 (`GET /daftar/captcha`, `GET /api/registrations/challenge`).
- **Akun & Pemulihan** (`/daftar-akun`, `/masuk`, `/akun`, `/lupa-password`, `/reset-password/{token}`, `/api/auth/*`): lockout per akun tahan rotasi IP dengan pelipatan Unicode, validasi sesi terikat hash kata sandi (`BindSessionToPassword`), dan pembatasan anggaran email harian (`MailBudget`, reset pukul 00:00 WIB).
- **Verifikasi Sertifikat Publik** (`/verifikasi`, `GET /api/certificates/{certId}`): pengecekan nomor sertifikat berpemeriksaan HMAC digest v2 dan gerbang PoW anti-enumerasi untuk ID legacy maupun berulang gagal.
- **Panel Admin** (`/admin/*`, `/api/*` khusus ability `admin`): pengelolaan program & batch (terpisah antara kapasitas total dan sisa kursi), status pendaftaran + pindah batch, penerbitan & ekspor ZIP bundle sertifikat, pesan masuk, akses admin, dan log audit append-only (`audit_logs`).

## Kebutuhan Runtime

- PHP 8.2+ (`pdo_mysql`, `mbstring`, `zip`, `openssl`; disarankan pasang `php-intl` untuk pelipatan NFKC penuh pada lookup sertifikat legacy).
- MariaDB 10.6+ (target produksi: MariaDB 10.11, charset `utf8mb4`, kolasi `utf8mb4_unicode_ci`).
- Composer 2.
- Untuk pengembangan lokal cepat tanpa MariaDB: ekstensi `pdo_sqlite` hanya dipakai oleh `phpunit.xml` (`:memory:`). Target produksi STB tidak memakai SQLite sama sekali.

## Menjalankan Secara Lokal

```bash
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

> Catatan driver bawaan di `.env.example`:
> - `DB_CONNECTION=mariadb` (untuk dev lokal dengan file SQLite sementara, arahkan sementara di `.env` lokal saja — jangan di server produksi).
> - `SESSION_DRIVER=file`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`.
> - `MAIL_MAILER=log` sengaja memblokir pembuatan token reset mandiri agar user tidak mendapat pesan palsu; isi kredensial SMTP di `.env` jika fitur email verifikasi, reset sandi, dan notifikasi *enrolled* aktif.
> - `config/app.php` memakai `UTC` untuk semua kolom timestamp/hold/audit di database, sementara konversi tampilan admin dan jadwal batch WIB dihitung eksplisit dalam `Asia/Jakarta`.

## Pengujian

Suite cepat (SQLite `:memory:` via `phpunit.xml`):

```bash
php -d opcache.enable_cli=1 vendor/bin/paratest -p 4 --no-coverage
```

Jangan menghapus atau melewati test untuk mempercepat durasi — sebagian test menyertakan bantalan waktu `ResponseFloor` anti-timing-oracle.

Verifikasi penuh terhadap MariaDB 10.11 & MySQL 8 (termasuk skenario kolasi `utf8mb4_unicode_ci`, generated column `active_email_key`, dan `ONLY_FULL_GROUP_BY` dengan OS `TZ=Asia/Jakarta`) via Docker:

```bash
./deploy/verify-mysql.sh mariadb
```

## Struktur Utama

- `app/Http/Controllers/Web/` & `app/Http/Controllers/Api/` — handler HTTP web Blade & JSON API.
- `app/Services/` — logika inti: `RegistrationIntakeService`, `SeatQuotaService`, `AuthFlowService`, `VerificationSecurityService`, `CertificateBundleService`, `BatchScheduleService`.
- `app/Support/` — `LoginLockout`, `MailBudget`, `DbRetry`, `Csp`, `ResponseFloor`.
- `app/Console/Commands/ExpireRegistrationHolds.php` — pelepasan kursi otomatis untuk hold kedaluwarsa (dijadwalkan tiap 5 menit di `routes/console.php`).
- `deploy/` — skrip rilis (`deploy.sh`), konfigurasi MariaDB/Nginx/PHP-FPM/systemd, verifikasi DB (`verify-mysql.sh`), dan skrip backup terenkripsi (`dmi-backup.sh`).
- `audit/` — catatan audit keamanan dan daftar tindak lanjut (`audit/TODO100.md`).

## Rilis & Operasional Server

Deploy produksi hanya dilakukan lewat `./deploy/deploy.sh` (mencakup gate test `paratest`, backup pra-migrasi saat ada migrasi baru, `artisan migrate --force`, cache config/route/view, serta reload PHP-FPM, queue worker, dan scheduler).

Panduan instalasi, backup/restore, dan topologi Armbian STB ada di:
- [DEPLOY.md](DEPLOY.md)
- [deploy/BACKUP-RESTORE.md](deploy/BACKUP-RESTORE.md)
- [deploy/stb-armbian.md](deploy/stb-armbian.md)
