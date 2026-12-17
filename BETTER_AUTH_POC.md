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
   /api/auth/* DMI             (TETAP Sanctum, tidak disentuh)         ├─ Google OAuth opsional (sign-up/sign-in)
                                                                        ├─ bearer + customSession (strip token)
                                                                        ├─ password policy + revoke sesi saat ganti password
                                                                        └─ MariaDB (mysql2 + Kysely), tanpa driver lain
```

- **Service better-auth** (`auth-service/`): TypeScript/Node, `betterAuth()` email+password dengan email verification, Google OAuth opsional, plugin `bearer`, `customSession` (strip `session.token` dari `get-session`), plugin hardening `revoke-session`, `list-sessions` dinonaktifkan, **MariaDB** via library klien `mysql2` + Kysely (hanya MariaDB; tidak ada fallback), `baseURL` + `trustedOrigins`. Port default `3011`. Scripts npm: `migrate`, `start`, `typecheck`.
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
| SEC-02 / QA-07 / R2-01 | secret placeholder/kosong/berulang ditolak; R2-01: wajib 64+ karakter hex atau 43+ base64/URL-safe, serta menolak pola periodik, rangkaian karakter, dan kata mudah ditebak; `.env.example` tidak lagi berisi nilai placeholder yang lolos validasi | `auth-service/src/auth.ts`, `auth-service/.env.example` |
| SEC-03 / OP-01 / QA-11 | `rateLimit.enabled=true` eksplisit (tidak bergantung `NODE_ENV=production`), window 60s max 60, `customRules`: `/sign-in/email` 10/60s dan `/sign-up/email` 10/60s per IP; 11th sign-in salah → 429 + `X-Retry-After`. `advanced.ipAddress.ipAddressHeaders` default kosong → `X-Forwarded-For` dari klien diabaikan (rotasi header tidak mem-bypass limit); di belakang reverse proxy, isi `BETTER_AUTH_IP_HEADERS` + `BETTER_AUTH_TRUSTED_PROXIES`. | `auth-service/src/auth.ts`, `auth-service/.env.example` |
| SEC-04 | route ping/me punya throttle named per-IP (60/menit, 30/menit); token format divalidasi sebelum outbound; timeout default 2 detik | `routes/api.php`, `app/Providers/AppServiceProvider.php`, `app/Http/Middleware/EnsureBetterAuthSession.php`, `config/better_auth.php`, `.env.example` |
| QA-02 / OP-02 | body request dibatasi 64 KB → `413`; `name` wajib non-kosong, tanpa control char, max 200; `email` max 254 + format wajar; divalidasi sebelum better-auth | `auth-service/src/server.ts` |
| QA-03 / SEC-10 | `get-session` tidak lagi mengembalikan `session.token` (plugin `customSession`); `GET /api/auth/list-sessions` dinonaktifkan (404); `.env` 600, outbox 600/folder 700 | `auth-service/src/auth.ts` |
| SEC-05 | respons auth-service 401/403 → 401; 5xx/3xx/429/malformed → 503 (bukan 401) | `app/Services/BetterAuthSessionService.php`, `app/Http/Middleware/EnsureBetterAuthSession.php` |
| SEC-06 | validasi `session.userId === user.id` dan `session.expiresAt` belum lewat; tidak konsisten/kedaluwarsa → 401 | `app/Services/BetterAuthSessionService.php` |
| SEC-07 | HTTP client introspeksi memakai `withoutRedirecting()`; 3xx → 503 | `app/Services/BetterAuthSessionService.php` |
| QA-08 | alias middleware `better.auth` didaftarkan | `bootstrap/app.php` |
| SEC-12 | `.env`, outbox 600 + folder outbox 700. Runtime MariaDB tidak membuat file database di repo; akses DB lewat kredensial AUTH_DB_*. | `auth-service/src/auth.ts`, `auth-service/src/database.ts` |

### LOW / INFO (lanjutan)

| ID | Perbaikan | File |
|---|---|---|
| SEC-08 / QA-10 | Sign-up email baru dan email terdaftar (case-insensitive) sama-sama `200`, `token: null`, bentuk `user` identik; tidak ada `USER_ALREADY_EXISTS`. Email terdaftar mendapat notifikasi `existing-user-sign-up` di outbox lokal; email baru mendapat `verification`. Memakai perilaku better-auth: `autoSignIn: false` + `requireEmailVerification: true` + `onExistingUserSignUp`. | `auth-service/src/auth.ts` |
| SEC-09 / OP-03 / OP-04 / OP-05 | `minPasswordLength: 12`, `maxPasswordLength: 128`, kebijakan password lemah/umum ditolak (kode `WEAK_PASSWORD`) untuk sign-up, change-password, set-password, reset-password; `requireEmailVerification: true`; `autoSignIn: false`; `sendOnSignUp`/`sendOnSignIn`; `autoSignInAfterVerification: false`; sign-in belum verifikasi → `403 EMAIL_NOT_VERIFIED`; Laravel juga menolak sesi dengan `emailVerified !== true`. | `auth-service/src/auth.ts`, `app/Services/BetterAuthSessionService.php` |
| QA-05 | auth-service menangani preflight `OPTIONS /api/auth/*` untuk origin trusted → `204` + `Access-Control-Allow-Origin`/`Allow-Credentials`/`Allow-Methods`/`Allow-Headers`; origin asing → `403` tanpa ACAO; respons aktual membawa ACAO. `set-auth-token` tetap dikirim untuk klien non-browser, tetapi tidak di-expose lewat CORS ke origin lintas origin (HTTPOnly tetap terlindungi). Laravel `config/cors.php` memasukkan `APP_URL` + `CORS_ALLOWED_ORIGINS` + `BETTER_AUTH_TRUSTED_ORIGINS`; preflight route PoC → 204 untuk origin yang diizinkan. | `auth-service/src/server.ts`, `auth-service/src/auth.ts`, `config/cors.php` |
| QA-06 | Hook `after` `/change-password` menghapus semua sesi user selain sesi yang dipakai mengganti password; default T1 tetap 200, T2 (sesi lain) 401. Bila klien mengirim `revokeOtherSessions: true`, perilaku rotasi bawaan better-auth dipertahankan. Kebijakan password juga berlaku di change-password. | `auth-service/src/auth.ts` |
| QA-12 / R2-02 | `update-user` dan `sign-up` memvalidasi `name`/`image` sebelum better-auth: name 50 KB, NUL, zero-width, bidi, array/object, dan `<`/`>` → `400` (bukan `500`); image 60 KB/`javascript:`/`data:text/html` → `400`; image hanya URL HTTPS publik (tanpa IP literal/localhost/internal) atau `data:image/...;base64` ≤ 2048 karakter; `BETTER_AUTH_IMAGE_HOSTS` opsional untuk allowlist; nama Unicode/emoji valid tetap diterima. | `auth-service/src/server.ts`, `auth-service/.env.example` |
| QA-13 | Hook `after` `/change-password` mengenali `APIError`: current password salah (`400 INVALID_PASSWORD`) tidak lagi mencabut sesi lain; password berhasil tetap mencabut sesi lain. Hook `/reset-password` membaca field `newPassword` yang benar. | `auth-service/src/auth.ts` |
| SEC-11 | Bila `BETTER_AUTH_URL=https://...`, cookie sesi better-auth otomatis memakai `Secure` dan prefix `__Secure-` (diuji); bila `http://...` cookie tanpa `Secure` dan ini hanya untuk localhost/dev. Tidak ada TLS termination di Node; produksi gunakan reverse proxy TLS + `BETTER_AUTH_URL` https. | `auth-service/src/auth.ts` (perilaku library), docs ini |
| OP-06 | Endpoint `/revoke-session` diganti: hanya sesi milik user yang sedang login yang dapat dicabut; token user lain/tidak ada → `404 {"code":"SESSION_NOT_FOUND"}` (bukan sukses palsu). `/revoke-sessions` dan `/revoke-other-sessions` tetap tersedia. | `auth-service/src/auth.ts` |
| SEC-12 | Dicek ulang: outbox/`.env` 600, folder outbox 700; feature test meng-assert 600/700. Runtime MariaDB tanpa file database di repo. | `auth-service/src/auth.ts`, `auth-service/src/database.ts`, `tests/Feature/BetterAuthPoCIntegrationTest.php` |
| R2-03 | 429 dari middleware throttle dirender bersih (JSON API / teks web) dengan `Retry-After`; tidak membocorkan `ThrottleRequestsException`, path vendor, atau stack walau `APP_DEBUG=true`; `.env.example` produksi tetap `APP_DEBUG=false`. | `bootstrap/app.php`, `tests/Feature/BetterAuthPoCIntegrationTest.php` |

## Audit ulang backend (2026-12-17)

- **Database**: auth-service hanya MariaDB (`mysql2` + Kysely). Semua jalur/driver database file lokal dan dependency-nya sudah dihapus dari auth-service, env, e2e, docs, dan test (diverifikasi dengan grep; hasil kosong).
- **Google OAuth**: hanya aktif bila `GOOGLE_CLIENT_ID` + `GOOGLE_CLIENT_SECRET` keduanya diisi; tanpa kredensial endpoint membalas `400 GOOGLE_NOT_CONFIGURED` (service tetap hidup). Provider memakai `requireEmailVerification: true`; account linking mensyaratkan email lokal dan email Google terverifikasi. Client secret tidak pernah dikembalikan di respons/URL.
- **Dependency audit**: `composer audit` menemukan 39 advisory pada 9 paket (Laravel 12.74.0, Symfony 7.4.x, Guzzle 7.17.0, Carbon 3.15.1); diupdate patch-level ke Laravel 12.77.0, Symfony 7.4.27, Guzzle 7.19.1, Carbon 3.15.2 → `composer audit` 0 advisory. `npm audit --omit=dev` → 0 vulnerabilities.
- **Hardening lanjutan**: rate limit memakai IP socket via header internal `x-dmi-socket-ip` yang ditimpa server (header kiriman klien tidak dipercaya); callback URL dengan karakter kontrol ditolak `403 INVALID_CALLBACK_URL` (bukan 500); `/api/better-auth/me` menerima token sesi bertanda tangan `<raw>.<signature>` dari `set-auth-token`/cookie flow yang diteruskan sebagai Bearer.
- **Sisa**: uji callback Google penuh tetap manual dengan credentials asli; rate limit in-memory; outbox plaintext; lihat bagian Batasan di bawah.

## File penting

| File | Fungsi |
|---|---|
| `auth-service/src/auth.ts` | konfigurasi `betterAuth` (database MariaDB default, secret divalidasi, baseURL, trustedOrigins, emailAndPassword + verification/outbox, password policy, hook revoke sesi, plugin `revoke-session`, rateLimit, bearer + customSession, disabledPaths list-sessions) |
| `auth-service/src/database.ts` | koneksi MariaDB saja: pool `mysql2` (klien protokol MariaDB), validasi `SELECT 1`, tanpa driver alternatif; `closeAuthDatabase()` menutup pool |
| `auth-service/src/migrate.ts` | migrasi schema better-auth ke MariaDB; menutup pool setelah selesai |
| `auth-service/src/server.ts` | HTTP server Node: `/health`, limit body 64 KB, validasi name/email/image (R2-02), error URL → 400, CORS/preflight trusted origin, delegate `/api/auth/*` |
| `auth-service/.env.example` | template env (`PORT`, `BETTER_AUTH_URL`, `LARAVEL_APP_URL`, `BETTER_AUTH_TRUSTED_ORIGINS`, `BETTER_AUTH_SECRET` kosong, `BETTER_AUTH_IMAGE_HOSTS`, `BETTER_AUTH_IP_HEADERS`, `BETTER_AUTH_TRUSTED_PROXIES`, `AUTH_DB_HOST/PORT/NAME/USER/PASSWORD/POOL_SIZE`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `AUTH_OUTBOX_PATH`) |
| `auth-service/package.json` | scripts `migrate`, `start`, `typecheck`; runtime better-auth `^1.7.30`, `mysql2`, `dotenv`, `zod`, `tsx`; devDependencies hanya typescript/@types/node |
| `config/better_auth.php` | konfigurasi resource server Laravel (timeout default 2) |
| `config/cors.php` | allowlist CORS Laravel (APP_URL + env CORS/trusted origins) |
| `app/Services/BetterAuthSessionService.php` | klien introspeksi `get-session` + validasi sesi/emailVerified + tanpa redirect |
| `app/Http/Middleware/EnsureBetterAuthSession.php` | middleware PoC (format token, 401/503) |
| `app/Providers/AppServiceProvider.php` | named limiter `better-auth-ping`, `better-auth-me` |
| `bootstrap/app.php` | alias middleware `better.auth` |
| `routes/api.php` | route `/api/better-auth/ping` dan `/api/better-auth/me` |
| `tests/Feature/BetterAuthPoCIntegrationTest.php` | feature test parallel-safe; menyalakan satu container `mariadb:10.11` sementara per proses (atau `BETTER_AUTH_TEST_USE_EXISTING_DB=1` + `AUTH_DB_*`), tiap test memakai port auth-service dinamis + outbox sementara |
| `scripts/e2e-better-auth.sh` | e2e curl start/stop better-auth + Laravel, termasuk verifikasi token dari outbox dan preflight CORS |

## Konfigurasi env

`auth-service/.env` (salin dari `.env.example`, gitignored):

| Key | Default | Keterangan |
|---|---|---|
| `PORT` | `3011` | port service Node |
| `BETTER_AUTH_HOST` | `127.0.0.1` | alamat bind; default loopback. Di STB produksi diisi `0.0.0.0` agar browser bisa memanggil `/api/auth/*` di port 3011 |
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` | baseURL service; https → cookie Secure/`__Secure-` |
| `LARAVEL_APP_URL` | `http://127.0.0.1:8011` | origin Laravel yang di-trust (`trustedOrigins`) |
| `BETTER_AUTH_TRUSTED_ORIGINS` | (kosong) | origin browser tambahan dipisah koma; tanpa wildcard |
| `BETTER_AUTH_SECRET` | (wajib diisi) | 64+ karakter hex (`openssl rand -hex 32`) atau 43+ base64/URL-safe (`openssl rand -base64 32`); placeholder/kosong/pola mudah ditebak ditolak saat start; JANGAN commit |
| `BETTER_AUTH_IMAGE_HOSTS` | (kosong) | opsional: allowlist host image profil dipisah koma; awali titik untuk subdomain; kosong = semua URL HTTPS publik (IP literal/localhost/internal tetap ditolak) |
| `BETTER_AUTH_IP_HEADERS` | (kosong) | header IP dari proxy tepercaya, mis. `cf-connecting-ip`; kosong = abaikan `X-Forwarded-For` klien (anti bypass rate limit) |
| `BETTER_AUTH_TRUSTED_PROXIES` | (kosong) | IP/CIDR reverse proxy resmi, dipisah koma; hanya dipakai bila header IP dikonfigurasi |
| `GOOGLE_CLIENT_ID` | (kosong) | OAuth client ID Google (Web). Kosong = Google nonaktif |
| `GOOGLE_CLIENT_SECRET` | (kosong) | OAuth client secret Google; jangan commit. Kosong = Google nonaktif |
| `AUTH_DB_HOST` | `127.0.0.1` | host MariaDB |
| `AUTH_DB_PORT` | `3306` | port MariaDB |
| `AUTH_DB_NAME` | `dharmasagi_auth` | database khusus better-auth (pisah dari DB DMI) |
| `AUTH_DB_USER` | `dharmasagi_auth` | user MariaDB untuk service auth |
| `AUTH_DB_PASSWORD` | (kosong) | password user MariaDB; jangan commit |
| `AUTH_DB_POOL_SIZE` | `5` | ukuran pool koneksi |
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
# isi BETTER_AUTH_SECRET: openssl rand -hex 32 (atau openssl rand -base64 32)
# isi AUTH_DB_HOST/PORT/NAME/USER/PASSWORD (default: 127.0.0.1:3306/dharmasagi_auth)
npm install                 # runtime: better-auth + mysql2 (klien MariaDB)
npm run migrate             # migrasi tabel user/session/account/verification ke MariaDB
npm start
# → better-auth service listening on http://127.0.0.1:3011
```

### 3. Laravel DMI (terminal lain)

```bash
cd /home/hansa/Documents/projekt/dharma-masagi-web
php artisan serve --host=127.0.0.1 --port=8011
# → http://127.0.0.1:8011/api/better-auth/ping
```

### 4. Google OAuth (sign-up/sign-in)

Google hanya aktif bila `GOOGLE_CLIENT_ID` **dan** `GOOGLE_CLIENT_SECRET` diisi di `auth-service/.env`. Bila kosong, endpoint Google tidak dibuat, dan `POST /api/auth/sign-in/social` dengan `provider: "google"` membalas `400 {"code":"GOOGLE_NOT_CONFIGURED","message":"..."}` tanpa membuat service crash. Tidak perlu migrasi tambahan: tabel `user/account/session/verification` yang sama dipakai.

Langkah Google Cloud Console:

1. Buka Google Cloud Console → **APIs & Services** → **OAuth consent screen**. Pilih External (atau Internal untuk Workspace), isi app name/support email/developer email, tambahkan scope `email`, `profile`, `openid`, lalu simpan. Untuk uji lokal, tambahkan akun Google penguji di **Test users** bila status aplikasi masih Testing.
2. **APIs & Services** → **Credentials** → **Create credentials** → **OAuth client ID** → Application type **Web**.
3. **Authorized JavaScript origins**: `http://localhost:3011` (dev) dan domain frontend produksi.
4. **Authorized redirect URIs**: `http://localhost:3011/api/auth/callback/google` (dev) dan `https://<domain-produksi>/api/auth/callback/google`. Nilainya harus persis `{BETTER_AUTH_URL}/api/auth/callback/google`; `localhost` dan `127.0.0.1` adalah origin berbeda. Bila `BETTER_AUTH_URL` memakai `http://127.0.0.1:3011`, daftarkan URL `127.0.0.1` itu juga.
5. Salin **Client ID** dan **Client secret** ke `auth-service/.env`:

```dotenv
GOOGLE_CLIENT_ID=<client-id>.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=<client-secret>
BETTER_AUTH_URL=http://localhost:3011
```

6. Restart service (`npm start`). Bila frontend berjalan di origin lain, tambahkan origin itu ke `BETTER_AUTH_TRUSTED_ORIGINS` (dipisah koma, tanpa wildcard).

Alur redirect (**cookie**):

- Browser/SPA memanggil `POST /api/auth/sign-in/social` dengan body `{"provider":"google","callbackURL":"/dashboard"}` dan header `Origin` yang di-trust. Respons `200` berisi `url` ke `https://accounts.google.com/o/oauth2/v2/auth` (memuat `client_id`, `redirect_uri=.../api/auth/callback/google`, `state`, scope `email profile openid`); header `Location` juga di-set.
- Browser diarahkan ke Google, pengguna login/consent, lalu Google redirect ke callback. better-auth memverifikasi state + PKCE, menukar code, membuat/menautkan `account` Google, membuat sesi, dan men-set cookie sesi (HttpOnly; `Secure`/`__Secure-` bila `BETTER_AUTH_URL` https). Request berikutnya ke auth-service memakai cookie dengan `credentials: "include"`; origin klien harus ada di `trustedOrigins` (`LARAVEL_APP_URL`, `BETTER_AUTH_URL`, `BETTER_AUTH_TRUSTED_ORIGINS`).
- **Account linking**: `account.accountLinking.enabled=true` dan `requireLocalEmailVerified=true`. Akun Google hanya ditautkan otomatis ke user lokal yang `emailVerified=true` dan email Google terverifikasi (`email_verified` dari Google); user lokal yang belum terverifikasi tidak ditautkan. Provider Google juga memakai `requireEmailVerification: true`, jadi sesi Google tidak dibuat bila Google melaporkan email belum terverifikasi.

Alur **bearer** untuk `/api/better-auth/me`:

- `GET /api/better-auth/me` di Laravel memverifikasi `Authorization: Bearer <token sesi 32 karakter>` dengan memanggil `get-session` auth-service. Pemeriksaan ini tidak bergantung provider: token sesi hasil Google tersimpan di tabel `session` yang sama dan diterima seperti sesi email+password.
- Redirect flow di browser menghasilkan cookie HttpOnly, jadi token mentah tidak dapat dibaca JavaScript. Untuk klien bearer, gunakan Google **ID token** (Google Identity Services): `POST /api/auth/sign-in/social` dengan `{"provider":"google","idToken":{"token":"<google-id-token>"},"callbackURL":"/dashboard"}`; better-auth memverifikasi ID token terhadap `GOOGLE_CLIENT_ID`, lalu membalas `200` berisi `token` sesi 32 karakter + `user`. Token itu dipakai sebagai `Authorization: Bearer <token>` ke `/api/better-auth/me`.
- Respons yang men-set cookie sesi juga membawa header `set-auth-token` untuk klien non-browser; header itu sengaja tidak di-expose lewat CORS ke origin SPA, dan bukan pengganti cookie HttpOnly di browser.

Uji callback penuh (login + consent + callback Google) membutuhkan Client ID/Secret asli dan interaksi browser; test otomatis hanya memverifikasi pembentukan URL authorization (dengan kredensial dummy) serta error jelas saat kredensial kosong.

### 5. Alur verifikasi email lokal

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

### 6. E2E curl (start/stop sendiri kedua service; port 3011/8011, override `AUTH_PORT`/`LARAVEL_PORT`)

```bash
bash scripts/e2e-better-auth.sh
```

Skrip menolak jalan bila port sudah dipakai, menyalakan service, menjalankan alur sign-up → cek `token: null` → sign-in sebelum verifikasi 403 → verifikasi token dari outbox → sign-in 200 → get-session → preflight CORS kedua service → sign-up duplikat 200 → password lemah 400 → `/me` 200 → sign-out → `/me` 401. **E2E hanya memakai MariaDB**: bila `AUTH_DB_HOST` tidak di-set dan Docker tersedia, skrip menyalakan `mariadb:10.11` sementara lalu menghapusnya saat selesai; bila MariaDB infra sudah ada, set `AUTH_DB_HOST/PORT/NAME/USER/PASSWORD`. Bila MariaDB/Docker tidak tersedia, skrip gagal dengan pesan jelas. Bila `BETTER_AUTH_SECRET` tak di-set, skrip membuat secret sementara khusus proses e2e.

## Live deployment (STB `100.79.26.53`)

Service berjalan di `/var/www/dharmasagi/auth-service` sebagai unit systemd `dmi-auth.service`. Runtime Node = tarball resmi `nodejs.org` arm64 di `/opt/node` (tidak ada paket node apt di STB):

```bash
# sekali, manual (root@100.79.26.53)
curl -fsSLO https://nodejs.org/dist/v22.23.3/node-v22.23.3-linux-arm64.tar.xz
mkdir -p /opt/node && tar -xJf node-v22.23.3-linux-arm64.tar.xz --strip-components=1 -C /opt/node
```

- DB: `dharmasagi_auth` di MariaDB lokal, user `dharmasagi_auth`@`127.0.0.1` + `@`localhost (password hanya di `auth-service/.env`, mode 600, owner `www-data`).
- Env STB: `BETTER_AUTH_HOST=0.0.0.0`, `BETTER_AUTH_URL=http://100.79.26.53:3011`, `LARAVEL_APP_URL=http://100.79.26.53`, `BETTER_AUTH_TRUSTED_ORIGINS=http://100.79.26.53,http://192.168.1.19`, `AUTH_OUTBOX_PATH=../storage/better-auth/outbox.jsonl`. Route Laravel `/api/better-auth/*` default **nonaktif**; set `BETTER_AUTH_ROUTES_ENABLED=true` di `.env` STB lalu `php artisan config:cache` (deploy membangun ulang cache) bila PoC ingin dipakai. Smoke deploy mengikuti flag: ping harus 200 saat flag aktif, 404 saat nonaktif.
- Laravel memakai default `BETTER_AUTH_URL=http://127.0.0.1:3011` untuk introspeksi `get-session` (loopback tetap listen karena bind `0.0.0.0`); `GET /api/better-auth/me` live membaca token bearer dari auth-service.
- URL live: `http://100.79.26.53:3011/health`, `http://100.79.26.53:3011/api/auth/*` (browser), `http://100.79.26.53/api/better-auth/ping`, `http://100.79.26.53/api/better-auth/me` (Bearer).
- `deploy/deploy.sh` sekarang: preflight `/opt/node/bin/node`; `npm ci` bila hash `auth-service/package-lock.json` berubah (penanda `storage/app/deployed-auth-npm-lock`); sinkron unit `deploy/dmi-auth.service`; `migrate.ts` tiap deploy; `dmi-auth.service` selalu di-restart dan ditunggu `/health` 200; smoke `/api/better-auth/ping` (200 bila `BETTER_AUTH_ROUTES_ENABLED=true`, 404 bila nonaktif) + `:3011/health` + service `dmi-auth`.
- Outbox verifikasi: `/var/www/dharmasagi/storage/better-auth/outbox.jsonl` (folder 700, file 600, owner `www-data`).
- Port 3011 terbuka di Tailscale (`100.79.26.53`) dan LAN (`192.168.1.19`); HTTP polos, sama seperti situs `http://100.79.26.53` (tanpa TLS).
- Google OAuth belum aktif di live: `GOOGLE_CLIENT_ID`/`GOOGLE_CLIENT_SECRET` belum diisi, dan Google menolak redirect URI `http://` non-localhost — butuh domain HTTPS tetap (mis. tunnel/domain) sebelum Google sign-in bisa dipakai end-to-end.

## Hasil verifikasi

### Feature test PoC

```text
$ php artisan test --filter=BetterAuthPoCIntegrationTest
Tests:    31 passed (465 assertions)
```

Cakupan tambahan LOW/INFO: sign-up email baru vs terdaftar seragam 200 + outbox notifikasi; email belum verifikasi sign-in 403 `EMAIL_NOT_VERIFIED`; token outbox → verify 200 → sign-in 200 → `/me` 200; password lemah/umum 400 (`WEAK_PASSWORD`) dan password pendek `PASSWORD_TOO_SHORT`; change-password T1 tetap 200 dan T2 401, password lama 401/password baru 200; change-password gagal 400 tidak mencabut sesi lain; update-user/sign-up name/image tidak valid 400 (termasuk HTML, HTTP, IP literal/localhost); revoke-session lintas user/tidak ada 404, sesi sendiri 200; preflight CORS auth-service trusted 204 + untrusted 403 tanpa ACAO; preflight CORS Laravel 204; rotasi `X-Forwarded-For` palsu tetap kena 429 (tidak bypass rate limit); cookie `Secure` + prefix `__Secure-` saat `BETTER_AUTH_URL` https; outbox 600 dan folder 700; Google configured → 200 dengan URL `accounts.google.com/o/oauth2/v2/auth` + `client_id`/`redirect_uri`/`state`/scope `email profile`; Google tanpa kredensial → `400 GOOGLE_NOT_CONFIGURED` dan `/health` tetap 200.

Test aman `paratest -p 4`: satu container MariaDB sementara per proses test class (Docker `mariadb:10.11`; atau `BETTER_AUTH_TEST_USE_EXISTING_DB=1` + `AUTH_DB_*`), setiap test menyalakan instance auth-service di port dinamis + outbox sementara, dimatikan di `finally`. Bila Docker/MariaDB tidak tersedia, test gagal dengan pesan jelas (tidak ada fallback).

### Full suite DMI

```text
$ php -d opcache.enable_cli=1 vendor/bin/paratest -p 4 --no-coverage
OK, but some tests were skipped!
Tests: 817, Assertions: 4678, Skipped: 3.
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
- **Password policy lokal**: min 12/max 128 + daftar password umum/lemah lokal. Belum ada cek breach (HIBP), password reset (tidak ada `sendResetPassword`), atau 2FA. Google OAuth sudah tersedia sebagai opsi.
- **Token sesi tetap plaintext di tabel `session` MariaDB** (desain default library); `get-session` tanpa token, `list-sessions` 404. Backup DB MariaDB = setara kredensial aktif; batasi akses user DB dan backup terenkripsi.
- **Cookie lintas origin/situs**: auth-service mengizinkan preflight + credentials untuk origin trusted; cookie `SameSite=Lax`/`Secure` mengikuti `BETTER_AUTH_URL`. Untuk domain lintas situs tetap perlu HTTPS + konfigurasi domain/cookie/ reverse proxy; alur yang diuji memakai Bearer.
- **TLS**: Node hanya bind `127.0.0.1` HTTP polos. Bila `BETTER_AUTH_URL=https://...`, cookie memakai `Secure`/`__Secure-`; di produksi wajib reverse proxy TLS dan jangan memakai `http://`.
- **Rate limit in-memory per proses**: state hilang saat restart dan tidak dibagi antar instance. Produksi butuh storage DB/redis + rate limit reverse proxy. Default PoC mengabaikan `X-Forwarded-For` klien; bila di belakang proxy, set `BETTER_AUTH_IP_HEADERS` + `BETTER_AUTH_TRUSTED_PROXIES` agar IP klien asli yang dipakai (jangan percaya header yang bisa diisi klien).
- **Introspeksi per-request**: timeout default 2 detik; belum ada cache/circuit breaker (sengaja tanpa cache agar sign-out langsung berlaku).
- **Revoke-session**: endpoint sekarang hanya untuk sesi milik user yang login (404 untuk token asing/tidak ada); belum ada UI daftar perangkat karena `list-sessions` dimatikan.
- **Identitas terpisah**: tabel user/session better-auth di database MariaDB terpisah (`dharmasagi_auth`) dari `users` DMI; tidak ada sinkronisasi/SSO/mapping uid ke Sanctum.
- **Dependency advisory (SEC-13)**: audit ulang 2026-12-17 — sebelum update `composer audit` menemukan 39 advisory pada 9 paket (Laravel 12.74.0, Symfony 7.4.24/7.4.25, Guzzle 7.17.0, Carbon 3.15.1); sudah diupdate ke Laravel 12.77.0, Symfony 7.4.27, Guzzle 7.19.1, Carbon 3.15.2 dan `composer audit` kembali 0. `npm audit --omit=dev` di auth-service: 0 vulnerabilities. Sisa advisory dev tooling bila ada tidak dianalisis.
- **DB Laravel lokal vs produksi**: checkout dev ini `.env` memakai database lokal DMI (bukan database better-auth); `.env.example` produksi `DB_CONNECTION=mariadb`. auth-service hanya memakai MariaDB lewat kredensial AUTH_DB_*.
- **Operasional**: MariaDB adalah satu-satunya backend auth-service (pool klien `mysql2`); tetap perlu service terkelola (systemd), backup terenkripsi DB auth, migrasi/role DB terpisah, audit log, dan observability.
