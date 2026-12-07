# Audit Round 6 — Fix J8/J7/H5b/I7, Temp Mail, Rate Limit per IP & Reaudit Penuh

**Target:** https://supports-timeline-riverside-hired.trycloudflare.com (STB `100.79.26.53`)
**Tanggal:** 7 Desember 2026
**Ruang lingkup:** Perbaikan J8 (PHP EOL), J7 (backup), H5b (biaya argon2), I7 (enumerasi akun); pemblokiran domain temp mail; penegasan rate limit per IP; pembersihan data uji. Sisi admin (A4) tetap ditunda sesuai instruksi.
**Metode:** Pengujian aktif terhadap instance live, verifikasi langsung di server (SSH), dan 176 test otomatis (1.034 assertion).

---

## Ringkasan Eksekutif

| Status | Jumlah |
|---|---|
| PASS (terverifikasi live) | 61 |
| FIXED pada putaran ini | 9 |
| OPEN (butuh keputusan/infra) | 4 |

**Perbaikan pada putaran ini:**

| ID | Severity | Temuan | Status |
|---|---|---|---|
| J8 | High | PHP 8.2.36 EOL 31 Des 2026; service `php8.2-fpm` masih aktif memakan **318 MB** RAM di kotak 1,7 GB | **FIXED** — PHP 8.3.37 dari repo Sury; 8.2 di-purge, RAM bebas naik 176 → 238 MB |
| J7 | High | Tidak ada backup otomatis sama sekali | **FIXED** — timer harian 02:30 WIB, AES-256 + PBKDF2, verifikasi `PRAGMA integrity_check` pada snapshot **dan** hasil dekripsi, retensi 14 hari, restore diuji |
| H5b | Medium | argon2id `m=65536,t=4` = 1,34 dtk + 64 MB per verify di ARM → amplifier DoS (6 worker × 64 MB) | **FIXED** — `m=19456,t=2` = 199 ms + 19 MB (batas minimum OWASP); hash lama di-rehash |
| I7 | Medium | `POST /api/auth/register` memakai `unique:users,email` → 422 "Email sudah terdaftar" | **FIXED** — respons seragam 201 `{message}` tanpa user/token untuk email baru **dan** duplikat |
| — | Medium | Tidak ada pemblokiran email sekali-pakai; siapa pun bisa mendaftar dengan temp mail | **FIXED** — daftar 10.535 domain + 31 fragmen merek, berlaku di 6 jalur |
| — | Medium | **Regresi yang saya buat sendiri**: setelah menurunkan biaya hash, 3 akun lama masih ber-hash 1,4 dtk sementara dummy 0,19 dtk → timing oracle terbuka kembali | **FIXED** — rehash seluruh hash tersimpan + `needsRehash` di jalur login API |
| — | Medium | Audit log bisa diubah lewat `forceFill()->save()`; guard `update()` dilewati karena `save()` memanggil `performUpdate()` langsung. **Terbukti**: baris id=1 berubah jadi `TAMPERED` | **FIXED** — override `save()`; baris dipulihkan dari backup |
| — | Low | nginx membalas `429` berupa **HTML** ke klien `/api/*` saat batas laju nginx yang menolak — kontrak JSON rusak | **FIXED** — `error_page 429 = @api_rate_limited` |
| — | Low | `sites-enabled/dharmasagi` berubah jadi file nyata (bukan symlink) dan `sites-available` masih menunjuk `php8.2-fpm.sock` — deploy ulang nginx akan mematikan situs | **FIXED** — symlink dipulihkan, kedua sisi memakai 8.3 |

**Empat temuan yang masih terbuka:**

| ID | Severity | Temuan | Kenapa belum diperbaiki |
|---|---|---|---|
| J4 | High | SSH `PermitRootLogin yes` + `PasswordAuthentication yes`, fail2ban mati, tanpa UFW | Berisiko mengunci diri sendiri; perlu sesi cadangan Tailscale |
| J5 | Medium | `0.0.0.0:631` (cupsd), `0.0.0.0:111` (rpcbind), `0.0.0.0:5355` (LLMNR) terbuka | Butuh konfirmasi apakah CUPS dipakai untuk cetak |
| J7b | Medium | Backup masih di disk yang sama dengan aplikasi | Butuh tujuan offsite (belum ada kredensial) |
| A4 | Low | 15 route tulis admin belum ber-`throttle` | Ditunda atas instruksi |

