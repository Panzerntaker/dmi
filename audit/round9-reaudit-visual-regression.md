# Round 9 — Reaudit penuh + uji regresi visual (7 Des 2026)

Lanjutan `round8-full-reaudit.md`. Fokus ronde ini: **apakah perubahan ronde 5–8
merusak sesuatu**, dengan bukti tangkapan layar browser nyata (Chromium 1248,
Playwright 1.62) pada desktop 1440×900 dan mobile 390×844.

Tangkapan layar: `audit/screens/round9/` (tidak di-commit; lihat `.gitignore`).
Skrip: `audit/scripts/round9-*.py`.

---

## 1. Ringkasan

| # | Temuan | Severity | Status |
|---|---|---|---|
| R9-1 | Driver PoW tidak pernah jalan (race `defer`) → verifikasi sertifikat macet permanen setelah 5 lookup/IP | **High** | Fixed + terbukti |
| R9-2 | `registrations:expire-holds` tidak pernah dieksekusi → hold kursi menggantung, kuota bocor | **High** | Fixed + terbukti |
| R9-3 | `limit_conn` nginx membalas 503 (dianggap error server) bukan 429 | Medium | Fixed |
| R9-4 | `GET /daftar` → 405 "Oops! An Error Occurred" | Low | Fixed |
| R9-5 | `php artisan` sebagai root meninggalkan cache milik root → unit scheduler gagal start | Medium (operasional) | Fixed + didokumentasikan |

Tidak ada temuan baru pada: header keamanan, CSP, CORS, autentikasi API,
rate limit registrasi/login, penolakan email temp, masking pemegang, digest SHA-256.

---

## 2. R9-1 — PoW tidak pernah terpecahkan (regresi, High)

**Gejala.** Setelah 5 pencarian dari satu IP, halaman `/verifikasi` menampilkan
"Menghitung bukti kerja…" dan **tidak pernah berubah**. Menekan Verifikasi
menghasilkan "Verifikasi keamanan belum valid atau kedaluwarsa", berulang tanpa
akhir. Pengunjung tidak punya jalan keluar selain ganti IP/kuki.
Bukti: `04-verifikasi-sample-bi.png`, `05-verifikasi-sample-bi-after-pow.png`,
`15-verifikasi-mobile.png`.

**Sebab.** `public/js/pow-solver.js` dimuat dengan `defer` di `<head>`, sedangkan
skrip driver berada inline di akhir `verifikasi.blade.php`. Inline berjalan saat
parsing, `defer` baru dieksekusi setelah dokumen selesai diparse — jadi
`window.DmiPow` masih `undefined` dan driver lama langsung `return`:

```js
if (!box || !window.DmiPow) return;   // keluaran diam-diam, status tidak pernah diubah
```

Ini kelas bug yang tidak terlihat oleh tes HTTP: server tetap membalas 200 dengan
`data-pow-box` yang benar. Yang rusak hanya sisi klien.

**Perbaikan.** `resources/views/site/verifikasi.blade.php`: driver menunggu
`window.DmiPow` (polling 100 ms, batas 10 s) lalu menyelesaikan PoW; bila solver
benar-benar gagal dimuat, status menampilkan pesan yang bisa dibaca pengguna.

**Bukti sesudah perbaikan.**
- `22-pow-solved.png` — status "Bukti kerja selesai. Klik Verifikasi untuk melanjutkan.", `_challenge_answer` 16 karakter.
- `23-pow-submit-result.png` — sesudah submit: kartu `DMI-BNSP-2026-DS-0108-3NPM8TVW` tampil (Rani K\*\*\*\*, Data Science Specialist).
- Mobile 390×844: `26-mobile-pow-solved.png`, status selesai, nonce terisi.
- Regresi tes: `test_pow_driver_waits_for_deferred_solver_script`.

---

## 3. R9-2 — Hold kursi tidak pernah kedaluwarsa (High)

**Gejala.** `registrations:expire-holds --dry-run` melaporkan ada pendaftaran yang
"akan dikedaluwarsakan", tetapi perintah itu tidak pernah benar-benar jalan.
Registrasi `DMI-REG-202612-AD-3790` (hold sampai 11:31 UTC) masih `pending` pukul
12:30 UTC. `junior-web#5` menunjukkan `seats=0` — kuota habis ditahan baris anonim.

