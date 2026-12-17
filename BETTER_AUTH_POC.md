# BETTER_AUTH_POC — PoC better-auth di DMI (additive)

Branch: `better-auth` (dari `security-update` HEAD `7f020f8`). Auth lama DMI (Blade + Sanctum) **tidak diubah**; PoC ini tambahan terisolasi.

## Arsitektur

```text
client / curl
   │  Authorization: Bearer <session-token better-auth (32 char)>
   ▼
Laravel DMI (8011)  ── GET {BETTER_AUTH_URL}/api/auth/get-session ──►  better-auth service (3011)
   GET /api/better-auth/ping   (publik, throttle 60/menit)             ├─ Node/TS + better-auth 1.7.30
   GET /api/better-auth/me     (middleware better.auth, 30/menit)      ├─ email+password + email verification (outbox lokal)
   /api/auth/* DMI             (TETAP Sanctum, tidak disentuh)         ├─ bearer + customSession (strip token)
                                                                        ├─ password policy + revoke sesi saat ganti password
                                                                        └─ MariaDB (default; klien mysql2 + Kysely) / SQLite hanya test lokal
```

- **Service better-auth** (`auth-service/`): TypeScript/Node, `betterAuth()` email+password dengan email verification, plugin `bearer`, `customSession` (strip `session.token` dari `get-session`), plugin hardening `revoke-session`, `list-sessions` dinonaktifkan, **MariaDB default produksi** via library klien `mysql2` + Kysely (SQLite hanya untuk test lokal dengan `AUTH_DB_DRIVER=sqlite`), `baseURL` + `trustedOrigins`. Port default `3011`. Scripts npm: `migrate`, `start`, `typecheck`.
- **Verifikasi email tanpa SMTP**: `emailVerification.sendVerificationEmail` menulis link + token ke outbox lokal `AUTH_OUTBOX_PATH` (JSONL, mode 600, folder 700); `onExistingUserSignUp` menulis notifikasi sign-up duplikat ke outbox yang sama. Tidak ada layanan email eksternal yang dibutuhkan test/e2e.
- **Integrasi Laravel additive**:
  - `config/better_auth.php` — `base_url` (`BETTER_AUTH_URL`), `session_path` (`BETTER_AUTH_SESSION_PATH`), `timeout` (`BETTER_AUTH_TIMEOUT`, default 2 detik), masuk `.env.example`.
  - `app/Services/BetterAuthSessionService.php` — introspeksi token sesi: `Bearer` → `GET {BETTER_AUTH_URL}/api/auth/get-session`, tanpa redirect (`withoutRedirecting`), memvalidasi `session.userId == user.id`, `expiresAt` belum lewat, dan `user.emailVerified === true`; 5xx/3xx/malformed → error 503, 401/403/sesi null/unverified → 401.
  - `app/Http/Middleware/EnsureBetterAuthSession.php` (alias `better.auth`) — validasi format token 32 karakter `[A-Za-z0-9_-]` sebelum outbound; token salah/kosong/sesi dicabut → `401`; service mati/timeout → `503` (fail closed).
  - `routes/api.php` — grup `Route::prefix('better-auth')`:
    - `GET /api/better-auth/ping` — publik, `{"ok":true,"service":"better-auth-poc"}`, `throttle:better-auth-ping` (60/menit/IP).
    - `GET /api/better-auth/me` — protected `throttle:better-auth-me` (30/menit/IP) + `better.auth`, mengembalikan `user` + `auth` (`provider`, `sessionId`, `expiresAt`).
  - `app/Providers/AppServiceProvider.php` — dua named limiter baru (`better-auth-ping`, `better-auth-me`), terpisah dari limiter DMI lama.
  - `bootstrap/app.php` — alias middleware `better.auth` (tambahan; alias lama tidak diubah).
  - `config/cors.php` — allowlist eksplisit: `APP_URL`, `CORS_ALLOWED_ORIGINS`, `BETTER_AUTH_TRUSTED_ORIGINS` (tanpa wildcard); preflight `OPTIONS /api/better-auth/me` → 204 + ACAO untuk origin yang diizinkan.
  - Prefix `/api/better-auth/*` tidak bentrok dengan `/api/auth/*` DMI.