---

## 1. J8 — PHP 8.2 EOL → 8.3.37

**Sebelum:** `PHP 8.2.36`, security support berakhir **31 Desember 2026** (24 hari lagi). Dua pool FPM berjalan bersamaan: 8.2 (melayani) dan 8.3 sisa instalasi.

**Tindakan:**
1. Repo Sury ditambahkan (`/etc/apt/sources.list.d/sury-php.list`, keyring `sury-php.gpg`).
2. `php8.3-{fpm,cli,bcmath,curl,gd,mbstring,opcache,readline,sqlite3,xml,zip}` dipasang → **8.3.37**.
3. Pool `dmi.conf` dibuat untuk 8.3 (parameter identik: `pm=static`, `max_children=6`, `memory_limit=160M`, opcache 64 MB).
4. nginx diarahkan ke `/run/php/php8.3-fpm.sock` (4 lokasi).
5. `php8.2-fpm` dihentikan, di-disable, lalu seluruh paket `php8.2-*` **di-purge**; `/etc/php/8.2` dihapus.

**Bukti:**
```
PHP 8.3.37 (cli) (built: Nov 20 2026 14:50:36) (NTS)
argon2id=yes, bcrypt=yes          # ekstensi kripto utuh
/etc/php/  ->  8.3               # 8.2 hilang
grep -c php8.2 sites-available: 0 ; sites-enabled: 0
Mem: used 515 MB -> 455 MB ; available 1277 -> 1337 MB
```
Seluruh halaman `200` setelah upgrade. `Laravel Framework 12.74.0` berjalan normal di 8.3.

---

## 2. J7 — Backup otomatis

**Sebelum:** `/var/backups/` hanya berisi state apt. Tidak ada cron, tidak ada timer, tidak ada salinan DB.

**Dibangun:**
- `/usr/local/bin/dmi-backup.sh` (mode 700)
- `dmi-backup.service` (oneshot, `MemoryMax=256M`, `Nice=10`)
- `dmi-backup.timer` (`OnCalendar=*-*-* 02:30:00`, `Persistent=true`, `RandomizedDelaySec=300`)

**Desain yang membuatnya bisa dipercaya:**

| Properti | Implementasi |
|---|---|
| Konsisten | `sqlite3 .backup` (API snapshot SQLite), **bukan** `cp` yang bisa menyalin halaman setengah tertulis |
| Terenkripsi | AES-256-CBC + PBKDF2 200.000 iterasi; kunci `/root/.config/dmi/backup.key` mode 600 |
| Tidak bocor ke `ps` | Kunci dibaca via `-pass file:`, tidak pernah muncul di argv |
| Terverifikasi | `PRAGMA integrity_check` pada snapshot **sebelum** diarsipkan, dan pada hasil dekripsi **sesudah**; arsip gagal → dihapus + exit non-zero |
| Retensi | 14 hari, `find -mtime +14 -delete` |
| Audit | `journalctl -u dmi-backup.service` |

Isi arsip: `database.sqlite`, `storage/app/public`, `public/images/partners/uploaded`, `.env`, nginx site, pool FPM, plus `MANIFEST.txt`.

**Bukti restore (dijalankan sungguhan, bukan asumsi):**
```
arsip: /var/backups/dharmasagi/dmi-20261207-131918.tar.gz.enc
isi: config database.sqlite MANIFEST.txt partners-uploaded storage-app-public
manifest: php=8.3.37  db_bytes=311296  users=6  certificates=2
PRAGMA integrity_check -> ok
baris: 37 users / 3 certs / 14 partners   (saat snapshot diambil)
kunci salah -> exit 2 (dekripsi gagal, seperti seharusnya)
```
Timer aktif: `NEXT Tue 2026-12-08 02:34:58 WIB`.

**Perbaikan tambahan:** zona waktu server ternyata **Asia/Shanghai (+0800)**, bukan WIB. Diperbaiki ke `Asia/Jakarta` — tanpa ini, backup "02:30" jalan pada 01:30 WIB dan seluruh timestamp log meleset satu jam.

---

