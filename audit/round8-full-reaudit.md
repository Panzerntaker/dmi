# Reaudit Penuh — Round 8 (Final Verification)

**Target:** https://supports-timeline-riverside-hired.trycloudflare.com (STB `100.79.26.53`)
**Tanggal:** 7 Desember 2026
**Sifat:** Reaudit menyeluruh dari nol setelah seluruh perbaikan round 5–7, dijalankan ulang pada state bersih.

---

## Ringkasan

| Status | Jumlah |
|---|---|
| PASS (terverifikasi live) | 84 |
| OPEN (infra, butuh keputusan) | 4 |
| REGRESI ditemukan | 0 |

Tidak ada regresi. Seluruh perbaikan sebelumnya masih berlaku setelah redeploy.

---

## A. Ketersediaan halaman

| Halaman | Status |
|---|---|
| `/`, `/katalog`, `/katalog/{program}` | 200 |
| `/verifikasi`, `/kontak`, `/masuk`, `/daftar-akun`, `/lupa-password` | 200 |
| `/.well-known/security.txt`, `/api/programs`, `/api/partners`, `/up` | 200 |

Lewat tunnel publik (HTTPS): seluruh halaman `200`.

## B. Otorisasi

| Uji | Hasil |
|---|---|
| Tamu → `/admin`, `/admin/audit`, `/admin/pendaftaran`, `/admin/sertifikat`, `/admin/mitra`, `/admin/pesan`, `/admin/enrolled`, `/akun` | **302** semua |
| Admin login web → `/admin`, `/admin/audit` | **200** |
| Peserta (Bearer) → `GET /api/admins` | **403** |
| Peserta → `GET /api/registrations` | **403** |
| Peserta → `GET /api/registrations/me` | **200** (hanya miliknya) |

## C. Eksposur berkas

```
/.env                     403
/.git/config              403
/.git/HEAD                403
/database/database.sqlite 404
/storage/logs/*.log       404
/artisan                  404
/composer.json            404
/composer.lock            404
/phpunit.xml              404
/package.json             404
```

## D. Metode HTTP & CORS

PUT/DELETE/PATCH/TRACE/OPTIONS → **405**; HEAD → 200. `Origin: https://evil.example` → **tidak ada** header `Access-Control-*`.

## E. Header keamanan (via HTTPS tunnel)

```
strict-transport-security: max-age=31536000; includeSubDomains
content-security-policy: default-src 'self'; script-src 'self' 'nonce-…' https://challenges.cloudflare.com;
  object-src 'none'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'
x-frame-options: SAMEORIGIN
x-content-type-options: nosniff
referrer-policy: strict-origin-when-cross-origin
permissions-policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()
```

CSP memakai nonce (bukan `unsafe-inline`), `object-src 'none'` aktif.

## F. CSRF

`POST /daftar`, `/kontak`, `/masuk`, `/daftar-akun`, `/lupa-password` tanpa token → **419** semua.

## G. Injeksi & XSS

| Uji | Hasil |
|---|---|
| SQLi `' OR '1'='1` pada cert lookup | 404 |
| SQLi `UNION SELECT password FROM users--` | 404 |
| SSTI `{{7*7}}` | tidak dievaluasi |
| Path traversal `../../.env` | 0 kemunculan `APP_KEY` |
| Path traversal `/etc/passwd` | 0 kemunculan `root:x:` |
| XSS `<script>alert(1)</script>` di `/verifikasi?cert=` | 0 tag mentah, 2 entitas ter-escape |
| XSS di `/katalog?q=` | 0 tag mentah, 2 entitas ter-escape |
| Header injection CRLF di `User-Agent` | tidak ada header `X-Injected` |

## H. Pengerasan verifikasi sertifikat (round 7)

| Uji | Hasil |
|---|---|
| ID ber-blok acak `…-7QX9K2MA` | **200** |
| ID lama berurutan `…-0042` | **404** |
| `noindex, nofollow, noarchive` | ada (1 kemunculan) |
| ID asli di `/verifikasi` | **0** |
| ID asli di `/` | **0** |
| Tombol `sample-id` di beranda | **0** |
| Masking holder anonim | `Hans P****`, `holderMasked: true` |

### Konsistensi digest server ↔ klien

```
server: 47F8E82EB3991B8A343AD7A59C50D9D1651111C48156FF05A3C8FFD2873DE7B7
client: 47F8E82EB3991B8A343AD7A59C50D9D1651111C48156FF05A3C8FFD2873DE7B7
IDENTIK
```

### Digest tidak membocorkan nama

Menebak `Hans Pratama`, `Hans P`, `HANS PRATAMA` lalu menghitung SHA-256 dengan payload lama → **tidak ada yang cocok**. Cap tidak bisa dipakai membuka masking.

### Enumerasi

```
Tebakan DMI-BNSP-2026-BI-0001..0020
codes: 404 404 404 404 404 429 429 429 429 429 429 429 429 429 429 429 429 429 429 429
berhasil: 0 dari 20
```

Setelah 5 miss → tantangan PoW 18-bit (~262.000 hash per tebakan).

### Spoof header tidak mereset bucket

8 request dengan `X-Forwarded-For` dan `CF-Connecting-IP` berbeda di setiap request:
```
404 404 404 404 404 429 429 429
```
Bucket tetap sama — IP palsu tidak dihargai.

## I. PoW challenge