- **Pilihan jalur auth: introspeksi token sesi (bridge), bukan JWT/JWKS.** Alasan: sign-out harus langsung mencabut akses. JWT stateless tetap valid sampai `exp` walau sesi sudah dihapus. Introspeksi menjadikan database better-auth (MariaDB) satu-satunya sumber kebenaran. Trade-off: satu panggilan HTTP ke better-auth per request protected (timeout default 2 detik).

## Hardening hasil audit

### HIGH/MEDIUM (commit sebelumnya)

| ID | Perbaikan | File |
|---|---|---|
| SEC-01 / QA-01 | parsing `req.url` dibungkus try/catch → `400 {"message":"Invalid request target."}`; handler `clientError` → 400; `uncaughtException`/`unhandledRejection` dicatat; `/health` tetap hidup | `auth-service/src/server.ts` |
| SEC-02 / QA-07 | secret placeholder/kosong/berulang ditolak; `.env.example` tidak lagi berisi nilai placeholder yang lolos validasi | `auth-service/src/auth.ts`, `auth-service/.env.example` |
| SEC-03 / OP-01 / QA-11 | `rateLimit.enabled=true` eksplisit (tidak bergantung `NODE_ENV=production`), window 60s max 60, `customRules`: `/sign-in/email` 10/60s dan `/sign-up/email` 10/60s per IP; 11th sign-in salah → 429 + `X-Retry-After`. `advanced.ipAddress.ipAddressHeaders` default kosong → `X-Forwarded-For` dari klien diabaikan (rotasi header tidak mem-bypass limit); di belakang reverse proxy, isi `BETTER_AUTH_IP_HEADERS` + `BETTER_AUTH_TRUSTED_PROXIES`. | `auth-service/src/auth.ts`, `auth-service/.env.example` |
| SEC-04 | route ping/me punya throttle named per-IP (60/menit, 30/menit); token format divalidasi sebelum outbound; timeout default 2 detik | `routes/api.php`, `app/Providers/AppServiceProvider.php`, `app/Http/Middleware/EnsureBetterAuthSession.php`, `config/better_auth.php`, `.env.example` |
| QA-02 / OP-02 | body request dibatasi 64 KB → `413`; `name` wajib non-kosong, tanpa control char, max 200; `email` max 254 + format wajar; divalidasi sebelum better-auth | `auth-service/src/server.ts` |
| QA-03 / SEC-10 | `get-session` tidak lagi mengembalikan `session.token` (plugin `customSession`); `GET /api/auth/list-sessions` dinonaktifkan (404); `.env` 600, outbox 600/folder 700; mode SQLite test 600/700 | `auth-service/src/auth.ts` |
| SEC-05 | respons auth-service 401/403 → 401; 5xx/3xx/429/malformed → 503 (bukan 401) | `app/Services/BetterAuthSessionService.php`, `app/Http/Middleware/EnsureBetterAuthSession.php` |
| SEC-06 | validasi `session.userId === user.id` dan `session.expiresAt` belum lewat; tidak konsisten/kedaluwarsa → 401 | `app/Services/BetterAuthSessionService.php` |
| SEC-07 | HTTP client introspeksi memakai `withoutRedirecting()`; 3xx → 503 | `app/Services/BetterAuthSessionService.php` |
| QA-08 | alias middleware `better.auth` didaftarkan | `bootstrap/app.php` |
| SEC-12 | `.env`, outbox 600 + folder outbox 700; mode SQLite test tetap 600/700. Runtime default MariaDB tidak membuat file SQLite di repo; akses DB lewat kredensial AUTH_DB_*. | `auth-service/src/auth.ts`, `auth-service/src/database.ts` |

### LOW / INFO (lanjutan)

