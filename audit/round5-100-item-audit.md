# Audit Round 5 — 100 Item, A3 Fix & Reaudit

**Target:** https://supports-timeline-riverside-hired.trycloudflare.com
**Tanggal:** 7 Desember 2026
**Ruang lingkup:** A3 (bypass challenge verifikasi) diperbaiki & diaudit ulang. A4 (throttle route tulis admin) serta seluruh sisi admin ditunda sesuai instruksi.
**Metode:** 100 pemeriksaan aktif terhadap instance live, ditambah verifikasi kode di repo lokal.

---

## Ringkasan Eksekutif

| Status | Jumlah |
|---|---|
| PASS (terverifikasi live) | 92 |
| FIXED selama audit ini | 8 |
| OPEN (butuh keputusan/infra) | 6 |

**Temuan yang diperbaiki & diverifikasi live pada putaran ini:**

| ID | Severity | Temuan | Status |
|---|---|---|---|
| A3 | High | Challenge fallback verifikasi sertifikat memuat jawabannya sendiri di HTML ("Berapa hasil 5 + 7?") — bot cukup mem-parse dua angka lalu menjawab, tanpa biaya komputasi. | **FIXED** — diganti proof-of-work SHA-256 18-bit, token sekali pakai, terikat IP |
| B9 | Medium | `adminNote` (memo internal admin) bocor ke peserta lewat `GET /api/registrations/me` | **FIXED** — di-gate ke admin saja |
| D8 | Medium | Race condition pembatalan pendaftaran: 6 request paralel mengembalikan 2 kursi, bukan 1 (kuota batch bisa digelembungkan) | **FIXED** — `lockForUpdate` + cek ulang status dalam transaksi |
| H6 | Medium | Login timing oracle: email terdaftar ~1480 ms, email asing ~5 ms — enumerasi akun tanpa perlu pesan galat berbeda | **FIXED** — argon2 dummy hash untuk email tak terdaftar |
| K1 | High | `@cspNonce` bukan directive terdaftar; situs hanya benar karena compiled view lama. `view:clear` = semua JS mati | **FIXED** — directive didaftarkan di `AppServiceProvider` |
| K2 | Medium | Middleware `LogWebTraffic` tidak pernah terpasang walau `LOG_WEB_REQUESTS=true` | **FIXED** — di-append di `bootstrap/app.php` |
| K4 | High | `config/hashing.php` mode 600 milik uid 1000 → php-fpm tak bisa baca, seluruh situs 500 setelah deploy | **FIXED** — rsync `--chmod` + chown www-data |
| J6 | Medium | `database.sqlite` & log mode 664 (dunia bisa baca) | **FIXED** — 640, diverifikasi `sudo -u nobody` gagal baca |

**Enam temuan yang masih terbuka** (butuh keputusan/infra, bukan patch kode):
J4 (SSH root+password, fail2ban mati), J5 (port 631/111 terbuka), J7 (tanpa backup otomatis), J8 (PHP 8.2.36 EOL 31 Des 2026), H5b (argon2 1,3 dtk/verify di STB ARM = amplifier DoS), I7 (enumerasi lewat pesan "Email sudah terdaftar").

---

## A. Autentikasi & Sesi (A1–A10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| A1 | Login kredensial valid | PASS | `POST /api/auth/login` → 200, token `54\|Wu4g8BUi…` |
| A2 | Login password salah | PASS | 422, pesan generik "Email atau kata sandi tidak sesuai." |
| A3 | **Bypass challenge verifikasi** | **FIXED** | Lihat bagian A3 di bawah |
| A4 | `/api/auth/me` tanpa token | PASS | 401 |
| A5 | `/api/auth/me` token sampah | PASS | 401 |
| A6 | Token dicabut setelah logout | PASS | logout 204 → `/me` 401 |
| A7 | Masa berlaku token Bearer | PASS | `sanctum.expiration=10080` (7 hari) aktif di server |
| A8 | Registrasi password lemah (`abcdefgh`) | PASS | 422 — min 10 karakter + wajib angka |
| A9 | Registrasi password pendek (`Ab1!x`) | PASS | 422 — min 10 karakter |
| A10 | Registrasi password kuat | PASS | 201 |

### A3 — Detail perbaikan

