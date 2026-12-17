# BETTER_AUTH_POC — PoC better-auth di DMI (additive)

Branch: `better-auth` (dari `security-update` HEAD `7f020f8`). Auth lama DMI (Blade + Sanctum) **tidak diubah**; PoC ini tambahan terisolasi.

## Arsitektur

```text
client / curl
   │  Authorization: Bearer <session-token better-auth>
   ▼
Laravel DMI (8011)  ── GET {BETTER_AUTH_URL}/api/auth/get-session ──►  better-auth service (3011)
   GET /api/better-auth/ping   (publik)                                ├─ Node/TS + better-auth 1.7.30
   GET /api/better-auth/me     (middleware better.auth)                ├─ email+password + plugin bearer
   /api/auth/* DMI             (TETAP Sanctum, tidak disentuh)         └─ SQLite storage/better-auth/auth.sqlite
```

- **Service better-auth** (`auth-service/`): TypeScript/Node, `betterAuth()` email+password, plugin `bearer`, SQLite `storage/better-auth/auth.sqlite` (gitignored), `baseURL` + `trustedOrigins` di-set. Route `/api/auth/*`: `sign-up/email`, `sign-in/email`, `sign-out`, `get-session` (ditambah endpoint standar better-auth). Port default `3011`. Scripts npm: `migrate`, `start`, `typecheck`.
- **Integrasi Laravel additive**:
  - `config/better_auth.php` — `base_url` (`BETTER_AUTH_URL`), `session_path` (`BETTER_AUTH_SESSION_PATH`), `timeout` (`BETTER_AUTH_TIMEOUT`), masuk `.env.example`.
  - `app/Services/BetterAuthSessionService.php` — introspeksi token sesi: `Bearer` → `GET {BETTER_AUTH_URL}/api/auth/get-session`.
  - `app/Http/Middleware/EnsureBetterAuthSession.php` — token kosong/invalid/sesi dicabut → `401`; service mati → `503` (fail closed).
  - `routes/api.php` — hanya menambah grup `Route::prefix('better-auth')` di ujung file:
    - `GET /api/better-auth/ping` — publik, `{"ok":true,"service":"better-auth-poc"}`.
    - `GET /api/better-auth/me` — protected, mengembalikan `user` + `auth` (`provider`, `sessionId`, `expiresAt`) dari better-auth.
  - Prefix `/api/better-auth/*` tidak bentrok dengan `/api/auth/*` DMI.
- **Pilihan jalur auth: introspeksi token sesi (bridge), bukan JWT/JWKS.** Alasan: sign-out harus langsung mencabut akses (`GET /api/better-auth/me` setelah logout → 401). JWT stateless tetap valid sampai `exp` walau sesi sudah dihapus, sehingga butuh revocation tambahan. Introspeksi menjadikan SQLite better-auth satu-satunya sumber kebenaran. Trade-off: satu panggilan HTTP ke better-auth per request protected.

## File penting

| File | Fungsi |
|---|---|
| `auth-service/src/auth.ts` | konfigurasi `betterAuth` (SQLite, secret, baseURL, trustedOrigins, emailAndPassword, bearer plugin) |
| `auth-service/src/migrate.ts` | migrasi schema better-auth ke SQLite |
| `auth-service/src/server.ts` | HTTP server Node: `/health` + delegate `/api/auth/*` |
| `auth-service/.env.example` | template env (`PORT`, `BETTER_AUTH_URL`, `LARAVEL_APP_URL`, `BETTER_AUTH_SECRET`, `AUTH_DB_PATH`) |
| `auth-service/package.json` | scripts `migrate`, `start`, `typecheck`; better-auth `^1.7.30` |
| `config/better_auth.php` | konfigurasi resource server Laravel |
| `app/Services/BetterAuthSessionService.php` | klien introspeksi `get-session` |
| `app/Http/Middleware/EnsureBetterAuthSession.php` | middleware PoC (401/503) |
| `routes/api.php` | penambahan route `/api/better-auth/ping` dan `/api/better-auth/me` |
| `tests/Feature/BetterAuthPoCIntegrationTest.php` | feature test (5 tests) parallel-safe |
| `scripts/e2e-better-auth.sh` | e2e curl start/stop better-auth + Laravel |

## Konfigurasi env

`auth-service/.env` (salin dari `.env.example`, gitignored):

| Key | Default | Keterangan |
|---|---|---|
| `PORT` | `3011` | port service Node |
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` | baseURL service |
| `LARAVEL_APP_URL` | `http://127.0.0.1:8011` | origin Laravel yang di-trust (`trustedOrigins`) |
| `BETTER_AUTH_SECRET` | (isi sendiri, min 32 char) | `openssl rand -hex 32`; JANGAN commit |
| `AUTH_DB_PATH` | `../storage/better-auth/auth.sqlite` | SQLite di dalam repo (gitignored) |

`.env` DMI / `.env.example` (tambahan, semuanya opsional dengan default):

