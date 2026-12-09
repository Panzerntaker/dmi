# Round 10 — Plan (9 Des 2026): email delivery Brevo+Resend, gmail-only, batch fix orchestration

Lanjutan `audit/round9-reaudit-visual-regression.md` (sudah di GitHub di
`origin/security-update`) dan laporan audit sesi `0652e81b`/`703b2602` di
`/home/hansa/audit_dmi/` (belum di-push dari mesin ini). Dokumen ini adalah
**plan kerja**, bukan laporan selesai. Status per item ditulis apa adanya;
yang belum live tidak ditulis seolah sudah live.

Konteks baseline terverifikasi 9 Des 2026:

- Repo lokal `security-update@75d7ec7` (remote GitHub sama), STB live
  `75d7ec7` di `stb-print 100.79.26.53:/var/www/dharmasagi`.
- Suite lokal di HEAD `75d7ec7`: **279 passed / 2 skipped** (direproduksi
  Hermes, bukan cuma klaim sesi backend).
- `registrations=0`, `admins=2` sehat (uid+email+role cocok), sampah uji lama
  261 users + 23 inquiries `@example.*` **belum dibersihkan** (nunggu izin Hans).
- `MAIL_MAILER=log`, `LOG_LEVEL=warning`, `APP_URL=http://100.79.26.53`
  (IP Tailscale): reset password mati total, 89 baris
  `password_reset_tokens` yatim di prod, 0 token di log (level debug vs warning).

Orchestration: `72693084` = owner backend (fix+deploy), `0652e81b` =
security/test (tidak edit `app/`, hanya `tests/`+ledger), `703b2602` =
pentester eksternal tunnel (tidak edit repo). Touch-set disjoint; deploy
hanya lewat `deploy/deploy.sh` dari sesi backend.

---

## 1. Email delivery — Brevo primary target + Resend alternatif (keputusan Hans 9 Des)

Hans memilih **Brevo + Resend** dibandingkan Gmail SMTP dan Resend-only.
Implementasinya **satu mailer aktif lewat SMTP**, bukan dua provider aktif
bersamaan. Dua-duanya tidak menyelesaikan `APP_URL` publik (lihat §3).

### 1.1 Kenapa satu mailer, bukan dua aktif

- Reset password + verifikasi email adalah satu alur transaksional yang sama;
  dua provider aktif berarti dua tempat kegagalan, dua cek `delivery_configured`,
  dan risiko email dobel/hilang diam-diam di failover.
- Failover ke mailer `log` **dilarang** untuk reset/verifikasi (menelan email,
  token dibuat percuma — akar masalah 89 token yatim saat ini). Failover
  `smtp -> log` yang ada di `config/mail.php:82-89` harus diganti: hanya antar
  transport nyata, atau tidak ada failover sama sekali.
- Primary/fallback antar-provider hanya masuk akal bila satu provider terbukti
  sering gagal; tidak ada bukti itu untuk volume DMI sekarang.

### 1.2 Konfigurasi target (SMTP, nol package baru)

Brevo (primary yang direncanakan, kuota harian lebih besar):

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=<SMTP login Brevo>        # dari Settings > SMTP & API > SMTP (bisa [id]@smtp-brevo.com)
MAIL_PASSWORD=<SMTP key Brevo>          # BUKAN API key, BUKAN password login Brevo
MAIL_FROM_ADDRESS=noreply@<domain-Hans-terverifikasi>
MAIL_FROM_NAME="Dharma Masagi"
```

Resend (alternatif, bila Hans pilih Resend duluan):

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp.resend.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=resend
MAIL_PASSWORD=<RESEND_API_KEY>          # API key sama dengan RESEND_API_KEY
RESEND_API_KEY=<...>
MAIL_FROM_ADDRESS=noreply@<domain-Hans-terverifikasi>
MAIL_FROM_NAME="Dharma Masagi"
```

Catatan nama env: repo saat ini memakai `MAIL_ENCRYPTION` (`.env.example:86`,
`config/mail.php` smtp block), bukan `MAIL_SCHEME` sebagai satu-satunya jalur.
Backend wajib menyamakan dengan yang benar-benar dibaca
`config/mail.php` di Laravel versi ini, dan mendokumentasikannya di
`.env.example` + `DEPLOY.md`.

Perbandingan kuota (docs resmi, dicek 9 Des 2026):