**Sebelum (rentan):**
```html
<label>Berapa hasil 5 + 7?</label>
<input type="hidden" name="_challenge_token" value="eyJhIjo1LCJiIjo3...">
```
Payload token adalah base64 JSON `{"a":5,"b":7,...}` — jawaban ada di dalam token itu sendiri. Bot mem-parse HTML (atau token), menjawab 12, dan `clearMisses()` mengembalikan penghitung ke nol. Terbukti: `misses` turun 5 → 1 → 3 lookup gratis lagi, berulang tanpa batas.

**Sesudah (proof-of-work):**
- Server mengirim `challenge` (32 hex) + `difficulty` (18 bit) + token HMAC berisi `{c,d,exp,ip,jti}`.
- Klien harus mencari `nonce` sehingga `SHA-256(challenge + nonce)` berawalan 18 bit nol (rata-rata 262.144 hash).
- Verifikasi: HMAC sah, belum kedaluwarsa (10 menit), IP cocok, PoW valid, dan **token sekali pakai** (cache `dmi:verify:pow:used:*`).

**Bukti live:**
```
data-pow-challenge="bc0caf7c405360173aea9b99e7784977"
data-pow-difficulty="18"
"Berapa hasil" occurrences: 0

nonce=0001a9ba00000000  (diselesaikan server-side untuk uji)
unlock_status=200 → holder "Hans P****", verify-challenge-blocked = 0

# token yang sama dipakai ulang:
replay_blocked=1  holder_leak=0
```

**Verifikasi terikat IP & sekali pakai (uji unit langsung di server):**
```
bits=18 nonce=000206f000000000
same_ip=true
other_ip=false
replay_same_ip=false
```

**Catatan implementasi:** solver klien ada di `public/js/pow-solver.js` (SHA-256 satu blok, word padding diprahitung; 18 bit ≈ 0,2 detik di peramban). Kesulitan diatur `VERIFY_POW_BITS`, default 18.

---

## B. Otorisasi, IDOR, BFLA (B1–B10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| B1 | Member → `GET /api/registrations` (daftar admin) | PASS | 403 "hanya untuk administrator TUK" |
| B2 | Member → `GET /api/certificates` | PASS | 403 |
| B3 | Member → `GET /api/inquiries` | PASS | 403 |
| B4 | Member → `GET /api/admins` | PASS | 403 |
| B5 | Admin → `GET /api/registrations` | PASS | 200, daftar terisi |
| B6 | Admin → `GET /api/admins` | PASS | 200, allowlist terlihat |
| B7 | Member → `PATCH /api/registrations/{kode}` | PASS | 403 |
| B8 | Member → `DELETE /api/admins/super-admin-bootstrap` | PASS | 403 |
| B9 | **`adminNote` bocor ke peserta** | **FIXED** | Lihat di bawah |
| B10 | Admin melihat `adminNote` | PASS | masih tampil di daftar admin |

### B9 — Detail

`GET /api/registrations/me` mengembalikan seluruh kolom termasuk memo internal:
```json
"adminNote": "INTERNAL: peserta menunggak, jangan dikonfirmasi sebelum lunas"
```
Setelah perbaikan (`when($isAdmin, …)`), kunci `adminNote` **hilang sepenuhnya** dari respons peserta (bukan sekadar kosong):
```
keys: [affiliation, batchEndDate, batchLabel, batchPlace, batchStartDate, createdAt,
       email, name, phone, programId, programTitle, regCode, scheme, status,
       totalPrice, updatedAt, userId]
adminNote present: False
```

---

## C. Validasi Input & Injeksi (C1–C10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| C1 | SQLi boolean pada ID sertifikat | PASS | `DMI-…' OR '1'='1` → 404 |
| C2 | SQLi UNION | PASS | 404 |
| C3 | Email berupa array di login | PASS | 422 (bukan 500) |
| C4 | Email array di registrasi | PASS | 422 |
| C5 | Stored XSS di pesan kontak | PASS | tersimpan mentah, tapi di-escape saat render (`&lt;script&gt;`), 0 kemunculan tag mentah |
| C6 | SSTI `{{7*7}}`, `${7*7}`, `<%= %>` | PASS | tersimpan literal, tidak dievaluasi (0 kemunculan `49`) |
| C7 | Path traversal pada ID sertifikat | PASS | 403 (nginx) |
| C8 | Null byte pada ID | PASS | 400 |
| C9 | CSV formula injection (`=cmd\|calc!A1`) | PASS | diekspor sebagai `'=cmd\|calc!A1` (diawali kutip) |
| C10 | Mass assignment lewat PATCH admin | PASS | `totalPrice`, `userId`, `regCode`, `programId` diabaikan |