## 3. H5b — Biaya argon2 sebagai amplifier DoS

**Sebelum:** `m=65536, t=4` → **1.339 ms hash / 1.314 ms verify / 64 MB** per operasi, di kotak 1,7 GB dengan `pm.max_children=6`. Enam login paralel = 384 MB RAM + 6 worker sibuk ~1,3 detik.

**Benchmark di perangkat (PHP 8.3, STB aarch64):**

| Parameter | hash | verify | mem/hash |
|---|---|---|---|
| `m=65536,t=4` (lama) | 1339 ms | 1314 ms | 64 MB |
| `m=32768,t=3` | 494 ms | 495 ms | 32 MB |
| **`m=19456,t=2` (dipilih)** | **199 ms** | **190 ms** | **19 MB** |
| `m=12288,t=3` | 163 ms | 163 ms | 12 MB |
| `bcrypt cost=12` | 610 ms | 609 ms | ~0 |

**Dipilih `m=19456, t=2, p=1`** — konfigurasi minimum yang direkomendasikan OWASP Password Storage Cheat Sheet. Turun ke `m=12288` akan melemahkan ketahanan cracking offline, jadi tidak diambil.

**Bukti di server:**
```
hash=207ms  dummy=193ms  mem=19MB per hash
```

**Migrasi hash lama.** Hash argon2 menyimpan parameternya sendiri, jadi hash `m=65536` tetap bisa diverifikasi — tetapi selama belum di-rehash, verifikasinya tetap 1,4 dtk. Jalur web memakai `Auth::attempt` sehingga `rehash_on_login` bawaan Laravel bekerja; **jalur API tidak**, karena memakai `Hash::check` manual. Ditambahkan `Hash::needsRehash()` eksplisit di `Api\AuthController::login`.

---

## 4. I7 — Enumerasi akun lewat respons pendaftaran

**Sebelum:** `'email' => [..., 'unique:users,email']` menghasilkan `422 Email sudah terdaftar.` — endpoint publik yang memberi tahu apakah sebuah email punya akun.

**Sesudah:** aturan `unique` dihapus. Pemeriksaan duplikat dilakukan manual, dan **kedua jalur membalas identik**:

```json
HTTP 201
{"message":"Pendaftaran diterima. Jika email tersebut belum terdaftar, akun Anda sudah aktif dan siap digunakan."}
```

Token dan objek `user` **tidak lagi** dikembalikan dari endpoint register (kalau hanya jalur email-baru yang dapat token, keberadaan token itu sendiri jadi oracle). Klien login sendiri setelah mendaftar — persis alur web `/daftar-akun` yang sudah begitu sejak awal.

Jalur duplikat juga menjalankan satu `Hash::make()` supaya biaya komputasinya setara dan tidak bisa dibedakan dari waktu respons.

**Bukti live:**
```
BARU: {"message":"Pendaftaran diterima. Jika email tersebut belum terdaftar, ..."}
DUP : {"message":"Pendaftaran diterima. Jika email tersebut belum terdaftar, ..."}
IDENTIK? YA

waktu (5 sampel): baru 0.295/0.302/0.274/0.279 s ; dup 0.266/0.265/0.254/0.250 s
setelah rehash   : existing 0.29 s ; unknown 0.29 s
```
Test `test_register_duplicate_email_response_is_indistinguishable` membandingkan **byte-per-byte** body kedua respons, bukan hanya status code.

---

## 5. Pemblokiran email sekali-pakai (temp mail)

**Aturan:** domain biasa diterima; hanya penyedia surat sementara yang ditolak.

**Sumber data:** `resources/data/disposable-email-domains.txt` — **10.535 domain** (daftar publik disposable-email-domains) + 31 fragmen merek (`tempmail`, `guerrillamail`, `mailinator`, `yopmail`, `10minutemail`, …). Fragmen menangkap domain baru seperti `tempmail-asia.net` yang belum masuk daftar.

**Pencocokan:** domain persis **dan** seluruh parent-nya (`sub.mailinator.com` → `mailinator.com`), case-insensitive, titik di ujung diabaikan. Allowlist eksplisit untuk `example.com/.org/.net` dan `dharmasagi.local` agar test dan akun internal tidak ikut terblokir.