| ID | Perbaikan | File |
|---|---|---|
| SEC-08 / QA-10 | Sign-up email baru dan email terdaftar (case-insensitive) sama-sama `200`, `token: null`, bentuk `user` identik; tidak ada `USER_ALREADY_EXISTS`. Email terdaftar mendapat notifikasi `existing-user-sign-up` di outbox lokal; email baru mendapat `verification`. Memakai perilaku better-auth: `autoSignIn: false` + `requireEmailVerification: true` + `onExistingUserSignUp`. | `auth-service/src/auth.ts` |
| SEC-09 / OP-03 / OP-04 / OP-05 | `minPasswordLength: 12`, `maxPasswordLength: 128`, kebijakan password lemah/umum ditolak (kode `WEAK_PASSWORD`) untuk sign-up, change-password, set-password, reset-password; `requireEmailVerification: true`; `autoSignIn: false`; `sendOnSignUp`/`sendOnSignIn`; `autoSignInAfterVerification: false`; sign-in belum verifikasi → `403 EMAIL_NOT_VERIFIED`; Laravel juga menolak sesi dengan `emailVerified !== true`. | `auth-service/src/auth.ts`, `app/Services/BetterAuthSessionService.php` |
| QA-05 | auth-service menangani preflight `OPTIONS /api/auth/*` untuk origin trusted → `204` + `Access-Control-Allow-Origin`/`Allow-Credentials`/`Allow-Methods`/`Allow-Headers`; origin asing → `403` tanpa ACAO; respons aktual membawa ACAO + `Access-Control-Expose-Headers: set-auth-token`. Laravel `config/cors.php` memasukkan `APP_URL` + `CORS_ALLOWED_ORIGINS` + `BETTER_AUTH_TRUSTED_ORIGINS`; preflight route PoC → 204 untuk origin yang diizinkan. | `auth-service/src/server.ts`, `auth-service/src/auth.ts`, `config/cors.php` |
| QA-06 | Hook `after` `/change-password` menghapus semua sesi user selain sesi yang dipakai mengganti password; default T1 tetap 200, T2 (sesi lain) 401. Bila klien mengirim `revokeOtherSessions: true`, perilaku rotasi bawaan better-auth dipertahankan. Kebijakan password juga berlaku di change-password. | `auth-service/src/auth.ts` |
| QA-12 | `update-user` dan `sign-up` memvalidasi `name`/`image` sebelum better-auth: name 50 KB, NUL, zero-width, bidi, array/object → `400` (bukan `500`); image 60 KB/`javascript:`/`data:text/html` → `400`; image hanya URL `http(s)` atau `data:image/...;base64` ≤ 2048 karakter; nama Unicode/emoji valid tetap diterima. | `auth-service/src/server.ts` |
| QA-13 | Hook `after` `/change-password` mengenali `APIError`: current password salah (`400 INVALID_PASSWORD`) tidak lagi mencabut sesi lain; password berhasil tetap mencabut sesi lain. Hook `/reset-password` membaca field `newPassword` yang benar. | `auth-service/src/auth.ts` |
| SEC-11 | Bila `BETTER_AUTH_URL=https://...`, cookie sesi better-auth otomatis memakai `Secure` dan prefix `__Secure-` (diuji); bila `http://...` cookie tanpa `Secure` dan ini hanya untuk localhost/dev. Tidak ada TLS termination di Node; produksi gunakan reverse proxy TLS + `BETTER_AUTH_URL` https. | `auth-service/src/auth.ts` (perilaku library), docs ini |
| OP-06 | Endpoint `/revoke-session` diganti: hanya sesi milik user yang sedang login yang dapat dicabut; token user lain/tidak ada → `404 {"code":"SESSION_NOT_FOUND"}` (bukan sukses palsu). `/revoke-sessions` dan `/revoke-other-sessions` tetap tersedia. | `auth-service/src/auth.ts` |
| SEC-12 | Dicek ulang: outbox/`.env` 600, folder outbox 700; mode SQLite test 600/700 di-assert test feature. Runtime default MariaDB tanpa file SQLite. | `auth-service/src/auth.ts`, `auth-service/src/database.ts`, `tests/Feature/BetterAuthPoCIntegrationTest.php` |