| Hal | Brevo Free | Resend Free (plan Hans) |
|---|---|---|
| Kuota | 300 email/hari, reset harian, tanpa rollover | 3.000/bulan, maks 100/hari, 3 domain |
| Per bulan | ±9.000 | 3.000 |
| Kredensial SMTP | SMTP login + SMTP key | username `resend` + API key |
| Sender tanpa domain sendiri | Dialihkan Brevo ke `<email>@<id>.t-sender-sib.com` (transactional) | `onboarding@resend.dev` hanya untuk testing ke pemilik akun |
| Domain terverifikasi | DKIM/DMARC di Brevo | SPF/DKIM di Resend |
| Package Laravel | Tidak perlu (SMTP relay) | Tidak perlu untuk SMTP; perlu `resend/resend-laravel` hanya untuk `MAIL_MAILER=resend` native — **belum ada di `composer.json`**, jadi jalur SMTP yang dipakai |

Lima hal yang tetap dibutuhkan provider mana pun:

1. Akun provider dibuat Hans sendiri; kredensial **hanya** di `.env` STB
   (mode 640 `root:www-data`), tidak pernah di chat/Git/log/laporan.
2. Domain pengirim terverifikasi provider (SPF/DKIM/DMARC). `noreply@` dari
   domain yang belum terverifikasi akan gagal/ditolak.
3. `delivery_configured` tidak boleh `true` hanya karena `MAIL_MAILER=smtp`:
   bila username/password/from kosong untuk provider terpilih,
   `delivery_configured=false`. Sekarang `config/mail.php:127-131` hanya
   mengecek mailer bukan `log`/`array` — belum cukup.
4. Bila `delivery_configured=false`: jangan buat baris
   `password_reset_tokens` (guard sebelum broker) — kecuali jalur admin
   artisan eksplisit. Flag `passwordResetAvailable` mengikuti pola
   `emailVerificationAvailable` yang sudah ada; `/lupa-password` dan tautan
   di `/masuk` menyesuaikan. Timing forgot tetap seragam + defer + floor
   400 ms (fix `75d7ec7` tidak boleh regresi).
5. Queue: `ResetPasswordNotification` belum `ShouldQueue`;
   `User::sendPasswordResetNotification` memakai `defer()`. SMTP sinkron di
   FPM STB bisa menahan worker. Deploy `stb-armbian.md:160-162` sudah
   merencanakan queue database + worker begitu SMTP diisi — backend wajib
   cek apakah worker benar-benar aktif sebelum mengasumsikan, beri timeout
   SMTP eksplisit, dan jangan tampilkan error SMTP mentah ke respons.
   Risiko queue: `failed_jobs` menyimpan payload notifikasi (token) —
   rekomendasi retention/redaksi dicatat sesi security.

### 1.3 OTP

Tidak ada OTP numerik di kode sekarang. Yang ada: tautan verifikasi email
(`VerifyEmailNotification`, signed URL Laravel) dan tautan reset
(`ResetPasswordNotification`). Keputusan plan: **"OTP" = tautan verifikasi
email via Brevo/Resend SMTP**. Sistem OTP angka baru (tabel, expiry, attempt
counter, UI) tidak dibangun tanpa persetujuan eksplisit Hans — itu scope
creep dan permukaan brute-force baru.

### 1.4 Gmail-only untuk akun baru (keputusan Hans 9 Des)

- Berlaku **hanya** pada pembuatan akun baru: register API
  (`Api/AuthController::register`) + register web (`Web/AuthController::register`).
- Tidak berlaku untuk: login, forgot/reset, inquiry, pendaftaran tamu,
  admin existing/manual, seeder/factory test.
- Normalisasi `strtolower(trim())` dulu, lalu domain **persis** `gmail.com`.
  `googlemail.com`, sub-domain, `gmail.co.id`, `x@gmail.com.evil.com` ditolak
  dengan pesan yang sama: "Pendaftaran akun hanya menerima email @gmail.com."
- Rule reusable mengikuti pola `NotDisposableEmail`
  (`app/Rules/GmailAccountEmail.php`), validasi domain **sebelum** cek duplikat
  supaya tidak jadi oracle keberadaan akun. Respons anti-enumerasi untuk
  gmail valid tetap identik seperti sekarang.
- Test wajib (sesi `0652e81b`, hanya di `tests/`): gmail diterima;
  googlemail/non-gmail/subdomain-evil ditolak; uppercase lolos setelah
  normalisasi; user lama non-gmail tetap bisa login/forgot. Test harus FAIL
  di `75d7ec7` dan PASS setelah patch backend.
- Backend wajib melaporkan count user non-gmail di prod (read-only) supaya
  tidak ada akun lama yang terblokir tanpa disadari.

---

## 2. Batch fix backend (sesi 72693084, sudah dispatch)

Touch-set hanya milik backend; sesi lain tidak edit `app/`.

1. **EnsureAdmin uid-authoritative** — `EnsureAdmin.php` + `EnsureAdminWeb.php`
   sekarang menerima `email OR uid`. Otoritas hanya dari baris `admins` yang
   `uid == users.uid` DAN `users.role == 'admin'`. Prod 2 baris sehat, tidak
   ada lockout. *Status kerja lokal 9 Des: commit `adfb64c` (ahead 1, belum
   push/deploy), test `AdminAuthorityTest` dibuat sesi backend.*