**Berlaku di 6 jalur:** `/daftar-akun` (web), `/api/auth/register`, `/daftar` (pendaftaran peserta, web), `/api/registrations`, `/kontak` (web), `/api/inquiries`.

**Bukti live:**
```
orang@mailinator.com     -> 422 "Email sementara (temp mail) tidak diterima..."
orang@guerrillamail.com  -> 422
orang@tempmail.net       -> 422
orang@yopmail.com        -> 422
orang@10minutemail.com   -> 422
orang@sharklasers.com    -> 422

orang@gmail.com          -> 201 (diterima)
orang@yahoo.co.id        -> 201
orang@smkn7.sch.id       -> 201
orang@dharmasagi.co.id   -> 201
```
Web form juga menolak: `POST /daftar-akun` dengan `orang@mailinator.com` → 302 + pesan "sementara (temp mail) tidak diterima".

**Catatan jujur soal batasnya:** daftar statis selalu bisa ketinggalan domain baru. Yang menutup celah itu bukan daftar, melainkan kombinasi rate limit per IP + login lockout + verifikasi email. Verifikasi email belum aktif karena `MAIL_MAILER=log` — begitu SMTP diisi, akun temp mail otomatis tidak bisa dipakai.

---

## 6. Rate limit per IP — dan buktinya tidak bisa diakali

**Kondisi limiter:**

| Limiter | Bucket | Batas |
|---|---|---|
| `auth` | per IP + per email | 10/menit + 5/menit |
| `public-forms` | per IP | 6/menit + 60/jam |
| `cert-lookup` | per IP (HTML & JSON berbagi) | 20/menit + 300/jam |
| `api` | per uid (auth) / per IP (guest) | 120/menit / 30/menit |

**Pertahanan terhadap pemalsuan IP.** Dua lapis, keduanya harus benar:

1. **nginx** — `real_ip_header CF-Connecting-IP` dengan `set_real_ip_from 127.0.0.1`. Hanya koneksi dari cloudflared lokal yang boleh menentukan IP klien. Menembak port 80 langsung dengan `CF-Connecting-IP` palsu **tidak** dihargai.
2. **Laravel** — `trustProxies(at: '*', headers: HEADER_X_FORWARDED_PROTO)`. Hanya `X-Forwarded-Proto` yang dipercaya; `X-Forwarded-For` **tidak**, sehingga `$request->ip()` tidak bisa digeser lewat header.

**Bukti live — 20 request, IP palsu berbeda di setiap request:**
```
dari host eksternal: 422 422 422 429 429 429 ... (429 mulai request ke-4)
```
(bucket sudah terisi dari uji sebelumnya; yang penting: **tidak pernah kembali ke 422** walau `X-Forwarded-For` dan `CF-Connecting-IP` terus berubah)

**Bukti dua IP berbeda punya jatah terpisah** (test `test_different_real_ips_get_independent_buckets`):
```
IP A habiskan jatah -> request berikutnya 429
IP B (baru)         -> 422   ← tidak ikut terblokir
```

**Test regresi benar-benar menangkap kebocoran.** Saya sempat melonggarkan `trustProxies` jadi `trustProxies(at: '*')` (mempercayai XFF) dan menjalankan ulang test: **2 dari 4 test gagal** — `spoofed forwarded for does not create a new bucket` dan `public form limiter is per ip`. Setelah dikembalikan, 4/4 lulus. Artinya test ini bukan hiasan.

**Perbaikan yang ikut ditemukan:** saat batas laju **nginx** (bukan Laravel) yang menolak, klien `/api/*` menerima **HTML** `429 Too Many Requests`, bukan JSON. Kontrak API rusak. Ditambahkan `error_page 429 = @api_rate_limited` yang membalas `{"message":"Terlalu banyak permintaan..."}` + header `Retry-After`. Diverifikasi live: request ke-12 mengembalikan JSON.

---

## 7. Pembersihan data uji

Dihapus dari server:

| Objek | Sebelum | Sesudah |
|---|---|---|
| User uji (`audit.*`, `qa.*`, `rt.*`, `ma.*`, `xss*`, `nobody*`, …) | 37 | **3** (hans, admin2, peserta) |
| Registrasi uji | 14 | **0** |
| Inquiry uji | 5 | **0** |
| Sertifikat uji berisi `<img src=x onerror=alert(1)>` | 3 | **2** (hanya seed) |
| Logo mitra uji (`audit4-oksvg-*.svg`, `mitra-svg-aman-*.svg`) | 4 | **0** (hanya `.gitkeep`) |
| Partner uji | 14 | **14** (semua partner resmi, tidak ada yang uji) |
| Personal access token yatim | 66 | **0** |

**Kuota batch dipulihkan** — uji kursi sebelumnya sempat menggeser `bi-analyst` dari 6/11 menjadi 0/6. Sekarang seluruh 12 batch cocok persis dengan `database/seed-data/seed-programs.json`.

Backup DB diambil **sebelum** penghapusan: `/root/pre-cleanup-20261207-123716.sqlite`.

**Catatan penting — ada penguji lain di LAN.** Selama putaran ini, host lain terus membuat akun dan pendaftaran uji:

| Host | IP | Waktu (WIB) | Yang dibuat |
|---|---|---|---|
| lain | `192.168.1.233` | 13:11–13:13 | `webtest1796623913`, `admin@dmi.co.id`, `audit-door` |
| lain | `192.168.1.246` | 13:28–13:33 | 4 registrasi `audit…`, 1 `anon…`, 4 `burn…` |
| lain | `192.168.1.241/.242` | 13:14–13:15 | percobaan login berulang (semua 422) |

Data itu **bukan** buatan saya dan saya **tidak** menghapusnya — menghapus data penguji lain bukan wewenang saya. Akibatnya angka di tabel di atas adalah kondisi tepat setelah pembersihan saya (3 user / 0 registrasi); beberapa saat kemudian jumlahnya bertambah lagi karena aktivitas host tersebut.

Kuota batch juga ikut tergeser oleh registrasi itu: `admin-kantor 17→12`, `admin-kantor 22→21`, `digital-marketing 15→14`, `junior-web 14→13`. Kalau semua data uji itu memang boleh dihapus, jalankan pemulihan kuota:

```sql
DELETE FROM registrations WHERE email LIKE 'audit%' OR email LIKE 'burn%' OR email LIKE 'anon%';
UPDATE program_batches SET seats = 17 WHERE id = 9;
UPDATE program_batches SET seats = 22 WHERE id = 10;
UPDATE program_batches SET seats = 15 WHERE id = 8;
UPDATE program_batches SET seats = 14 WHERE id = 6;
```

---

## 8. Temuan baru dari reaudit (bukan bagian tugas awal)

### 8.1 Audit log bisa diubah lewat `forceFill()->save()` — FIXED

`AuditLog` sudah meng-override `update()` dan `delete()`, tetapi **`save()` tidak**. Eloquent memanggil `performUpdate()` langsung dari `save()`, jadi `$log->forceFill(['action' => 'x'])->save()` melewati guard sepenuhnya.

Dibuktikan di server:
```
UPDATE BERHASIL (buruk)      ← baris id=1 berubah jadi "TAMPERED"
DELETE DITOLAK: Audit log bersifat append-only dan tidak boleh dihapus.
```

Override `save()` ditambahkan (tolak bila `$this->exists`). Setelah deploy:
```
UPDATE DITOLAK: Audit log bersifat append-only dan tidak boleh diubah.
DELETE DITOLAK: Audit log bersifat append-only dan tidak boleh dihapus.
```
Baris yang sempat saya rusak dipulihkan dari backup menjadi `registration.status_changed` / `admin2@dharmasagi.local` / `2026-11-29 12:09:04`. Enam test baru mengunci perilaku ini.

### 8.2 Drift konfigurasi nginx — FIXED

`sed -i` pada symlink `sites-enabled/dharmasagi` mengubahnya menjadi file nyata, sehingga `sites-available/dharmasagi` tertinggal dan **masih menunjuk `php8.2-fpm.sock`**. Siapa pun yang menjalankan `ln -sf` standar (atau deploy ulang sesuai dokumentasi) akan mematikan situs dengan 502 karena socket 8.2 sudah tidak ada.

Symlink dipulihkan, kedua sisi memakai `php8.3-fpm.sock`, dan `deploy/nginx.conf` di repo disamakan dengan konfigurasi live.

### 8.3 Batas panjang kata sandi tidak konsisten — FIXED