## File penting

| File | Fungsi |
|---|---|
| `auth-service/src/auth.ts` | konfigurasi `betterAuth` (database MariaDB default, secret divalidasi, baseURL, trustedOrigins, emailAndPassword + verification/outbox, password policy, hook revoke sesi, plugin `revoke-session`, rateLimit, bearer + customSession, disabledPaths list-sessions) |
| `auth-service/src/database.ts` | pemilih koneksi: MariaDB via pool `mysql2` (library klien, default) atau SQLite test lokal via `AUTH_DB_DRIVER=sqlite`; validasi koneksi dan pool close |
| `auth-service/src/migrate.ts` | migrasi schema better-auth ke MariaDB (atau SQLite mode test); menutup pool setelah selesai |
| `auth-service/src/server.ts` | HTTP server Node: `/health`, limit body 64 KB, validasi name/email, error URL → 400, CORS/preflight trusted origin, delegate `/api/auth/*` |
| `auth-service/.env.example` | template env (`PORT`, `BETTER_AUTH_URL`, `LARAVEL_APP_URL`, `BETTER_AUTH_TRUSTED_ORIGINS`, `BETTER_AUTH_SECRET` kosong, `BETTER_AUTH_IP_HEADERS`, `BETTER_AUTH_TRUSTED_PROXIES`, `AUTH_DB_DRIVER/HOST/PORT/NAME/USER/PASSWORD/POOL_SIZE`, `AUTH_OUTBOX_PATH`) |
| `auth-service/package.json` | scripts `migrate`, `start`, `typecheck`; better-auth `^1.7.30`, `mysql2` runtime, zod; `better-sqlite3` hanya devDependency untuk test lokal |
| `config/better_auth.php` | konfigurasi resource server Laravel (timeout default 2) |
| `config/cors.php` | allowlist CORS Laravel (APP_URL + env CORS/trusted origins) |
| `app/Services/BetterAuthSessionService.php` | klien introspeksi `get-session` + validasi sesi/emailVerified + tanpa redirect |
| `app/Http/Middleware/EnsureBetterAuthSession.php` | middleware PoC (format token, 401/503) |
| `app/Providers/AppServiceProvider.php` | named limiter `better-auth-ping`, `better-auth-me` |
| `bootstrap/app.php` | alias middleware `better.auth` |
| `routes/api.php` | route `/api/better-auth/ping` dan `/api/better-auth/me` |
| `tests/Feature/BetterAuthPoCIntegrationTest.php` | feature test (26 tests) parallel-safe; test memakai SQLite sementara eksplisit (`AUTH_DB_DRIVER=sqlite`) |
| `scripts/e2e-better-auth.sh` | e2e curl start/stop better-auth + Laravel, termasuk verifikasi token dari outbox dan preflight CORS |

## Konfigurasi env

`auth-service/.env` (salin dari `.env.example`, gitignored):