| Key | Default |
|---|---|
| `BETTER_AUTH_URL` | `http://127.0.0.1:3011` |
| `BETTER_AUTH_SESSION_PATH` | `/api/auth/get-session` |
| `BETTER_AUTH_TIMEOUT` | `5` |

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

Skrip menolak jalan bila port sudah dipakai, menyalakan service, menjalankan alur, lalu `trap` mematikan keduanya. Bila `BETTER_AUTH_SECRET` tak di-set, skrip membuat secret sementara khusus proses e2e.

## Hasil verifikasi (17 Des 2026)

### Feature test baru

```text
$ php artisan test --filter=BetterAuthPoCIntegrationTest
Tests:    5 passed (35 assertions)
Duration: 4.75s
```

Cakupan: `ping` publik 200; `me` tanpa token 401; token invalid 401; token sesi valid (sign-up + sign-in better-auth) → `me` 200 dengan email cocok → sign-out → token sama → 401; service mati → 503.

Test aman `paratest -p 4`: setiap test yang butuh service menyalakan instance sendiri di port dinamis + SQLite sementara (`storage`/temp), dimatikan di `finally`. Tidak berebut port 3011 / tidak menyentuh DB test lain.

### Full suite DMI

```text
$ php -d opcache.enable_cli=1 vendor/bin/paratest -p 4 --no-coverage
OK, but some tests were skipped!
Tests: 789, Assertions: 4238, Skipped: 3.
```

(3 skipped adalah kondisi pre-existing suite; tidak ada test lama yang diubah/dihapus.)

### E2E curl (`bash scripts/e2e-better-auth.sh`)

```text
OK: POST /api/auth/sign-up/email -> HTTP 200
OK: POST /api/auth/sign-in/email -> HTTP 200
OK: GET /api/auth/get-session -> HTTP 200
OK: GET /api/better-auth/me (no token) -> HTTP 401
OK: GET /api/better-auth/me (valid token) -> HTTP 200
OK: GET /api/auth/sign-out -> HTTP 200
OK: GET /api/better-auth/me (after logout) -> HTTP 401
E2E PASS: register -> login -> /api/better-auth/me 200 -> logout -> /api/better-auth/me 401
```

`npm run typecheck` di `auth-service/`: exit 0. Setelah test/e2e: port 3011/8011 bebas, proses yang dinyalakan test/e2e berhenti.

## Batasan PoC

- **Dua sumber identitas**: tabel `users` DMI (Blade + Sanctum) dan tabel user/session better-auth di SQLite terpisah. Akun better-auth **tidak** otomatis menjadi akun DMI; `auth:sanctum`, `/api/auth/*` lama, sesi Blade, dan data registrasi DMI tidak membaca better-auth. Ini murni PoC lapisan auth, belum ada sinkronisasi/SSO/mapping uid.
- **Introspeksi per-request**: setiap `/api/better-auth/me` memanggil HTTP ke better-auth; bila service mati → 503. Tidak ada cache sesi (sengaja, agar sign-out langsung berlaku).
- **Belum produksi**: plain HTTP localhost, tanpa TLS, tanpa rate limiting/throttle khusus route PoC, tanpa verifikasi email/SMTP (`autoSignIn`), tanpa reset password/social login/2FA. Secret/auth-service `.env` belum diisi default.
- **SQLite single-node**: better-sqlite3 WAL; cocok testbed. Untuk produksi perlu adapter DB better-auth (MariaDB/Postgres) dan proses service terkelola (systemd), plus hardened CORS/trustedOrigins.
- **Cookie lintas origin**: dipakai `Authorization: Bearer`; cookie better-auth `SameSite=Lax` tidak dirancang untuk lintas origin browser 8011↔3011 tanpa konfigurasi domain/HTTPS/reverse proxy.
- **Repo auth-service ikut di repo DMI**: `node_modules` dan `.env` gitignored; DB SQLite di `storage/better-auth/` gitignored.

## Risiko / langkah berikutnya

1. **Keamanan secret**: `BETTER_AUTH_SECRET` wajib acak kuat; rotasi akan mematikan sesi lama (token ditandatangani dengan secret) — perlu runbook.
2. **Ketersediaan & latensi**: introspeksi HTTP menambah satu hop ke setiap request protected; untuk produksi pertimbangkan JWT/JWKS + strategi revocation atau cache sesi ber-TTL pendek.
3. **Sinkronisasi identitas**: sebelum menggantikan/menyandingi Sanctum, perlu keputusan pemetaan user DMI ↔ user better-auth (uid/email), migrasi akun, dan perilaku lupa sandi/verifikasi.
4. **Routing & permukaan**: route baru `/api/better-auth/*` harus dipastikan tidak membuka celah admin/rate-limit; PoC tidak memakai `HideAdminApiSurface` (bukan namespace admin) dan belum dipasang throttle.
5. **Observability**: belum ada audit log DMI untuk sign-up/sign-in better-auth; service Node perlu log & monitoring sendiri bila diadopsi.
6. **Operasional**: service Node + SQLite perlu diproses terkelola (tidak boleh `php artisan serve`/node manual di produksi), serta backup DB better-auth.
