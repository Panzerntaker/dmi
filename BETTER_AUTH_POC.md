# BETTER_AUTH_POC — PoC better-auth di DMI (additive)

Branch: `better-auth` (dari `security-update` HEAD `7f020f8`). Auth lama DMI (Blade + Sanctum) **tidak diubah**; PoC ini tambahan terisolasi.

## Arsitektur

```text
client / curl
   │  Authorization: Bearer <session-token better-auth (32 char)>
   ▼
Laravel DMI (8011)  ── GET {BETTER_AUTH_URL}/api/auth/get-session ──►  better-auth service (3011)
   GET /api/better-auth/ping   (publik, throttle 60/menit)             ├─ Node/TS + better-auth 1.7.30
   GET /api/better-auth/me     (middleware better.auth, 30/menit)      ├─ email+password + bearer + customSession
   /api/auth/* DMI             (TETAP Sanctum, tidak disentuh)         └─ SQLite storage/better-auth/auth.sqlite (600/700)
```

- **Service better-auth** (`auth-service/`): TypeScript/Node, `betterAuth()` email+password, plugin `bearer`, plugin `customSession` (strip `session.token` dari `get-session`), `list-sessions` dinonaktifkan (`disabledPaths`), SQLite, `baseURL` + `trustedOrigins`. Port default `3011`. Scripts npm: `migrate`, `start`, `typecheck`.
- **Integrasi Laravel additive**:
  - `config/better_auth.php` — `base_url` (`BETTER_AUTH_URL`), `session_path` (`BETTER_AUTH_SESSION_PATH`), `timeout` (`BETTER_AUTH_TIMEOUT`, default 2 detik), masuk `.env.example`.
  - `app/Services/BetterAuthSessionService.php` — introspeksi token sesi: `Bearer` → `GET {BETTER_AUTH_URL}/api/auth/get-session`, tanpa redirect (`withoutRedirecting`), memvalidasi `session.userId == user.id` dan `expiresAt` belum lewat; 5xx/3xx/malformed → error 503, 401/403/sesi null → 401.
  - `app/Http/Middleware/EnsureBetterAuthSession.php` (alias `better.auth`) — validasi format token 32 karakter `[A-Za-z0-9_-]` sebelum outbound; token salah/kosong/sesi dicabut → `401`; service mati/timeout → `503` (fail closed).
  - `routes/api.php` — grup `Route::prefix('better-auth')`:
    - `GET /api/better-auth/ping` — publik, `{"ok":true,"service":"better-auth-poc"}`, `throttle:better-auth-ping` (60/menit/IP).
    - `GET /api/better-auth/me` — protected `throttle:better-auth-me` (30/menit/IP) + `better.auth`, mengembalikan `user` + `auth` (`provider`, `sessionId`, `expiresAt`).
  - `app/Providers/AppServiceProvider.php` — dua named limiter baru (`better-auth-ping`, `better-auth-me`), terpisah dari limiter DMI lama.
  - `bootstrap/app.php` — alias middleware `better.auth` (tambahan; alias lama tidak diubah).
  - Prefix `/api/better-auth/*` tidak bentrok dengan `/api/auth/*` DMI.
- **Pilihan jalur auth: introspeksi token sesi (bridge), bukan JWT/JWKS.** Alasan: sign-out harus langsung mencabut akses. JWT stateless tetap valid sampai `exp` walau sesi sudah dihapus. Introspeksi menjadikan SQLite better-auth satu-satunya sumber kebenaran. Trade-off: satu panggilan HTTP ke better-auth per request protected (timeout default 2 detik).

## Hardening hasil audit (SEC-01 s.d. SEC-07, SEC-10, QA-01 s.d. QA-03, QA-07, QA-08, QA-11, OP-01, OP-02)

