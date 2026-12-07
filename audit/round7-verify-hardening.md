# Verifikasi Sertifikat — Pengerasan Anti-Tebak (Round 7)

**Target:** https://supports-timeline-riverside-hired.trycloudflare.com (STB `100.79.26.53`)
**Tanggal:** 7 Desember 2026
**Masalah yang dilaporkan:** "verifikasi sertifikasi masih terlalu mudah ditebak"

---

## Kenapa memang mudah ditebak

Verifikasi publik sebelumnya hanya bergantung pada satu hal: **ID sertifikat yang tidak diketahui penyerang**. Begitu ID-nya bisa ditebak, seluruh data kredensial (skema, unit kompetensi, tanggal, asesor, cap integritas) terbuka — hanya nama pemegang yang disamarkan.

Ada empat jalur tebakan yang semuanya terbuka:

| # | Jalur | Kenapa berbahaya |
|---|---|---|
| 1 | **ID berurutan** — `DMI-BNSP-2026-BI-0042` | Nomor urut 4 digit. Iterasi `0001..9999` memanen seluruh registry per skema per tahun. |
| 2 | **ID asli dipublikasikan** di beranda & halaman verifikasi | Tiga ID terbaru ditampilkan sebagai tombol "coba contoh". Penyerang dapat titik awal valid gratis, plus tahu siapa yang baru disertifikasi. |
| 3 | **Cap SHA-256 memuat nama lengkap** | Semua field lain publik. Penyerang menebak nama belakang, menghitung SHA-256 sendiri, lalu mencocokkan dengan cap. Masking `Hans P****` jadi sia-sia. |
| 4 | **Halaman hasil terindeks mesin pencari** | URL `/verifikasi?cert=...` memuat ID. Begitu terindeks, daftar ID valid tersedia publik. |

Ditambah satu kelemahan struktural: pembatas laju hanya **per IP** (5 miss → tantangan), sehingga enumerasi terdistribusi (banyak IP, 5 tebakan masing-masing) tidak pernah menyentuh tantangan sama sekali.

---

## Perbaikan

### 1. ID sertifikat mendapat blok acak 8 karakter

**Sebelum:** `DMI-BNSP-2026-BI-0042` → 10.000 kemungkinan per skema per tahun.

**Sesudah:** `DMI-BNSP-2026-BI-0042-7QX9K2MA` → **32⁸ = 1,1 triliun** kemungkinan tambahan.

Alfabet **Crockford Base32** (`0-9 A-Z` tanpa `I`, `L`, `O`, `U`) dipilih agar tidak tertukar dengan `1`/`0` saat dibaca ulang dari lembar cetak. Nomor urut tetap ada untuk keterbacaan admin, tetapi tidak lagi menjadi penghalang.

Diimplementasikan di **empat tempat** yang harus konsisten:

| Lokasi | Peran |
|---|---|
| `IdentifierService::makeCertificateId()` | Pembuat ID di server (admin web) |
| `IdentifierService::certificateIdPattern()` | Satu sumber pola validasi untuk web + API |
| `resources/views/admin/certificates.blade.php` | Tombol "Auto" memakai `crypto.getRandomValues` |
| `src/utils/crypto.ts` → `randomCertSuffix()` | Pembuat ID di SPA |

**Bukti live** — tombol Auto di panel admin:
```
value="DMI-BNSP-2026-BI-0003-N44MBG4P"
```

**Uji entropi** (`test_certificate_id_suffix_is_random_and_unique`): 200 ID dibuat dengan nomor urut **sama** → 200 ID unik, semuanya valid.

### 2. ID asli berhenti dipublikasikan

Beranda dan halaman verifikasi dulu menampilkan tiga ID terbaru dari registry. Sekarang daftar contoh **kosong secara default** dan hanya bisa diisi eksplisit lewat `VERIFY_SAMPLES`.

```php
'verify_samples' => array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('VERIFY_SAMPLES', ''))
))),
```