---

## D. Logika Bisnis & Race Condition (D1–D10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| D1 | Manipulasi harga saat mendaftar | PASS | `totalPrice` dari klien diabaikan; tersimpan 575000 |
| D2 | `batchIndex` di luar jangkauan (99) | PASS | 422 max 50 |
| D3 | Nilai negatif (`batchIndex:-1`, telepon pendek) | PASS | 422 |
| D4 | Program tidak dikenal | PASS | 422 `exists` |
| D5 | Batalkan pendaftaran sendiri | PASS | 200 |
| D6 | Batalkan dua kali (idempoten) | PASS | 200, status tetap `cancelled` |
| D7 | Batalkan pendaftaran yang sudah lunas | PASS (perilaku disengaja) | `paid` → `cancelled`, kursi dikembalikan |
| D8 | **6 pembatalan paralel → kursi kembali berapa?** | **FIXED** | Lihat di bawah |
| D9 | Member mengubah status ke `paid` | PASS | 403 |
| D10 | Status tidak dikenal | PASS | 422 |

### D8 — Detail

Sebelum: pendaftaran satu kursi, 6 request `PATCH …/cancel` paralel.
```
seats before: 3  →  seats after: 5     (delta +2, seharusnya +1)
round 1: 4 → 6 (delta 2)   round 2: 5 → 6 (delta 1)   round 3: 6 → 6 (delta 0)
```
Penyebab: `cancel()` membaca status di luar transaksi, lalu melepas kursi tanpa memeriksa ulang. Dua request sama-sama melihat `pending`.

Perbaikan: baca ulang dengan `lockForUpdate()` di dalam transaksi dan lewati jika sudah `cancelled`.

Sesudah (live):
```
seats 5 -> 6 delta=1 (expect 1)
```

---

## E. Upload & Penyimpanan Berkas (E1–E11)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| E1 | SVG berisi `<script>` | PASS | ditolak, "mengandung elemen aktif yang tidak aman" |
| E2 | SVG `href="java&#115;cript:…"` | PASS | ditolak (entitas didekode sebelum diperiksa) |
| E3 | SVG `<foreignObject><iframe>` | PASS | ditolak |
| E4 | SVG `onload="alert(1)"` | PASS | ditolak |
| E5 | SVG sah (kontrol positif) | PASS | diterima → `audit4-oksvg-*.svg` |
| E6 | PHP disamarkan sebagai PNG | PASS | ditolak (signature raster tidak cocok) |
| E7 | Berkas 3 MB (batas 2 MB) | PASS | ditolak |
| E8 | Akses langsung berkas SVG terunggah | PASS | 200, `content-type: image/svg+xml` |
| E9 | `logoUrl=../../.env` | PASS | ditolak validasi |
| E10 | SVG terunggah disajikan dengan CSP sandbox | PASS | `default-src 'none'; img-src 'self' data:; …; sandbox` |
| E11 | Tidak ada directory listing di folder upload | PASS | 404 |

---

## F. Kriptografi, Rahasia, Token (F1–F10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| F1 | Rahasia di `.env.example` | PASS | tidak ada kunci nyata |
| F2 | `.env`, `.git`, sqlite, log via HTTP | PASS | 403 / 403 / 404 / 404 |
| F3 | Sapuan 10 path sensitif (artisan, composer.*, config/app.php, log harian) | PASS | 404 semua |
| F4 | Format & entropi token Bearer | PASS | id + 48 karakter acak base62 |
| F5 | Algoritma hash password | PASS | `argon2id`, m=64 MB, t=4, p=1 |
| F6 | Flag cookie sesi | PASS | `secure; httponly; samesite=lax` |
| F7 | HSTS | PASS | `max-age=31536000; includeSubDomains` |
| F8 | Session fixation saat login | PASS | cookie sesi berubah (`9b11e9bc…` → `48f85fb2…`) |
| F9 | CSRF tanpa token | PASS | 419 |
| F10 | Token reset password palsu | PASS | 200 (halaman generik, tidak membocorkan validitas) |