| Key | Default | Keterangan |
|---|---|---|
| `PORT` | `3011` | port service Node |
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` | baseURL service; https → cookie Secure/`__Secure-` |
| `LARAVEL_APP_URL` | `http://127.0.0.1:8011` | origin Laravel yang di-trust (`trustedOrigins`) |
| `BETTER_AUTH_TRUSTED_ORIGINS` | (kosong) | origin browser tambahan dipisah koma; tanpa wildcard |
| `BETTER_AUTH_SECRET` | (wajib diisi) | `openssl rand -hex 32`; placeholder/kosong ditolak saat start; JANGAN commit |
| `BETTER_AUTH_IP_HEADERS` | (kosong) | header IP dari proxy tepercaya, mis. `cf-connecting-ip`; kosong = abaikan `X-Forwarded-For` klien (anti bypass rate limit) |
| `BETTER_AUTH_TRUSTED_PROXIES` | (kosong) | IP/CIDR reverse proxy resmi, dipisah koma; hanya dipakai bila header IP dikonfigurasi |
| `AUTH_DB_DRIVER` | `mariadb` | `mariadb` (default produksi) atau `sqlite` khusus test lokal |
| `AUTH_DB_HOST` | `127.0.0.1` | host MariaDB |
| `AUTH_DB_PORT` | `3306` | port MariaDB |
| `AUTH_DB_NAME` | `dharmasagi_auth` | database khusus better-auth (pisah dari DB DMI) |
| `AUTH_DB_USER` | `dharmasagi_auth` | user MariaDB untuk service auth |
| `AUTH_DB_PASSWORD` | (kosong) | password user MariaDB; jangan commit |
| `AUTH_DB_POOL_SIZE` | `5` | ukuran pool koneksi |
| `AUTH_DB_PATH` | `../storage/better-auth/test.sqlite` | hanya dipakai bila `AUTH_DB_DRIVER=sqlite` (test lokal; file sementara) |
| `AUTH_OUTBOX_PATH` | `../storage/better-auth/outbox.jsonl` | outbox lokal verifikasi email/notifikasi duplikat (600, folder 700) |

`.env` DMI / `.env.example` (tambahan, semuanya opsional dengan default):

| Key | Default |
|---|---|
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` |
| `BETTER_AUTH_SESSION_PATH` | `/api/auth/get-session` |
| `BETTER_AUTH_TIMEOUT` | `2` |
| `BETTER_AUTH_TRUSTED_ORIGINS` | (kosong) |

## Cara run

### 1. Siapkan database MariaDB

Service auth memakai database terpisah dari DB DMI (default `dharmasagi_auth`):

```sql
CREATE DATABASE dharmasagi_auth CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dharmasagi_auth'@'127.0.0.1' IDENTIFIED BY '<password-kuat>';
GRANT ALL PRIVILEGES ON dharmasagi_auth.* TO 'dharmasagi_auth'@'127.0.0.1';
```

### 2. Service better-auth

```bash
cd /home/hansa/Documents/projekt/dharma-masagi-web/auth-service
cp .env.example .env
# isi BETTER_AUTH_SECRET: openssl rand -hex 32
# isi AUTH_DB_HOST/PORT/NAME/USER/PASSWORD (default: 127.0.0.1:3306/dharmasagi_auth)
npm install                 # runtime: better-auth + mysql2 (klien MariaDB); better-sqlite3 hanya dev
npm run migrate             # migrasi tabel user/session/account/verification ke MariaDB
npm start
# → better-auth service listening on http://127.0.0.1:3011
```

Untuk test lokal tanpa MariaDB, test/e2e dapat memakai SQLite sementara secara eksplisit:
`AUTH_DB_DRIVER=sqlite AUTH_DB_PATH=/tmp/auth-test.sqlite`. Jangan pakai mode itu di produksi/STB.

### 3. Laravel DMI (terminal lain)

```bash
cd /home/hansa/Documents/projekt/dharma-masagi-web
php artisan serve --host=127.0.0.1 --port=8011
# → http://127.0.0.1:8011/api/better-auth/ping
```

### 4. Alur verifikasi email lokal

Sign-up tidak lagi memberi sesi (`token: null`, `emailVerified: false`). Link/token verifikasi ditulis ke outbox:

```bash
# contoh membaca token verifikasi terakhir untuk email tertentu
python3 - "$AUTH_OUTBOX_PATH" user@example.com <<'PY'
import json,sys
for line in open(sys.argv[1]):
    e=json.loads(line)
    if e.get("type")=="verification" and e.get("email")==sys.argv[2]:
        print(e["token"])
PY
# lalu:
curl -sS -G --data-urlencode "token=<TOKEN>" \
  http://127.0.0.1:3011/api/auth/verify-email