**Bukti live:**
```
/verifikasi  → 0 kemunculan ID asli, 0 tombol sample-id
/            → 0 kemunculan ID asli
```

Placeholder dan teks bantuan juga diganti dari `DMI-BNSP-2026-BI-0042` (ID nyata) menjadi `DMI-BNSP-2026-XX-0001-7QX9K2MA` (contoh ilustratif yang tidak ada di registry).

### 3. Cap integritas tidak lagi memuat nama pemegang

**Sebelum** — payload: `certId|holder|scheme|unitGroup|issued|regBnsp`

Karena `certId`, `scheme`, `unitGroup`, `issued`, dan `regBnsp` semuanya tampil publik, satu-satunya variabel tak diketahui adalah `holder`. Menebak nama lalu menghitung SHA-256 adalah serangan kamus yang sepele.

**Sesudah** — payload: `certId|scheme|unitGroup|issued|regBnsp`

Nama pemegang dikeluarkan. Cap tetap mendeteksi perubahan data kredensial, tetapi tidak lagi menjadi oracle untuk nama.

**Bukti live** (server vs klien, harus identik):
```
server: 47F8E82EB3991B8A343AD7A59C50D9D1651111C48156FF05A3C8FFD2873DE7B7
client: 47F8E82EB3991B8A343AD7A59C50D9D1651111C48156FF05A3C8FFD2873DE7B7
```

**Uji brute force** — menebak nama dengan payload lama:
```
tebakan "Hans Pratama"     -> tidak cocok
tebakan "Hans P"           -> tidak cocok
payload tanpa nama         -> cocok
```

**Kenapa bukan HMAC.** Saya sempat memakai `hash_hmac` dengan `app.key`. Ditolak sendiri karena **rotasi `APP_KEY` akan mengubah cap SELURUH sertifikat** — lembar yang sudah dicetak tidak lagi cocok dengan basis data. Mengeluarkan nama dari payload memberi manfaat yang sama tanpa ketergantungan pada kunci.

Diimplementasikan konsisten di `VerificationSecurityService`, `public/js/cert-renderer.js`, `src/utils/crypto.ts`, dan `src/components/AdminPanel.tsx`.

### 4. Halaman verifikasi tidak diindeks

```html
<meta name="robots" content="noindex, nofollow, noarchive">
```

URL hasil memuat ID sertifikat; mengindeksnya sama dengan menerbitkan daftar target.

### 5. Ambang miss GLOBAL (anti-enumerasi terdistribusi)

Pembatas per IP saja tidak menahan penyerang dengan banyak IP. Ditambahkan penghitung lintas IP:

```php
public function requiresChallenge(string $ip): bool
{
    return $this->missCount($ip) >= $this->missThreshold()
        || $this->globalMissCount() >= $this->globalMissThreshold();
}
```

- Ambang: **150** miss (`VERIFY_GLOBAL_MISS_THRESHOLD`), jendela 15 menit.
- Penghitung global **tidak** di-reset oleh `clearMisses()`: satu pengunjung yang lolos tantangan tidak boleh menghapus sinyal serangan yang sedang berjalan.
- Saat ambang tercapai, dicatat `verify.enumeration_suspected` di log.

**Bukti** (`test_global_miss_threshold_blocks_distributed_enumeration`): 10 IP berbeda, masing-masing 1 tebakan (tidak ada yang menyentuh ambang per IP 5) → IP baru ke-11 langsung diminta tantangan.

### 6. ID format lama: tantangan wajib per pencarian (opsional)

Sertifikat yang telanjur dicetak dengan format lama tetap harus bisa diverifikasi. Tetapi format itu berurutan, jadi setiap tebakannya harus berbiaya:

```php
public function requiresChallengeForId(string $ip, ?string $certId): bool
```

Bila `VERIFY_CHALLENGE_LEGACY_IDS=true`, **setiap** pencarian dengan ID format lama langsung memerlukan PoW — bukan setelah 5 miss. Biaya enumerasi jadi melekat per tebakan.