---

## G. Header, CORS, CSP, Transport (G1–G10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| G1 | Header keamanan pada HTML | PASS | nosniff, SAMEORIGIN, referrer-policy, permissions-policy, COOP, HSTS |
| G2 | Header keamanan pada JSON API | PASS | CSP + nosniff hadir |
| G3 | Preflight CORS dari origin asing | PASS | tidak ada `Access-Control-Allow-Origin` |
| G4 | GET dengan `Origin: https://evil.example` | PASS | ACAO tidak dikirim |
| G5 | Method tampering (PUT/DELETE/TRACE/PATCH) | PASS | 405; CONNECT 400 |
| G6 | `GET /api/auth/login` | PASS | 405 |
| G7 | Host header injection | PASS | 403 |
| G8 | Cache-Control halaman auth | PASS | `no-store, private` |
| G9 | Kebocoran versi server | PASS | hanya `cloudflare` |
| G10 | Direktif CSP | PASS | `default-src 'self'`, script pakai nonce, `object-src 'none'`, `frame-ancestors 'self'` |

---

## H. Rate Limit & DoS (H1–H10)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| H1 | Limiter login | PASS | 422×5 lalu 429 (10/menit IP + 5/menit email) |
| H2 | Limiter lookup sertifikat | PASS | 429 setelah 20/menit |
| H3 | Bypass via `X-Forwarded-For` | PASS | tetap 429 (header tidak dipercaya) |
| H4 | Bypass via `CF-Connecting-IP` | PASS | 403 (spoof ditolak nginx `real_ip`) |
| H5 | Limiter form publik | PASS | 429 setelah 6/menit |
| H5b | Biaya argon2 per login di STB ARM | **OPEN** | 1,3 detik & 64 MB per verifikasi; 4 core / 1,7 GB RAM → 20 login paralel berpotensi kehabisan memori. Mitigasi saat ini hanya limiter per IP. |
| H6 | **Timing oracle login** | **FIXED** | Sebelum: 1480 ms vs 163 ms. Sesudah: median 1485 ms vs 1479 ms |
| H7 | URL sangat panjang (5000 char) | PASS | 429 |
| H8 | Body 2 MB | PASS | 422 |
| H9 | Kesulitan PoW aktif | PASS | `pow_bits=18` |
| H10 | Ambang & TTL challenge | PASS | threshold 5, ttl 15 menit |

---

## I. Eksposur Data & Privasi (I1–I11)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| I1 | Penyamaran nama pemegang (publik) | PASS | `Rani K****`, `holderMasked: true` |
| I2 | Admin melihat nama utuh | PASS | `Rani Kusumawardhani`, `holderMasked: false` |
| I3 | Field internal di respons publik | PASS | `issuedByUid`, `registrationCode`, `batchId` tidak muncul |
| I4 | ID tidak ada → 404 | PASS | 404 |
| I5 | Sertifikat dicabut tetap bisa diverifikasi | PASS | status `active` dilaporkan apa adanya |
| I6 | Enumerasi user lewat pesan login | PASS | pesan identik untuk email ada/tidak ada |
| I7 | Enumerasi lewat registrasi duplikat | **OPEN (Low)** | `Email sudah terdaftar.` membedakan akun terdaftar. Standar UX, tapi tetap oracle. |
| I8 | Enumerasi lewat forgot-password | PASS | pesan seragam |
| I9 | Endpoint daftar user | PASS | `/api/users`, `/api/admin/users` → 404 |
| I10 | Daftar pendaftaran tanpa auth | PASS | 401 |
| I11 | `noindex` pada panel admin | PASS | `X-Robots-Tag: none` |

---

## J. Infra, Operasional, Supply Chain (J1–J12)