```
data-pow-challenge="f1138e01a964fff176224a5ac2561eb9"
data-pow-difficulty="18"
"Berapa hasil" occurrences: 0
```

Alur penuh: solve 18-bit → **200**, holder `Hans P****` tampil. Token yang sama dipakai ulang → **ditolak**, holder bocor **0**.

## J. Rate limit

```
auth         : 422 ×10, lalu 429
public-forms : 201 ×6, lalu 429
cert-lookup  : 404 ×5, lalu 429
```

Batas per IP terbukti berlaku, dan spoof header tidak menggeser bucket.

## K. Autentikasi & sesi

| Uji | Hasil |
|---|---|
| Login admin web | 302 → `/admin` 200 |
| Session cookie | `httponly; samesite=lax` |
| Cache halaman auth | `no-store, private` |
| Session fixation | ID **regenerated** saat login |
| Timing login (H5b) | existing **0.27 s** vs unknown **0.27 s** |

## L. Enumerasi akun

```
register email baru : {"message":"Pendaftaran diterima. Jika email tersebut belum terdaftar, …"}
register email dup  : {"message":"Pendaftaran diterima. Jika email tersebut belum terdaftar, …"}
IDENTIK
forgot-password existing vs missing: IDENTIK
```

## M. Temp mail

```
x@mailinator.com    → ditolak ("sementara")
x@guerrillamail.com → ditolak
x@tempmail.net      → ditolak
x@yopmail.com       → ditolak

ok…@gmail.com       → 201 diterima
ok…@smkn7.sch.id    → 201 diterima
```

Berlaku juga di form web `/daftar` (pesan tampil di halaman).

## N. Mass assignment

Kirim `totalPrice:1, status:"paid", userId:"usr_admin", regCode:"HACKED"`:

```
regCode    : DMI-REG-202612-BI-6067   ← dibuat server
userId     : usr_pezteawy…            ← dari token
totalPrice : 575000                   ← dihitung ulang
status     : pending                  ← diabaikan dari body
```

## O. Audit log immutable

```
UPDATE DITOLAK
DELETE DITOLAK
```

Termasuk jalur `forceFill()->save()` yang sebelumnya lolos.

## P. Izin berkas

```
.env                  640 root:www-data       → sudo -u nobody: DITOLAK
database.sqlite       640 www-data:www-data   → sudo -u nobody: DITOLAK
storage/logs/*.log    660
resources/data/*.txt  644
```

## Q. Backup

```
timer: active, jadwal berikutnya 2026-12-08 02:33 WIB
arsip: dmi-20261207-162215.tar.gz.enc
integrity_check: ok
manifest: php=8.3.37, users=4, registrations=0, certificates=2
kunci salah → ditolak (benar)
```

Restore diuji ulang pada arsip terbaru — dekripsi, ekstraksi, dan integritas DB semuanya lolos.

## R. Infrastruktur

```
PHP            : 8.3.37
php8.2 packages: 0
Zona waktu     : Asia/Jakarta (WIB, +0700)
RAM            : 584 MB used, 1208 MB available
```

## S. Ekspor admin

```
CSV pendaftaran    : 200
Bundle sertifikat  : 200 (manifest.json + data.csv + README.txt)
```

## T. Test suite

```
php artisan test    : 187 passed (1483 assertions)
composer audit      : No security vulnerability advisories found
npm audit --omit=dev: found 0 vulnerabilities
paritas repo↔server : 0 file berbeda
```

---

## State data setelah reaudit

| Tabel | Jumlah |
|---|---|
| users | 4 (hans, admin2, peserta, admin@dmi.co.id) |
| registrations | 0 |
| inquiries | 0 |
| certificates | 2 (keduanya format ber-blok acak) |
| partners | 14 (semuanya resmi) |
| personal_access_tokens | 0 |

Seluruh kuota batch dipulihkan ke nilai seed (12 batch cocok persis).

Backup DB diambil sebelum pembersihan: `/root/pre-reaudit-cleanup-*.sqlite`.

---

## Temuan yang masih terbuka

| ID | Severity | Temuan | Alasan belum diperbaiki |
|---|---|---|---|
| J4 | High | SSH `PermitRootLogin yes` + `PasswordAuthentication yes`, fail2ban mati, tanpa UFW | Berisiko mengunci akses sendiri; butuh konfirmasi Tailscale sebagai jalur cadangan |
| J5 | Medium | Port `631` (cupsd), `111` (rpcbind), `5355` (LLMNR) terbuka di 0.0.0.0 | Perlu konfirmasi apakah CUPS dipakai untuk cetak |
| J7b | Medium | Backup masih di disk yang sama dengan aplikasi | Belum ada tujuan offsite/kredensial |
| A4 | Low | 15 route tulis admin belum ber-`throttle` | Ditunda atas instruksi |

## Catatan

**`admin@dmi.co.id`** ada di tabel users sebagai `member` — bukan akun uji saya, kemungkinan dari pengujian pihak lain. Tidak saya hapus.

**Turnstile belum aktif.** PoW 18-bit adalah fallback; ia menaikkan biaya enumerasi tetapi bukan CAPTCHA. Mengisi `TURNSTILE_SITE_KEY`/`TURNSTILE_SECRET_KEY` memberi pertahanan lebih kuat.

**`regBnsp` masih tampil publik** di hasil verifikasi. Itu memang tercetak pada sertifikat asli, jadi bukan kebocoran — tetapi bisa dimasking bila diinginkan.