Form registrasi memakai `minlength="8"` dengan teks "(min. 8 karakter)", sedangkan server mewajibkan 10 karakter + huruf + angka. Pengguna yang mengisi 8–9 karakter lolos validasi browser lalu ditolak server tanpa penjelasan yang jelas. Form disamakan ke 10.

---

## 9. Hasil reaudit menyeluruh

Seluruh permukaan diuji ulang setelah semua perubahan.

### 9.1 Autentikasi & sesi
| Uji | Hasil | Bukti |
|---|---|---|
| Login admin web | PASS | 302 → `/admin` 200 |
| Login peserta API | PASS | 200 + token |
| Session regenerated saat login | PASS | ID sesi berubah (bukan fixation) |
| Cookie sesi | PASS | `httponly; samesite=lax` |
| Halaman auth tidak di-cache | PASS | `Cache-Control: no-store, private` |
| Login lockout 5 gagal | PASS | test `account is locked after five failed logins` |
| Timing login setara | PASS | existing 0.29 s vs unknown 0.29 s |

### 9.2 Otorisasi
| Uji | Hasil |
|---|---|
| Tamu → `/admin`, `/admin/audit`, `/admin/pendaftaran`, `/admin/sertifikat`, `/admin/mitra`, `/admin/pesan`, `/akun` | 302 semua |
| Peserta (Bearer) → `/api/admins`, `/api/registrations` | 403 |
| Peserta → batal pendaftaran orang lain | 404 |
| `/api/registrations/me` dengan token peserta | 200 (hanya miliknya) |

### 9.3 Injeksi & XSS
| Uji | Hasil |
|---|---|
| SQLi cert lookup (`' OR '1'='1`, `UNION SELECT password`) | 404, tidak membocorkan |
| SQLi search katalog (`' OR 1=1--`) | 1 hasil vs 7 normal → tidak dieksekusi |
| SSTI `{{7*7}}` | tidak dievaluasi |
| Path traversal `/verifikasi?cert=../../.env` | 0 kemunculan `APP_KEY` |
| Traversal ke `/etc/passwd` | 0 kemunculan `root:x:` |
| XSS `?cert=<script>alert(1)</script>` | 0 tag mentah, ter-escape `&lt;SCRIPT&gt;ALERT(1)...` |
| XSS katalog `?q=<script>` | 0 tag mentah, 2 entitas ter-escape |
| Header injection `User-Agent` ber-CRLF | 200, tanpa header `X-Injected` |
| CSV/formula injection saat export | PASS (test) |

### 9.4 CSRF, method, CORS
| Uji | Hasil |
|---|---|
| POST `/daftar`, `/kontak`, `/masuk` tanpa token | 419 |
| PUT/DELETE/PATCH/TRACE/OPTIONS pada `/` | 405 |
| CORS `Origin: https://evil.example` | tidak ada `Access-Control-*` |

### 9.5 Eksposur berkas
`/.env` 403 · `/.git/config` 403 · `/database/database.sqlite` 404 · `/storage/logs/*.log` 404 · `/artisan` 404 · `/composer.json` 404 · `/composer.lock` 404 · `/phpunit.xml` 404

### 9.6 Header keamanan (via tunnel HTTPS)
```
strict-transport-security: max-age=31536000; includeSubDomains
content-security-policy: default-src 'self'; script-src 'self' 'nonce-...' https://challenges.cloudflare.com;
  object-src 'none'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'
x-frame-options: SAMEORIGIN
x-content-type-options: nosniff
referrer-policy: strict-origin-when-cross-origin
permissions-policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()
```
HSTS hanya muncul di HTTPS — benar, karena header itu memang hanya bermakna di sana. Lewat tunnel publik: ada. Lewat HTTP langsung: tidak, sesuai spesifikasi.

### 9.7 Verifikasi sertifikat & PoW
| Uji | Hasil |
|---|---|
| Challenge setelah 5 miss | `data-pow-challenge="…"`, `data-pow-difficulty="18"` |
| Aritmetika lama ("Berapa hasil") | 0 kemunculan |
| Solve 18-bit + submit | 200, holder "Hans P****" tampil |
| Replay token yang sama | **ditolak**, holder bocor 0, pesan "Verifikasi keamanan belum valid" |
| Masking holder anonim | `"Hans P****"`, `holderMasked: true` |
| Kuota HTML+JSON berbagi | habis di JSON → HTML juga 429 |