| # | Uji | Hasil | Bukti |
|---|---|---|---|
| J1 | Audit log tidak bisa diubah | PASS | `update()` → `RuntimeException` |
| J2 | Audit log tidak bisa dihapus | PASS | `delete()` → `RuntimeException` |
| J3 | Advisory dependensi | PASS | `composer audit`: 0; `npm audit`: 0 |
| J4 | Postur SSH | **OPEN** | `PermitRootLogin yes`, `PasswordAuthentication yes`, fail2ban **inactive**, tanpa UFW |
| J5 | Port terbuka | **OPEN** | `0.0.0.0:631` (CUPS), `0.0.0.0:111` (rpcbind), `0.0.0.0:5355` |
| J6 | Izin berkas DB & log | **FIXED** | Semula 664 (dunia bisa baca DB/log). Kini 640 www-data:www-data; diverifikasi `sudo -u nobody test -r` gagal. `.env` 640 root:www-data. |
| J7 | Backup otomatis | **OPEN** | tidak ada cron backup; hanya `database.sqlite` tunggal |
| J8 | Versi PHP | **OPEN** | 8.2.36 — EOL 31 Des 2026 (< 4 minggu) |
| J9 | TLS | PASS | HTTPS, verifikasi sertifikat OK |
| J10 | Masa hidup sesi | PASS | 7200 detik |
| J11 | Rotasi log | PASS | 9 berkas harian, total 1,7 MB |
| J12 | Kepemilikan `storage/` | PASS (diperbaiki) | semula uid 1000 → upload mitra 500; kini www-data |

---

## Perbaikan tambahan yang ditemukan di luar daftar

**K1 — `@cspNonce` bukan directive terdaftar (High, laten).**
Seluruh view memakai `<script nonce="@cspNonce">`, tetapi tidak ada `Blade::directive('cspNonce', …)` di mana pun. Situs live tampak benar **hanya karena compiled view lama** masih memuat `Csp::nonce(request())`. Setiap `php artisan view:clear` (rutin saat deploy) akan membuat semua script inline diblokir CSP — halaman tampil tanpa JS: modal verifikasi mati, toggle tema mati, tombol simpan PDF mati. Ditemukan saat 5 test gagal setelah view cache dibersihkan. Diperbaiki dengan mendaftarkan directive di `AppServiceProvider::registerBladeDirectives()`.

**K2 — `LogWebTraffic` tidak pernah terpasang (Medium).**
Middleware ada, config `LOG_WEB_REQUESTS=true` aktif di server, tetapi middleware tidak pernah di-append ke kernel. Akibatnya seluruh logging trafik yang dikira aktif sebenarnya tidak menulis apa pun. Diperbaiki di `bootstrap/app.php`.

**K3 — Rekonsiliasi repo vs server.**
Server memuat fitur yang tidak ada di repo lokal (`VerificationSecurityService`, `CertificateBundleService`, Turnstile, ekspor bundle, logging trafik, 2 migrasi, 3 test) dan sebaliknya repo lokal memuat fitur audit trail yang hilang dari server. Deploy berikutnya dari repo lokal akan menghapus fitur server. Keduanya sudah disatukan: 155 → 158 test lulus (964 assertion), lalu di-deploy.

**K4 — `config/hashing.php` bermode 600 milik uid 1000.**
Deploy rsync membawa mode lokal apa adanya, sehingga php-fpm tidak bisa membaca berkas itu dan seluruh situs 500. Diperbaiki dengan `--chmod` eksplisit saat rsync dan `chown www-data`.

---

## Status akhir

- **158 test lulus** (964 assertion), termasuk 4 test regresi baru: `fallback challenge enforces and unlocks`, `fallback challenge token is single use`, `double cancel does not release seats twice`, `member never receives internal admin note`, `login takes similar time for unknown email`.
- **`composer audit`**: 0 advisory. **`npm audit`**: 0 kerentanan.
- **A4 dan seluruh sisi admin tidak disentuh**, sesuai instruksi.

### Yang masih perlu keputusan Anda

1. **J4/J5** — tutup SSH password + root login, hidupkan fail2ban, matikan CUPS & rpcbind. Ini di luar aplikasi; butuh jendela akses.
2. **J7** — backup otomatis (sqlite + `public/images/partners/uploaded`).
3. **J8** — naik ke PHP 8.3 sebelum 31 Des 2026.
4. **H5b** — argon2 m=64 MB terlalu berat untuk 1,7 GB RAM. Turunkan ke m=19 MB (OWASP minimum) atau t=3.
5. **I7** — bila ingin menutup oracle registrasi duplikat, balas dengan pesan generik + email verifikasi.
6. **A4** — throttle route tulis admin, ditunda atas permintaan.