# setelah itu sign-in/email mengembalikan token sesi 32 karakter
```

### 5. E2E curl (start/stop sendiri kedua service; port 3011/8011, override `AUTH_PORT`/`LARAVEL_PORT`)

```bash
bash scripts/e2e-better-auth.sh
```

Skrip menolak jalan bila port sudah dipakai, menyalakan service, menjalankan alur sign-up → cek `token: null` → sign-in sebelum verifikasi 403 → verifikasi token dari outbox → sign-in 200 → get-session → preflight CORS kedua service → sign-up duplikat 200 → password lemah 400 → `/me` 200 → sign-out → `/me` 401. **Default e2e memakai MariaDB**: bila `AUTH_DB_HOST` tidak di-set dan Docker tersedia, skrip menyalakan `mariadb:10.11` sementara lalu menghapusnya saat selesai; bila MariaDB infra sudah ada, set `AUTH_DB_HOST/PORT/NAME/USER/PASSWORD`. Untuk lokal tanpa Docker/MariaDB: `AUTH_DB_DRIVER=sqlite bash scripts/e2e-better-auth.sh` (file SQLite + outbox di `$TMP_DIR`). Bila `BETTER_AUTH_SECRET` tak di-set, skrip membuat secret sementara khusus proses e2e.

## Hasil verifikasi

### Feature test PoC

```text
$ php artisan test --filter=BetterAuthPoCIntegrationTest
Tests:    26 passed (393 assertions)
```

Cakupan tambahan LOW/INFO: sign-up email baru vs terdaftar seragam 200 + outbox notifikasi; email belum verifikasi sign-in 403 `EMAIL_NOT_VERIFIED`; token outbox → verify 200 → sign-in 200 → `/me` 200; password lemah/umum 400 (`WEAK_PASSWORD`) dan password pendek `PASSWORD_TOO_SHORT`; change-password T1 tetap 200 dan T2 401, password lama 401/password baru 200; change-password gagal 400 tidak mencabut sesi lain; update-user/sign-up name/image tidak valid 400; revoke-session lintas user/tidak ada 404, sesi sendiri 200; preflight CORS auth-service trusted 204 + untrusted 403 tanpa ACAO; preflight CORS Laravel 204; rotasi `X-Forwarded-For` palsu tetap kena 429 (tidak bypass rate limit); cookie `Secure` + prefix `__Secure-` saat `BETTER_AUTH_URL` https; mode DB/outbox 600 dan folder 700.

Test aman `paratest -p 4`: setiap test yang butuh service menyalakan instance sendiri di port dinamis + SQLite/outbox sementara (eksplisit `AUTH_DB_DRIVER=sqlite`), dimatikan di `finally`. Runtime service default tetap MariaDB.

### Full suite DMI

```text
$ php -d opcache.enable_cli=1 vendor/bin/paratest -p 4 --no-coverage
OK, but some tests were skipped!
Tests: 810, Assertions: 4596, Skipped: 3.
```

(3 skipped adalah kondisi pre-existing suite; tidak ada test lama yang diubah/dihapus.)

### E2E curl (`bash scripts/e2e-better-auth.sh`)

```text
MariaDB sementara: mariadb:10.11 di 127.0.0.1:<port>
better-auth schema migrated (mariadb): 127.0.0.1:<port>/dharmasagi_auth
OK: POST /api/auth/sign-up/email -> HTTP 200
OK: POST /api/auth/sign-in/email (belum verifikasi) -> HTTP 403
OK: GET /api/auth/verify-email (token outbox) -> HTTP 200
OK: POST /api/auth/sign-in/email (terverifikasi) -> HTTP 200
OK: GET /api/auth/get-session -> HTTP 200
OK: OPTIONS auth-service /api/auth/sign-in/email -> HTTP 204
OK: OPTIONS Laravel /api/better-auth/me -> HTTP 204
OK: POST /api/auth/sign-up/email (duplikat) -> HTTP 200
OK: POST /api/auth/sign-up/email (password lemah) -> HTTP 400
OK: GET /api/better-auth/me (no token) -> HTTP 401
OK: GET /api/better-auth/me (valid token) -> HTTP 200
OK: POST /api/auth/sign-out -> HTTP 200
OK: GET /api/better-auth/me (after logout) -> HTTP 401
E2E PASS: register -> verifikasi outbox -> login -> me 200 -> logout -> me 401
```

`npm run typecheck` di `auth-service/`: exit 0. Setelah test/e2e: port 3011/8011 bebas, proses yang dinyalakan test/e2e berhenti.

## Batasan PoC / sisa yang belum di-fix

- **Outbox lokal menggantikan email**: token/link verifikasi tersimpan plaintext di `outbox.jsonl` (mode 600) dan tidak dibersihkan otomatis. Ini setara isi email; untuk produksi pakai provider email, retensi/cleanup, dan rate limit kirim ulang. `sendOnSignIn` mengirim ulang link saat sign-in belum verifikasi.
- **Enumeration**: status/body sign-up sudah seragam, tetapi kanal timing (hash vs hash+insert/outbox) belum diuji formal; sign-up dibatasi 10/menit/IP. `/sign-up` masih terbuka untuk registrasi publik (tidak ada allowlist/invite), sesuai desain PoC.
- **Password policy lokal**: min 12/max 128 + daftar password umum/lemah lokal. Belum ada cek breach (HIBP) dan belum ada password reset (tidak ada `sendResetPassword`), social login, atau 2FA.
- **Token sesi tetap plaintext di tabel `session` MariaDB** (desain default library); `get-session` tanpa token, `list-sessions` 404. Backup DB MariaDB = setara kredensial aktif; batasi akses user DB dan backup terenkripsi.
- **Cookie lintas origin/situs**: auth-service mengizinkan preflight + credentials untuk origin trusted; cookie `SameSite=Lax`/`Secure` mengikuti `BETTER_AUTH_URL`. Untuk domain lintas situs tetap perlu HTTPS + konfigurasi domain/cookie/ reverse proxy; alur yang diuji memakai Bearer.
- **TLS**: Node hanya bind `127.0.0.1` HTTP polos. Bila `BETTER_AUTH_URL=https://...`, cookie memakai `Secure`/`__Secure-`; di produksi wajib reverse proxy TLS dan jangan memakai `http://`.
- **Rate limit in-memory per proses**: state hilang saat restart dan tidak dibagi antar instance. Produksi butuh storage DB/redis + rate limit reverse proxy. Default PoC mengabaikan `X-Forwarded-For` klien; bila di belakang proxy, set `BETTER_AUTH_IP_HEADERS` + `BETTER_AUTH_TRUSTED_PROXIES` agar IP klien asli yang dipakai (jangan percaya header yang bisa diisi klien).
- **Introspeksi per-request**: timeout default 2 detik; belum ada cache/circuit breaker (sengaja tanpa cache agar sign-out langsung berlaku).
- **Revoke-session**: endpoint sekarang hanya untuk sesi milik user yang login (404 untuk token asing/tidak ada); belum ada UI daftar perangkat karena `list-sessions` dimatikan.
- **Identitas terpisah**: tabel user/session better-auth di database MariaDB terpisah (`dharmasagi_auth`) dari `users` DMI; tidak ada sinkronisasi/SSO/mapping uid ke Sanctum.
- **Dependency advisory (SEC-13)**: `npm audit`/`composer audit` belum dijalankan di lingkungan ini; bukan klaim aman/rentan.
- **DB Laravel lokal vs produksi**: checkout dev ini `.env` memakai `DB_CONNECTION=sqlite` (`database/database.sqlite` untuk DMI lokal); `.env.example` produksi `DB_CONNECTION=mariadb`. Itu bukan database better-auth. File sisa `storage/better-auth/auth.sqlite` sudah dihapus dan runtime default better-auth tidak lagi membuatnya (hanya mode test eksplisit).
- **Operasional**: MariaDB sudah menjadi backend default (pool klien `mysql2`); tetap perlu service terkelola (systemd), backup terenkripsi DB auth, migrasi/role DB terpisah, audit log, dan observability. SQLite hanya fallback test lokal eksplisit, bukan target STB.