| ID | Perbaikan | File |
|---|---|---|
| SEC-01 / QA-01 | parsing `req.url` dibungkus try/catch → `400 {"message":"Invalid request target."}`; handler `clientError` → 400; `uncaughtException`/`unhandledRejection` dicatat; `/health` tetap hidup | `auth-service/src/server.ts` |
| SEC-02 / QA-07 | secret placeholder/kosong/berulang ditolak; `.env.example` tidak lagi berisi nilai placeholder yang lolos validasi | `auth-service/src/auth.ts`, `auth-service/.env.example` |
| SEC-03 / OP-01 / QA-11 | `rateLimit.enabled=true` eksplisit (tidak bergantung `NODE_ENV=production`), window 60s max 60, `customRules`: `/sign-in/email` 10/60s dan `/sign-up/email` 10/60s per IP; 11th sign-in salah → 429 + `X-Retry-After` | `auth-service/src/auth.ts` |
| SEC-04 | route ping/me punya throttle named per-IP (60/menit, 30/menit); token format divalidasi sebelum outbound; timeout default 2 detik | `routes/api.php`, `app/Providers/AppServiceProvider.php`, `app/Http/Middleware/EnsureBetterAuthSession.php`, `config/better_auth.php`, `.env.example` |
| QA-02 / OP-02 | body request dibatasi 64 KB → `413`; `name` wajib non-kosong, tanpa control char, max 200; `email` max 254 + format wajar; divalidasi sebelum better-auth | `auth-service/src/server.ts` |
| QA-03 / SEC-10 | `get-session` tidak lagi mengembalikan `session.token` (plugin `customSession`); `GET /api/auth/list-sessions` dinonaktifkan (404); DB SQLite 600, folder 700, `.env` 600 | `auth-service/src/auth.ts` |
| SEC-05 | respons auth-service 401/403 → 401; 5xx/3xx/429/malformed → 503 (bukan 401) | `app/Services/BetterAuthSessionService.php`, `app/Http/Middleware/EnsureBetterAuthSession.php` |
| SEC-06 | validasi `session.userId === user.id` dan `session.expiresAt` belum lewat; tidak konsisten/kedaluwarsa → 401 | `app/Services/BetterAuthSessionService.php` |
| SEC-07 | HTTP client introspeksi memakai `withoutRedirecting()`; 3xx → 503 | `app/Services/BetterAuthSessionService.php` |
| QA-08 | alias middleware `better.auth` didaftarkan | `bootstrap/app.php` |
| SEC-12 | umask 077 + chmod DB/folder/`.env` | `auth-service/src/auth.ts` |

## File penting

| File | Fungsi |
|---|---|
| `auth-service/src/auth.ts` | konfigurasi `betterAuth` (SQLite, secret divalidasi, baseURL, trustedOrigins, emailAndPassword, rateLimit, bearer + customSession, disabledPaths list-sessions) |
| `auth-service/src/migrate.ts` | migrasi schema better-auth ke SQLite |
| `auth-service/src/server.ts` | HTTP server Node: `/health`, limit body 64 KB, validasi name/email, error URL → 400, delegate `/api/auth/*` |
| `auth-service/.env.example` | template env (`PORT`, `BETTER_AUTH_URL`, `LARAVEL_APP_URL`, `BETTER_AUTH_SECRET` kosong, `AUTH_DB_PATH`) |
| `auth-service/package.json` | scripts `migrate`, `start`, `typecheck`; better-auth `^1.7.30` |
| `config/better_auth.php` | konfigurasi resource server Laravel (timeout default 2) |
| `app/Services/BetterAuthSessionService.php` | klien introspeksi `get-session` + validasi sesi + tanpa redirect |
| `app/Http/Middleware/EnsureBetterAuthSession.php` | middleware PoC (format token, 401/503) |
| `app/Providers/AppServiceProvider.php` | named limiter `better-auth-ping`, `better-auth-me` |
| `bootstrap/app.php` | alias middleware `better.auth` |
| `routes/api.php` | route `/api/better-auth/ping` dan `/api/better-auth/me` |
| `tests/Feature/BetterAuthPoCIntegrationTest.php` | feature test (15 tests) parallel-safe |
| `scripts/e2e-better-auth.sh` | e2e curl start/stop better-auth + Laravel |