2. **Guard delete program** — `registrations.program_id` tidak punya FK;
   hapus program meng-yatimkan registrations. Tolak (409) bila ada
   registrations memegang kursi / certificates terkait, API+web sama.
   *Status kerja lokal: `ProgramDeletionGuard` + edit
   `ProgramController`/`AdminController` masih working tree, belum commit.*
3. **WEB-DAFTAR-SILENT-ERROR** — `@include('partials.flash')` tidak ada di
   layout site/katalog; error validasi `POST /daftar` dari modal katalog
   senyap. Tambahkan di layout yang benar, tanpa dobel di program page.
4. **Reset mati** — sesuai §1: guard token bila `delivery_configured=false`,
   `passwordResetAvailable` jujur, `resets.url` defensif dari `APP_URL`
   (tanpa Host header), jalur reset admin teraudit tanpa token di log.
5. **Inquiry topic** — API `sometimes|required` vs web required+allowlist.
   Samakan hanya bila tidak memecah klien; bila ragu, laporkan.
6. **Ops deploy** — symlink nginx `sites-enabled -> sites-available`
   (live sekarang masih file reguler stale 8 Des), bersihkan `tests/` +
   `phpunit.xml` + cache basi di prod lewat mekanisme deploy yang aman,
   gate `php artisan test` lokal sebelum deploy, conditional
   `composer install` hanya bila `composer.lock` berubah (deploy exclude
   `/vendor/`).
7. **Dilarang:** assessor plaintext di `CertificateResource` diubah tanpa
   izin Hans (keputusan bisnis, cuma laporan opsi); sentuh `.env` live
   selain set tidak oleh Hans; rsync manual/`chown -R` (deploy hanya
   `deploy/deploy.sh`); push sebelum suite hijau.

Sesi `0652e81b` menulis test regresi item 1–4 + gmail-only (harus fail di
HEAD lama, pass setelah fix) dan adversarial review read-only. Sesi
`703b2602` re-attack eksternal via tunnel setelah deploy, maks ~20 probe,
append `live_findings.jsonl` id `ORCH-703B-*`, tidak edit repo.

---

## 3. Security admin / M2FA — plan lama yang Hans ingat (belum implementasi)

Sumbernya dua lapis dan sekarang sengaja disatukan di sini (9 Des 2026):

1. **Detail teknis (lokal, tidak di GitHub):**
   `/home/hansa/audit/admin-panel-audit.md` §4 “A2 — MFA (rekomendasi, belum
   diimplementasikan)”. Rekomendasi isinya: TOTP (`pragmarx/google2fa`) —
   secret terenkripsi di `users`, langkah kedua setelah password, halaman
   enrolment di `/admin`, wajibkan untuk semua admin sebelum go-live.
   Alternatif cepat dari sumber yang sama: aktifkan `ADMIN_IP_ALLOWLIST` +
   Cloudflare Access di depan `/admin`. Temuan yang sama dicatat sesi audit
   `0652e81b` dan artefak pentest `/home/hansa/strix_audit_dmi/build_artifacts.py`
   (F-09: “MFA opsional-wajib untuk admin”). Hans sempat bertanya cara kerja
   implementasinya di sesi `0652e81b` (“mfa admin gmn tuh cara kerjanya di
   implement... ga skrg tapi... ini cuman demo”) — jadi rencana ini memang
   pernah dibahas, tapi sebagai demo/penjelasan, bukan commit.
2. **Satu baris di GitHub:** `audit/round9-reaudit-visual-regression.md:189`
   (ada di `origin/security-update`): “Cloudflare Access + MFA untuk
   `/admin*` — Butuh akun Cloudflare”, ditunda bersama hardening sisi admin
   (item A4 throttle route tulis admin juga ditunda di tabel yang sama).

Yang **sudah ada di kode** (bukan M2FA): `ADMIN_IP_ALLOWLIST`
(`config/dmi.php:185`, dicek di `EnsureAdminWeb.php:27-28`), lockout/throttle
login web+API, otoritas admin uid-authoritative (batch §2 item 1). Yang
**belum ada**: package M2FA apa pun — `composer.json` hanya punya
`laravel/sanctum ^4.5`, tidak ada Fortify/`google2fa`/WebAuthn/passkey, tidak
ada tabel/kolom TOTP, tidak ada halaman enrolment, tidak ada enforcement
step-2 di login admin.

Plan implementasi bila Hans menyalakan (bukan bagian batch fix sekarang —
jangan campur ke touch-set `72693084` batch §2):

1. Wajib-admin saja dulu (bukan semua user): setelah password valid untuk
   akun `role=admin`, paksa challenge TOTP sebelum session `'admin'` penuh.
   Member biasa tidak dipaksa.
