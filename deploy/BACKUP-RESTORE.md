# Backup & Pemulihan — Dharma Masagi TUK

Backup otomatis harian, terenkripsi, dan terverifikasi untuk STB Armbian
(`100.79.26.53`, `/var/www/dharmasagi`).

## Ringkasan

| Aspek | Nilai |
|---|---|
| Jadwal | Setiap hari **02:30 WIB** (`dmi-backup.timer`), `Persistent=true` |
| Media | `/var/backups/dharmasagi/dmi-YYYYmmdd-HHMMSS.tar.gz.enc` |
| Enkripsi | AES-256-CBC + PBKDF2 (200.000 iterasi), kunci `/root/.config/dmi/backup.key` |
| Isi | `database.sql` (dump MariaDB), `storage/app/public`, `public/images/partners/uploaded`, `config/` (`.env`, nginx, fpm pool), `MANIFEST.txt` — bagian sqlite di dokumen ini historis sejak wave-16 |
| Retensi | 14 hari (`BACKUP_RETENTION_DAYS`) |
| Verifikasi | Header dump MariaDB + hitung `CREATE TABLE` pada arsip terdekripsi (`dmi-backup.sh`) |
| Log | `journalctl -u dmi-backup.service` |

Backup **tidak** berisi `vendor/` (bisa di-`composer install`). Unggahan logo
mitra ada di `storage/app/public/partners`, di luar cakupan skrip backup ini —
sertakan manual bila logo hasil unggahan perlu ikut dipulihkan.

## Kenapa `sqlite3 .backup`, bukan `cp` (historis — jalur sqlite mati sejak wave-16, di bawah hanya untuk arsip lama)

Menyalin `database.sqlite` dengan `cp` saat php-fpm sedang menulis bisa
menghasilkan file dengan halaman setengah tertulis. `.backup` memakai API
backup SQLite yang membaca snapshot konsisten, termasuk saat WAL aktif.

## Memasang di server baru

```bash
install -m 700 deploy/dmi-backup.sh /usr/local/bin/dmi-backup.sh
install -m 644 deploy/dmi-backup.service /etc/systemd/system/
install -m 644 deploy/dmi-backup.timer   /etc/systemd/system/
mkdir -p /root/.config/dmi
openssl rand -base64 48 > /root/.config/dmi/backup.key
chmod 600 /root/.config/dmi/backup.key

systemctl daemon-reload
systemctl enable --now dmi-backup.timer
systemctl start dmi-backup.service      # jalankan sekali untuk verifikasi
journalctl -u dmi-backup.service -n 20 --no-pager
```

**Simpan salinan `backup.key` di tempat lain** (password manager / media
offline). Tanpa kunci itu, arsip di `/var/backups` tidak bisa dibuka. Jangan
menaruh salinan kunci di dalam direktori backup yang sama.

## Memulihkan

```bash
# 1. Dekripsi + ekstrak ke direktori sementara
R=/tmp/restore; rm -rf "$R"; mkdir -p "$R"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 \
  -pass file:/root/.config/dmi/backup.key \
  -in /var/backups/dharmasagi/dmi-20261207-123511.tar.gz.enc | tar -xzf - -C "$R"

# 2. Periksa manifest dan integritas SEBELUM menyentuh data hidup
cat "$R/MANIFEST.txt"
sqlite3 "$R/database.sqlite" 'PRAGMA integrity_check;'      # harus "ok"
sqlite3 "$R/database.sqlite" 'select count(*) from users;'

# 3. Hentikan penulisan, simpan DB lama, pasang hasil restore
systemctl stop php8.3-fpm
cp -a /var/www/dharmasagi/database/database.sqlite \
      /var/www/dharmasagi/database/database.sqlite.bak-$(date +%s)
install -o www-data -g www-data -m 640 \
      "$R/database.sqlite" /var/www/dharmasagi/database/database.sqlite

# 4. Pulihkan unggahan
cp -a "$R/partners-uploaded/." /var/www/dharmasagi/public/images/partners/uploaded/ 2>/dev/null || true
cp -a "$R/storage-app-public/." /var/www/dharmasagi/storage/app/public/ 2>/dev/null || true

# 5. Bersihkan cache & hidupkan kembali
cd /var/www/dharmasagi
sudo -u www-data php8.3 artisan config:clear
sudo -u www-data php8.3 artisan cache:clear
sudo -u www-data php8.3 artisan view:clear
systemctl start php8.3-fpm
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/up    # harus 200
```

Langkah 2 penting: arsip yang rusak harus diketahui **sebelum** DB hidup
ditimpa, bukan sesudahnya.

## Uji pemulihan berkala

Backup yang tidak pernah diuji restore tidak bisa disebut backup. Lakukan
minimal sebulan sekali di direktori sementara (langkah 1–2 di atas cukup,
tidak perlu menimpa DB hidup) dan pastikan `integrity_check` = `ok` serta
jumlah baris `users`/`registrations` sesuai `MANIFEST.txt`.

## Salinan di luar server

Arsip berada di disk yang sama dengan aplikasi. Untuk ketahanan terhadap
kerusakan disk, tarik arsip terbaru ke mesin lain secara berkala:

```bash
scp root@100.79.26.53:/var/backups/dharmasagi/dmi-*.tar.gz.enc ./backup-offsite/
```

Kunci enkripsi tetap diperlukan untuk membukanya, jadi simpan kunci terpisah
dari arsip.

## Jalur MariaDB (wave-14, pasca-cutover)

Bila `DB_CONNECTION=mariadb|mysql` di `.env` server, `dmi-backup.sh` otomatis
beralih jalur (tanpa mengubah timer/unit):

- Dump memakai `mariadb-dump` (fallback `mysqldump`) dengan
  `--single-transaction --routines --triggers --quick`.
- Kredensial TIDAK pernah di argumen CLI: dibaca dari
  `--defaults-extra-file=/etc/dmi-backup.my.cnf` (mode 600, dibuat sekali):

  ```ini
  [client]
  user=dmi_backup
  password=<password-backup>
  host=127.0.0.1
  port=3306
  ```

- Hasil dump dikompres gzip, dienkripsi sama seperti jalur SQLite
  (AES-256-CBC + PBKDF2 200.000 iterasi), lalu diverifikasi dengan membuka
  ulang arsip: dekripsi + header dump `MariaDB dump`/`MySQL dump` dan
  `MANIFEST.txt` berisi row-count per tabel whitelist.
- Bila file my.cnf hilang atau dump bin tidak ditemukan, skrip gagal
  (exit non-zero) — backup malam tidak boleh diam-diam kosong.

Restore MariaDB: dekripsi arsip ke direktori sementara, periksa header
dump, lalu impor ke database target KOSONG:

```bash
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in dmi-YYYYmmdd-HHMMSS.tar.gz.enc \
  -pass file:/root/.config/dmi/backup.key | tar -xzf - -C /tmp/restore
head -5 /tmp/restore/database.sql
# MARIA-P2-5: restore WAJIB dalam maintenance mode dan ke DB kosong —
# tanpa DROP/CREATE, impor ke DB berisi gagal 1050 di tabel pertama.
sudo -u www-data php8.3 /var/www/dharmasagi/artisan down --retry=60
mariadb -e "DROP DATABASE IF EXISTS dharmasagi; CREATE DATABASE dharmasagi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mariadb dharmasagi < /tmp/restore/database.sql
sudo -u www-data php8.3 /var/www/dharmasagi/artisan up
```

Arsip SQLite lama tetap dapat direstore dengan prosedur SQLite di atas —
dua jalur hidup berdampingan selama masa transisi.