## Konfigurasi env

`auth-service/.env` (salin dari `.env.example`, gitignored):

| Key | Default | Keterangan |
|---|---|---|
| `PORT` | `3011` | port service Node |
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` | baseURL service |
| `LARAVEL_APP_URL` | `http://127.0.0.1:8011` | origin Laravel yang di-trust (`trustedOrigins`) |
| `BETTER_AUTH_SECRET` | (wajib diisi) | `openssl rand -hex 32`; placeholder/kosong ditolak saat start; JANGAN commit |
| `AUTH_DB_PATH` | `../storage/better-auth/auth.sqlite` | SQLite di dalam repo (gitignored) |

`.env` DMI / `.env.example` (tambahan, semuanya opsional dengan default):

| Key | Default |
|---|---|
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` |
| `BETTER_AUTH_SESSION_PATH` | `/api/auth/get-session` |
| `BETTER_AUTH_TIMEOUT` | `2` |

## Cara run

### 1. Service better-auth

```bash
cd /home/hansa/Documents/projekt/dharma-masagi-web/auth-service
cp .env.example .env
# isi BETTER_AUTH_SECRET: openssl rand -hex 32
npm install
npm run migrate
npm start
# → better-auth service listening on http://127.0.0.1:3011
```

### 2. Laravel DMI (terminal lain)

```bash
cd /home/hansa/Documents/projekt/dharma-masagi-web
php artisan serve --host=127.0.0.1 --port=8011
# → http://127.0.0.1:8011/api/better-auth/ping
```

### 3. E2E curl (start/stop sendiri kedua service; port 3011/8011, override `AUTH_PORT`/`LARAVEL_PORT`)

```bash
bash scripts/e2e-better-auth.sh
```

Skrip menolak jalan bila port sudah dipakai, menyalakan service, menjalankan alur, lalu `trap` mematikan keduanya. Bila `BETTER_AUTH_SECRET` tak di-set, skrip membuat secret sementara khusus proses e2e. E2E memakai SQLite sementara (`$TMP_DIR/auth.sqlite`) sehingga user/session uji tidak tertinggal di DB default.

## Hasil verifikasi

### Feature test PoC

```text
$ php artisan test --filter=BetterAuthPoCIntegrationTest
Tests:    15 passed (190 assertions)
```

Cakupan tambahan hardening: request malformed → 400 + `/health` 200 + `/me` 401 (tidak 503); secret placeholder ditolak saat migrasi/start; sign-in rate limit: 10×401 lalu ke-11 → 429; body 1 MB → 413; name kosong/control char → 400; email 310 char → 400; get-session tidak memuat token; list-sessions 404; upstream 500/302/expired/mismatch → 503/503/401/401; timeout 1 detik → 503; throttle `/me` ke-31 → 429; throttle `/ping` ke-61 → 429.

Test aman `paratest -p 4`: setiap test yang butuh service menyalakan instance sendiri di port dinamis + SQLite sementara, dimatikan di `finally`.

### Full suite DMI

```text
$ php -d opcache.enable_cli=1 vendor/bin/paratest -p 4 --no-coverage
OK, but some tests were skipped!
Tests: 799, Assertions: 4393, Skipped: 3.
```

(3 skipped adalah kondisi pre-existing suite; tidak ada test lama yang diubah/dihapus.)

### E2E curl (`bash scripts/e2e-better-auth.sh`)

```text
OK: POST /api/auth/sign-up/email -> HTTP 200
OK: POST /api/auth/sign-in/email -> HTTP 200
OK: GET /api/auth/get-session -> HTTP 200
OK: GET /api/better-auth/me (no token) -> HTTP 401
OK: GET /api/better-auth/me (valid token) -> HTTP 200
OK: POST /api/auth/sign-out -> HTTP 200
OK: GET /api/better-auth/me (after logout) -> HTTP 401
E2E PASS: register -> login -> /api/better-auth/me 200 -> logout -> /api/better-auth/me 401
```

`npm run typecheck` di `auth-service/`: exit 0. Setelah test/e2e: port 3011/8011 bebas, proses yang dinyalakan test/e2e berhenti.

## Batasan PoC

- **Dua sumber identitas**: tabel `users` DMI (Blade + Sanctum) dan tabel user/session better-auth di SQLite terpisah. Akun better-auth **tidak** otomatis menjadi akun DMI; `auth:sanctum`, `/api/auth/*` lama, sesi Blade, dan data registrasi DMI tidak membaca better-auth. Belum ada sinkronisasi/SSO/mapping uid.
- **Rate limit in-memory per proses**: better-auth `storage: "memory"`; state hilang saat restart dan tidak dibagi antar instance. Untuk produksi gunakan storage DB/redis + rate limit reverse proxy.
- **Introspeksi per-request**: setiap `/api/better-auth/me` memanggil HTTP ke better-auth; timeout default 2 detik; timeout/5xx/3xx → 503. Tidak ada cache sesi (sengaja, agar sign-out langsung berlaku).
- **Token sesi tetap plaintext di SQLite better-auth** (desain default library); file DB 600/folder 700, `get-session` tidak mengekspos token, `list-sessions` dinonaktifkan. Backup DB = setara kredensial aktif.
- **Belum produksi**: plain HTTP localhost, tanpa TLS, tanpa verifikasi email/SMTP (`autoSignIn`), tanpa reset password/social login/2FA, password policy masih default better-auth (min 8). Sign-up masih membedakan email terdaftar (enumerasi, LOW/OP-03).
- **SQLite single-node**: better-sqlite3 WAL; cocok testbed. Untuk produksi perlu adapter DB better-auth (MariaDB/Postgres) dan proses service terkelola (systemd), plus CORS/trustedOrigins/TLS.
- **Cookie lintas origin**: dipakai `Authorization: Bearer`; cookie better-auth `SameSite=Lax` tidak dirancang untuk lintas origin browser 8011↔3011 tanpa konfigurasi domain/HTTPS/reverse proxy.
- **Perubahan password belum mencabut sesi lain** (perilaku better-auth default; QA-06) dan **CORS belum tersedia** (QA-05); keduanya LOW dan di luar scope perbaikan HIGH/MEDIUM ini.
- **Repo auth-service ikut di repo DMI**: `node_modules` dan `.env` gitignored; DB SQLite di `storage/better-auth/` gitignored.

## Risiko / langkah berikutnya

1. **Keamanan secret**: `BETTER_AUTH_SECRET` wajib acak kuat; rotasi mematikan sesi lama — perlu runbook. Placeholder/secret lemah kini ditolak saat start.
2. **Ketersediaan & latensi**: introspeksi HTTP menambah satu hop; timeout pendek + throttle mengurangi amplifikasi, tetapi belum ada circuit breaker/cache. Untuk produksi pertimbangkan JWT/JWKS + revocation atau cache ber-TTL pendek.
3. **Sinkronisasi identitas**: perlu keputusan pemetaan user DMI ↔ user better-auth (uid/email), migrasi akun, verifikasi email, dan perilaku lupa sandi.
4. **Permukaan**: route PoC sudah punya throttle per-IP; tetap perlu reverse proxy/allowlist agar auth-service tidak diekspos langsung ke publik.
5. **Observability**: belum ada audit log DMI untuk sign-up/sign-in better-auth; service Node perlu log & monitoring sendiri.
6. **Operasional**: service Node + SQLite perlu diproses terkelola (bukan `php artisan serve`/node manual di produksi), serta backup DB better-auth.