2. Enrolment: admin generate secret (QR `otpauth://`), konfirmasi 1 kode,
   secret disimpan terenkripsi (`Crypt`/cast `encrypted`), recovery codes
   hash sekali pakai, audit enrolment/disable ke `AuditLogger`.
3. Enforcement: roll-out bertahap — grace period tertulis, break-glass
   hanya via artisan di STB oleh Hans (tidak ada bypass web), disable admin
   mencabut secret+recovery+token Sanctum.
4. Alternatif/komplementer tanpa kode baru: Cloudflare Access di depan
   `/admin*` (butuh akun/domain Hans — sama blocker-nya dengan §4), dan/atau
   `ADMIN_IP_ALLOWLIST` diisi alamat statis admin. Keduanya bukan pengganti
   TOTP, hanya lapis sebelum password.
5. Test wajib sebelum deploy: admin tanpa enrolment terblokir dari `/admin`
   setelah grace; kode salah/berulang/kedaluwarsa ditolak; recovery code
   sekali pakai; member biasa tidak kena step-2; bypass via API token
   member ditolak `EnsureAdmin`. Kerjaan ini **di luar** batch orchestration
   saat ini — butuh keputusan Hans eksplisit “nyalakan M2FA” sebelum dispatch.

---

## 4. APP_URL publik tetap — BLOCKER terpisah, belum diputus Hans

Email terkirim ≠ link reset bisa dibuka. `APP_URL=http://100.79.26.53`
(IP Tailscale) dan tunnel aktif adalah Quick Tunnel
`supports-timeline-riverside-hired.trycloudflare.com` yang hostname-nya
berubah tiap restart `cloudflared`. Keduanya tidak cocok jadi `APP_URL`
permanen.

Yang dibutuhkan (keputusan + eksekusi Hans/domain Hans):

1. Domain sendiri (bisa sama dengan domain pengirim Brevo/Resend).
2. Named Cloudflare Tunnel `dmi-stb` di STB + route hostname publik,
   mis. `dmi.<domain>` -> `http://localhost:80`. Panduan:
   `deploy/stb-armbian.md` §8 + dashboard Cloudflare Zero Trust.
3. Setelah DNS mengarah: `APP_URL=https://dmi.<domain>` di `.env` STB,
   `MAIL_FROM_ADDRESS` di domain terverifikasi provider.
4. Selama host publik tetap belum ada: `passwordResetAvailable` harus jujur
   (link dari IP Tailscale tidak bisa dipakai publik) dan token tidak boleh
   dibuat percuma — kecuali Hans secara eksplisit menerima link IP untuk
   pemakaian internal saja.

**Belum beres — menunggu dari Hans:** (a) domain yang dipakai,
(b) kredensial Brevo SMTP *atau* Resend API key terpasang sendiri di `.env`
STB, (c) setuju/tidak OTP=link verifikasi dan `googlemail.com` ditolak,
(d) hostname publik permanen di atas.

---

## 5. Status GitHub (dicek 9 Des 2026, public API + `git ls-remote`)

| Isi | Di GitHub? |
|---|---|
| Panel admin (Blade + API + middleware + tests) | Ya — di `main` (`c6f1b00`) dan `security-update` (`75d7ec7`) |
| `audit/round5`–`round9` + skrip | Ya — di `origin/security-update` |
| Issues di repo | 0 issue |
| Branch remote | Hanya `main` + `security-update` |
| Laporan audit di `/home/hansa/audit_dmi/` (`REKOMENDASI.txt`, `TEMUAN_TERBUKA.csv`, `live_findings.jsonl`) + `/home/hansa/audit/admin-panel-audit.md` (teks detail M2FA A2) | **Tidak** — hanya di mesin ini, bukan file repo |
| Plan M2FA di GitHub | Hanya satu baris `round9:189` (Cloudflare Access + MFA, ditunda). Detail TOTP/enrolment (§3) ada di file lokal di atas, **belum masuk repo** — sekarang diringkaskan di `round10-plan.md` lokal ini |
| Commit fix batch ini (`adfb64c` + working tree guard delete) | **Belum push** — lokal `ahead 1` + uncommitted, dari mesin yang sama dengan sesi backend |
| Dokumen plan ini (`audit/round10-plan.md`) | **Baru dibuat lokal** — perlu commit+push sesi backend/Hermes setelah review, jangan push bersamaan dengan working tree backend yang belum selesai |

Konsekuensi: siapa pun yang clone dari GitHub sekarang melihat panel admin
dan audit sampai round9, tapi **tidak** melihat plan round10, temuan audit
terbuka, atau fix yang sedang berjalan. Push harus menunggu batch backend
commit rapi + suite hijau; jangan push working tree mentah.