Default `false` karena seed demo memakai format lama; untuk produksi dengan banyak sertifikat lama, nyalakan.

---

## Migrasi data di server

Sertifikat seed dimigrasikan ke format baru:

| Sebelum | Sesudah |
|---|---|
| `DMI-BNSP-2026-BI-0042` | `DMI-BNSP-2026-BI-0042-7QX9K2MA` |
| `DMI-BNSP-2026-DS-0108` | `DMI-BNSP-2026-DS-0108-3NPM8TVW` |

Baris lama dihapus dari server agar tidak menyisakan pintu masuk berurutan.

**Bukti:**
```
ID baru  -> 200, holder "Hans P****", digest 47F8E82E...
ID lama  -> 404
```

---

## Hasil pengujian enumerasi (live)

```
Tebakan 0001..0020  -> berhasil: 0 dari 20
5 tebakan berurutan -> 404 404 404 404 404
tebakan ke-6        -> 429 + challenge PoW 18-bit
```

Setelah 5 miss, setiap tebakan berikutnya menuntut ~262.000 hash SHA-256. Untuk memanen 10.000 ID lama, penyerang harus menyelesaikan ±2.000 PoW — biaya komputasi yang tidak lagi sepadan.

---

## Yang TIDAK saya ubah (dan alasannya)

**Masking nama tetap ada.** Penonton anonim melihat `Hans P****`. Ini bukan pengganti kontrol akses, melainkan lapisan privasi (UU PDP) — dan sekarang tidak bisa lagi ditembus lewat cap integritas.

**Verifikasi tetap publik tanpa login.** Itu memang tujuan halaman ini: siapa pun yang memegang sertifikat harus bisa membuktikan keasliannya. Yang diperkuat adalah biaya menebak, bukan aksesnya.

**Nomor urut masih terlihat.** `-0042-` memberi tahu penyerang bahwa ada ≥42 sertifikat. Itu tidak berbahaya: yang menentukan adalah blok acak 8 karakter setelahnya.

---

## Status test

```
php artisan test : 187 passed (1483 assertions)
composer audit   : No security vulnerability advisories found
npm audit        : found 0 vulnerabilities
paritas repo↔server : 0 file berbeda
```

Test baru yang mengunci perilaku ini:

| Test | Menjaga |
|---|---|
| `certificate ids are not sequentially guessable` | Format ID wajib ber-blok acak |
| `certificate id suffix is random and unique` | 200 ID unik dengan nomor urut sama |
| `certificate id suffix avoids ambiguous characters` | Tidak ada `I`/`L`/`O`/`U` |
| `legacy certificate id without suffix still valid` | Sertifikat tercetak lama tetap terbaca |
| `anonymous digest is keyed and cannot be bruteforced` | Cap tanpa nama pemegang |
| `public verification page does not leak real certificate ids` | Tidak ada ID asli di halaman publik |
| `verification page lists clickable sample ids when configured` | Contoh hanya muncul bila diisi eksplisit |
| `global miss threshold blocks distributed enumeration` | Ambang lintas IP |
| `legacy ids require challenge on every lookup when enabled` | PoW per lookup ID lama |
| `admin cannot save certificate without random suffix` | Validasi format di jalur admin |

---

## Sisa risiko

1. **Sertifikat lama yang sudah tercetak.** Kalau ada di luar seed, formatnya berurutan. Mitigasi: `VERIFY_CHALLENGE_LEGACY_IDS=true`, atau terbitkan ulang.
2. **Turnstile belum aktif.** PoW 18-bit adalah fallback; ia menaikkan biaya tetapi bukan CAPTCHA. Mengisi `TURNSTILE_SITE_KEY`/`TURNSTILE_SECRET_KEY` memberi pertahanan yang lebih kuat.
3. **`regBnsp` masih publik.** Nomor registrasi BNSP terlihat di hasil verifikasi. Itu memang data yang tercetak pada sertifikat asli, jadi bukan kebocoran — tetapi kalau ingin diminimalkan, field ini bisa dimasking untuk penonton anonim.