### 9.8 Mass assignment & BOLA
Kirim `totalPrice:1, status:"paid", userId:"usr_admin", regCode:"HACKED"` pada `POST /api/registrations`:
```
regCode: DMI-REG-202612-BI-4470   ← dibuat server
userId : usr_pezteawy...          ← dari token, bukan body
totalPrice: 575000                ← dihitung ulang server
```
Semua nilai serangan diabaikan. Baris uji dihapus, kuota batch dikembalikan.

### 9.9 Rate limit live
```
/api/auth/forgot-password   : 10× 200, lalu 429
/api/inquiries              : 6× 201, lalu 429 (JSON)
/api/certificates/{id}      : 5× 404, lalu 429
```

### 9.10 Error handling
```
/nonexistent 404 · /api/nonexistent 404 (JSON) · /admin/nonexistent 404
/api/certificates/%00 -> 400 dari nginx
Tidak ada stack trace / path vendor di body galat.
```

### 9.11 Izin berkas
```
.env                    640 root:www-data      → sudo -u nobody: DITOLAK
database.sqlite         640 www-data:www-data  → sudo -u nobody: DITOLAK
storage/logs/*.log      660 www-data:www-data
resources/data/*.txt    644 root:www-data
```

### 9.12 Dependensi & test
```
composer audit : No security vulnerability advisories found.
npm audit      : found 0 vulnerabilities
php artisan test: 176 passed (1034 assertions)
paritas repo↔server: 0 file berbeda
```

---

## 10. Status temuan lama

| ID | Temuan | Status sekarang |
|---|---|---|
| J8 | PHP 8.2 EOL | **FIXED** — 8.3.37 |
| J7 | Tanpa backup | **FIXED** — timer + verifikasi + restore teruji |
| H5b | argon2 amplifier DoS | **FIXED** — 199 ms / 19 MB, hash lama di-rehash |
| I7 | Enumerasi via "Email sudah terdaftar" | **FIXED** — respons + timing seragam |
| — | Temp mail | **FIXED** — 10.535 domain + fragmen, 6 jalur |
| — | Audit log mutable | **FIXED** (temuan baru) |
| — | HTML 429 ke API | **FIXED** (temuan baru) |
| — | Drift nginx 8.2 | **FIXED** (temuan baru) |
| — | Password form 8 vs server 10 | **FIXED** (temuan baru) |
| J4 | SSH root+password, fail2ban mati | OPEN |
| J5 | Port 631/111/5355 terbuka | OPEN |
| J7b | Backup belum offsite | OPEN |
| A4 | 15 route tulis admin tanpa throttle | OPEN (ditunda) |

---

## 11. Catatan operasional untuk deploy berikutnya

1. **`opcache.validate_timestamps=0`** di pool produksi. Setiap deploy **wajib** `systemctl reload php8.3-fpm`, kalau tidak worker menyajikan kode lama.
2. **rsync dengan `--chmod` eksplisit.** Tanpa itu, berkas membawa mode lokal (600) dan php-fpm tidak bisa membaca → seluruh situs 500.
3. **`config:cache` setiap deploy.** Kalau tidak, perubahan `config/*.php` (mis. parameter argon) tidak terbaca.
4. **`sites-enabled` harus tetap symlink** ke `sites-available`. Jangan pernah `sed -i` langsung pada symlink.
5. **Kunci backup** ada di `/root/.config/dmi/backup.key`. Simpan salinan di luar server — tanpa itu arsip tidak bisa dibuka.

6. **`.env` TIDAK ikut rsync** (memang dikecualikan). Kalau sebuah variabel baru ditambahkan ke `config/*.php` sebagai default, server tetap benar karena memakai default — tetapi kalau nilainya pernah di-override di `.env` server, itu yang menang. Pada putaran ini `ARGON_MEMORY`/`ARGON_TIME` sudah ditambahkan manual ke `.env` server **dan** diverifikasi lewat `config()`.

Semua langkah di atas sudah tercatat di `deploy/stb-armbian.md` dan `deploy/BACKUP-RESTORE.md`.