**Sebab.** Dua lapis:
1. `routes/console.php` memakai `->runInBackground()`.
2. `dmi-scheduler.service` adalah `Type=oneshot` dengan `KillMode=control-group`.
   Begitu `schedule:run` selesai, systemd mematikan seluruh cgroup — proses anak
   ikut terbunuh sebelum `schedule:finish` dijalankan.
3. Mutex `withoutOverlapping` (TTL bawaan 1440 menit) tertinggal terkunci di
   `storage/framework/cache/data/e4/e5/e4e537…` (mtime 10:10:01 UTC, pemilik
   `www-data`). Setiap tick berikutnya dibatalkan oleh filter, dan Laravel
   melaporkannya sebagai "No scheduled commands are ready to run" — bukan error.

**Perbaikan.**
- `routes/console.php`: hapus `runInBackground()`, pakai `->withoutOverlapping(10)`
  (kunci macet hilang dalam 10 menit, bukan 24 jam). Perintah selesai ~20 ms.
- Mutex basi dibersihkan, kepemilikan cache diperbaiki.
- `deploy/dmi-scheduler.service` + `deploy/dmi-scheduler.timer` masuk repo, plus
  peringatan eksplisit di `deploy/stb-armbian.md` §6a.

**Bukti sesudah perbaikan.**
- `journalctl -u dmi-scheduler.service`: `Running ['artisan' registrations:expire-holds] … DONE` (inline, tanpa `⇂ … &`).
- `registrations:expire-holds` → "5 hold kedaluwarsa; kursi dikembalikan ke kuota", lalu 1 lagi pada tick terjadwal.
- `expired=6`, `overdue=0`, `holds_aktif=0`; `junior-web#5` kembali `seats=4`.
- Regresi tes: `test_expire_holds_is_scheduled_inline_with_short_mutex_ttl`.

---

## 4. R9-3 — 132 × HTTP 503 dari limit_conn (Medium)

`/api/programs` dibanjiri satu klien (`103.136.58.218`, UA `lt`) pukul 18:29–18:30
dan nginx membalas **503** karena `limit_conn` memakai status bawaan. 503 berarti
" server rusak" bagi klien dan monitoring; 4253 balasan 429 pada periode sama
justru benar.

Perbaikan: `limit_conn_status 429;` di server block (`deploy/nginx.conf` ikut
diperbarui). Verifikasi: 60 permintaan paralel → 45×`200 application/json`,
15×`429` dengan body `{"message":"Terlalu banyak permintaan…"}`, nol 5xx.
Sejak 18:45 tidak ada 5xx baru di access log.

---

## 5. R9-4 — GET /daftar 405 (Low)

`/daftar` hanya POST (formulir hidup sebagai modal di `/katalog`), sehingga
pengunjung yang mengetik/menyimpan URL itu melihat halaman error mentah
(`09-daftar.png` sebelum perbaikan, 14 hit di access log).

Perbaikan: `Route::get('/daftar', fn () => redirect()->route('katalog'))`.
Verifikasi: `302 → /katalog`, dan `09-daftar.png` sekarang menampilkan katalog.
Regresi tes: `test_get_daftar_redirects_to_catalog_instead_of_405`.

---

## 6. R9-5 — Kepemilikan cache setelah artisan sebagai root (Medium)

Pukul 19:40 unit scheduler gagal start:

```
LockableFile.php line 68: fopen(.../cache/data/e4/e5/e4e537…):
Failed to open stream: Permission denied
```

Penyebab: perintah `php artisan` yang dijalankan sebagai root (tinker/backfill)
membuat berkas cache milik `root`, sehingga `www-data` tidak bisa membuka kunci.
Perbaikan: `chown -R www-data:www-data storage bootstrap/cache`, dan prosedur di
`deploy/stb-armbian.md` §6a sekarang menyebut larangan menjalankan artisan sebagai
root tanpa chown setelahnya.

---

## 7. Yang diverifikasi ulang dan tetap benar

**Sertifikat & verifikasi**
- Chip "Coba contoh" tampil di beranda (modal) dan `/verifikasi`, berisi dua ID nyata
  hasil reissue: `DMI-BNSP-2026-BI-0042-7QX9K2MA`, `DMI-BNSP-2026-DS-0108-3NPM8TVW`.
- Kartu sertifikat render untuk keduanya (`01`, `04`, `06`, `16`, `20`, `23`).
  Pemegang dimasking (`Hans P****`, `Rani K****`) — sesuai `VERIFY_MASK_HOLDER=true`.
- Digest SHA-256 halaman = digest kanonik server:
  BI `47F8E82EB3991B8A343AD7A59C50D9D1 651111C48156FF05A3C8FFD2873DE7B7`,
  DS `2A45425C96C04ACB5BD39A9B1A4503AFD104069284DD3C23C3801F14AF426127` (cocok dengan `/api/certificates/{id}`).
- ID tidak valid → pesan "ID tidak terdaftar pada basis data TUK", bukan 500.

**Anti-enumerasi**
- `/api/certificates/{id}`: 4× `200`, lalu `429 challenge{mode:pow,difficulty:18}`.
- `/api/certificates/search?term=x`: `404` dengan `turnstileRequired:true` setelah ambang.
- `/verifikasi`: tantangan aktif sesudah ambang, PoW 18 bit, single-use.

**Registrasi & login**
- Throttle registrasi: 2 POST `200`, ke-3 `429` (batas 2/menit per IP), lalu jendela jam.
- Disposable/temp mail ditolak: `audit9@mailinator.com` → "Email sementara (temp…)",
  `audit9@example.invalid` → "Domain email tersebut…".
- Login: 5 percobaan salah → `429`; lockout per akun tetap lintas IP (tes unit).

**Header & API**
- CSP dengan nonce per request, HSTS, `X-Content-Type-Options`, `X-Frame-Options`,
  `Referrer-Policy`, `Permissions-Policy`, COOP.
- `/api/*` tanpa sesi → `401 {"message":"Sesi tidak valid…"}`.
- CORS: preflight `204` **tanpa** `Access-Control-Allow-Origin` untuk origin asing.
- `/verifikasi` → `noindex, nofollow, noarchive`, `cache-control: no-store`.
- `/up` `200`, `security.txt` ada, `robots.txt` ada.

**Halaman & tampilan** (16 tangkapan, 0 console error, 0 request gagal)
- `/`, `/katalog`, `/katalog/bi-analyst`, `/verifikasi`, `/kontak`, `/masuk`,
  `/daftar-akun`, `/lupa-password` → `200`; `/admin`, `/akun` → `302` ke `/masuk`.
- Mobile 390×844: tidak ada overflow horizontal (`scrollWidth == clientWidth`) pada
  `/`, `/verifikasi`, `/verifikasi?cert=…`, `/daftar` (setelah redirect).
- Tombol aksi kartu (`Perbesar`, `Simpan PDF`, `Cetak Sertifikat`) tidak terpotong —
  diverifikasi lewat pengukuran `getBoundingClientRect` (right=1109 px < batas panel 1127 px).

**Operasional**
- `laravel-2026-12-07.log`: 0 `production.ERROR` sejak 07:00 selain satu baris psysh
  dari `artisan tinker` manual (bukan aplikasi).
- Queue: tidak ada failed job. Disk 43% (3,4 GB bebas), RAM 1,8 GB dengan 1,2 GB tersedia.
- nginx `dharmasagi.error.log`: hanya entri rate limit; tidak ada 5xx sejak 18:45.

**Tes lokal:** `php artisan test` → **210 passed (1567 assertions)**.

---

## 8. Sisa risiko (belum dikerjakan, sesuai keputusan pengguna)

| ID | Item | Catatan |
|---|---|---|
| A4 | Throttle route tulis admin | Ditunda bersama seluruh sisi admin |
| 5 | Cloudflare Access + MFA untuk `/admin*` | Butuh akun Cloudflare |
| J4 | SSH `PermitRootLogin yes` + `PasswordAuthentication yes`, fail2ban mati, UFW belum ada | Infra |
| J5 | `0.0.0.0:631` cupsd, `:111` rpcbind, `:5355` LLMNR | Infra |
| J7b | Backup belum offsite | Infra |
| — | Turnstile belum dikonfigurasi | PoW jadi fallback (sekarang benar-benar berfungsi) |
| — | `MAIL_MAILER=log` | Gerbang verifikasi email nonaktif sampai SMTP diisi |

Catatan tambahan: `/verifikasi` mengandalkan JavaScript untuk PoW. Pengunjung
tanpa JS melihat pesan `<noscript>` dan tidak bisa melewati tantangan — dapat
diterima karena tantangan hanya muncul sesudah ambang, tetapi perlu diingat bila
kelak `VERIFY_TURNSTILE_THRESHOLD` diturunkan.
