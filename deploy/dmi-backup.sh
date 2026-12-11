#!/usr/bin/env bash
#
# Backup harian Dharma Masagi TUK (DB + storage unggahan + konfigurasi).
#
# Dipasang di STB sebagai /usr/local/bin/dmi-backup.sh dan dijalankan oleh
# systemd timer dmi-backup.timer (lihat deploy/dmi-backup.timer).
#
# Driver DB dibaca dari DB_CONNECTION di ${APP_DIR}/.env (tanpa men-source
# .env: nilai tidak pernah dieksekusi shell). sqlite (default Laravel)
# memakai `sqlite3 .backup`; mariadb/mysql memakai mariadb-dump/mysqldump
# --single-transaction. Driver lain (pgsql, sqlsrv) ditolak eksplisit --
# gagal keras lebih baik daripada diam-diam membackup file sqlite lama.
#
# Sifat backup:
#   - Konsisten: SQLite memakai `sqlite3 .backup` (bukan `cp`) supaya tidak
#     menyalin file yang sedang ditulis (WAL/journal); MariaDB/MySQL
#     memakai --single-transaction (read-only snapshot, tanpa lock tulis).
#   - Terenkripsi: AES-256-CBC + PBKDF2 (iter 200000), kunci di
#     /root/.config/dmi/backup.key (mode 600, root saja). Tanpa kunci, isi
#     arsip tidak bisa dibaca meski file backup bocor keluar server.
#   - Terverifikasi: setiap arsip dibuka ulang dan diperiksa kembali
#     (SQLite: `PRAGMA integrity_check`; MariaDB dump: header dump +
#     CREATE TABLE; MANIFEST row-count live dengan fallback baris INSERT).
#     Arsip yang gagal verifikasi dihapus dan skrip
#     keluar non-zero (systemd menandainya failed).
#   - Retensi: BACKUP_RETENTION_DAYS hari (default 14).
#
# Pemulihan (lihat deploy/BACKUP-RESTORE.md):
#   openssl enc -d -aes-256-cbc -pbkdf2 -pass file:/root/.config/dmi/backup.key \
#     -in /var/backups/dharmasagi/dmi-YYYYmmdd-HHMMSS.tar.gz.enc | tar -xz -C /restore
#
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/dharmasagi}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/dharmasagi}"
KEY_FILE="${KEY_FILE:-/root/.config/dmi/backup.key}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
ENV_FILE="${APP_DIR}/.env"
MYSQL_CNF="${MYSQL_CNF:-/etc/dmi-backup.my.cnf}"
DB_FILE_DEFAULT="${APP_DIR}/database/database.sqlite"
DB_FILE="${DB_FILE:-$DB_FILE_DEFAULT}"  # hanya dipakai cabang sqlite

STAMP="$(date +%Y%m%d-%H%M%S)"
WORK="$(mktemp -d /tmp/dmi-backup.XXXXXX)"
ARCHIVE="${BACKUP_DIR}/dmi-${STAMP}.tar.gz.enc"
LOG_TAG="dmi-backup"

cleanup() { rm -rf "$WORK"; }
trap cleanup EXIT

log() { logger -t "$LOG_TAG" -- "$*" || true; echo "[$(date -Is)] $*"; }

fail() { log "GAGAL: $*"; exit 1; }

[ -r "$KEY_FILE" ] || fail "kunci backup tidak ada: $KEY_FILE"
[ -r "$ENV_FILE" ] || fail ".env tidak ada: $ENV_FILE (driver DB tidak bisa ditentukan)"

# Baca satu kunci dari .env tanpa men-source-nya (nilai tidak dieksekusi).
# Baris terakhir menang (samakan perilaku Laravel dotenv), spasi di sekitar
# '=', prefix 'export', kutip tunggal/ganda, dan CRLF ditangani. grep yang
# tidak match exit 1 -> `|| true` wajib di bawah `set -euo pipefail`.
env_get() {
    local key="$1" val=""
    val="$(grep -E "^[[:space:]]*(export[[:space:]]+)?${key}[[:space:]]*=" "$ENV_FILE" 2>/dev/null | tail -n 1 | cut -d= -f2- | tr -d '\r' | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/" || true)"
    printf '%s' "$val"
}

DB_CONNECTION="$(env_get DB_CONNECTION)"
[ -n "$DB_CONNECTION" ] || DB_CONNECTION="mariadb"   # wave-17 H8-T1: prod MariaDB; kosong = gagal keras di bawah, bukan jalur sqlite mati
case "$DB_CONNECTION" in
    sqlite|mariadb|mysql) : ;;
    *) fail "DB_CONNECTION=${DB_CONNECTION} tidak didukung backup ini (hanya sqlite|mariadb|mysql)" ;;
esac
log "DB_CONNECTION=${DB_CONNECTION}"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

log "mulai backup ${STAMP}"

# 1+2. Snapshot DB konsisten + verifikasi snapshot sebelum diarsipkan.
#       Nama berkas di $WORK dipertahankan sama antar-driver supaya
#       MANIFEST/arsip/verify tidak bercabang lebih dari yang perlu.
DUMP_FILE=""
if [ "$DB_CONNECTION" = "sqlite" ]; then
    [ -r "$DB_FILE" ] || fail "database tidak ditemukan: $DB_FILE"
    sqlite3 "$DB_FILE" ".timeout 15000" ".backup '${WORK}/database.sqlite'" || fail "sqlite .backup gagal"
    INTEGRITY="$(sqlite3 "${WORK}/database.sqlite" 'PRAGMA integrity_check;' || true)"
    [ "$INTEGRITY" = "ok" ] || fail "integrity_check snapshot tidak ok: ${INTEGRITY}"
    DUMP_FILE="${WORK}/database.sqlite"
else
    # --- MariaDB / MySQL ---
    # Password TIDAK PERNAH di argv (terlihat di `ps aux` semua user).
    # Semua kredensial dari ${MYSQL_CNF} (install -m 600 root:root):
    #   [client]
    #   user=<DB_USERNAME>  password=<DB_PASSWORD>  host=<DB_HOST>  port=<DB_PORT>
    #   default-character-set=utf8mb4
    # File harus dibuat/diperbarui admin saat DB_PASSWORD di .env berubah;
    # skrip sengaja tidak membaca DB_PASSWORD ke argv/memory shell.
    [ -r "$MYSQL_CNF" ] || fail "mysqldump.cnf tidak ada: $MYSQL_CNF (buat -m 600, lihat BACKUP-RESTORE.md)"
    DUMP_BIN=""
    for b in mariadb-dump mysqldump; do
        if command -v "$b" >/dev/null 2>&1; then DUMP_BIN="$b"; break; fi
    done
    [ -n "$DUMP_BIN" ] || fail "mariadb-dump/mysqldump tidak ditemukan di PATH"
    MYSQL_CLIENT_BIN=""
    for b in mariadb mysql; do
        if command -v "$b" >/dev/null 2>&1; then MYSQL_CLIENT_BIN="$b"; break; fi
    done
    ROWCOUNT_SOURCE="live"  # berubah ke insert_lines bila client query gagal
    DB_NAME="$(env_get DB_DATABASE)"
    [ -n "$DB_NAME" ] || fail "DB_DATABASE kosong di $ENV_FILE (cabang ${DB_CONNECTION})"
    DUMP_FILE="${WORK}/database.sql"
    # --single-transaction butuh tabel InnoDB; --skip-lock-tables mencegah
    # lock global; --quick streaming row-by-row (memori tetap rendah di STB).
    # --defaults-extra-file WAJIB argumen pertama (client option file).
    "$DUMP_BIN" --defaults-extra-file="$MYSQL_CNF" \
        --single-transaction --routines --triggers --events --quick \
        --skip-lock-tables \
        "$DB_NAME" > "$DUMP_FILE" || fail "dump ${DB_CONNECTION} gagal (${DUMP_BIN})"
    grep -q -m 1 -i "MariaDB dump\|MySQL dump" "$DUMP_FILE" \
        || fail "header dump tidak dikenal (dump kosong/terpotong?)"
    grep -q "^CREATE TABLE" "$DUMP_FILE" || fail "dump tanpa CREATE TABLE (dump kosong/terpotong?)"
fi

# 3. Storage: unggahan logo mitra & file publik yang tidak bisa diregenerasi.
if [ -d "${APP_DIR}/storage/app/public" ]; then
    mkdir -p "${WORK}/storage-app-public"
    cp -a "${APP_DIR}/storage/app/public/." "${WORK}/storage-app-public/" 2>/dev/null || true
fi

if [ -d "${APP_DIR}/public/images/partners/uploaded" ]; then
    mkdir -p "${WORK}/partners-uploaded"
    cp -a "${APP_DIR}/public/images/partners/uploaded/." "${WORK}/partners-uploaded/" 2>/dev/null || true
fi

# 4. Konfigurasi server yang tidak ada di repo git (nginx, fpm pool, .env).
mkdir -p "${WORK}/config"
cp -a "${APP_DIR}/.env" "${WORK}/config/env" 2>/dev/null || true
cp -a /etc/nginx/sites-available/dharmasagi "${WORK}/config/nginx-dharmasagi" 2>/dev/null || true
cp -a /etc/php/*/fpm/pool.d/dmi.conf "${WORK}/config/" 2>/dev/null || true

# 5. Metadata untuk audit pemulihan.
{
    echo "stamp=${STAMP}"
    echo "host=$(hostname)"
    echo "app_dir=${APP_DIR}"
    echo "db_connection=${DB_CONNECTION}"
    echo "php=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
    echo "app_version=$(cd "$APP_DIR" && git rev-parse --short HEAD 2>/dev/null || echo no-git)"
    echo "db_bytes=$(stat -c %s "$DUMP_FILE")"
    echo "db_dump_file=$(basename "$DUMP_FILE")"
    if [ "$DB_CONNECTION" = "sqlite" ]; then
        echo "users=$(sqlite3 "${WORK}/database.sqlite" 'select count(*) from users;' 2>/dev/null || echo '?')"
        echo "registrations=$(sqlite3 "${WORK}/database.sqlite" 'select count(*) from registrations;' 2>/dev/null || echo '?')"
        echo "certificates=$(sqlite3 "${WORK}/database.sqlite" 'select count(*) from certificates;' 2>/dev/null || echo '?')"
    else
        # Row-count manifest: coba COUNT(*) live via client (kredensial
        # dari .my.cnf, sama seperti dump); bila client tidak ada/gagal,
        # fallback hitung baris INSERT di dump. Keduanya boleh gagal --
        # manifest tidak boleh menggagalkan backup yang dump-nya sehat
        # (tabel kosong = 0). Sumber dicatat sebagai rowcount_source.
        for t in users registrations certificates; do
            c=""
            if [ -n "${MYSQL_CLIENT_BIN:-}" ]; then
                c="$("$MYSQL_CLIENT_BIN" --defaults-extra-file="$MYSQL_CNF" -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM \`$t\`" 2>/dev/null || true)"
                # -N/-B: tanpa header/tab; output kotor (multi-baris) ditolak regex di bawah
                case "$c" in ''|*[!0-9]*) c="" ;; esac
            fi
            if [ -z "$c" ]; then
                # Fallback: jumlah baris INSERT (bukan baris tabel; dump
                # extended-insert mengemas banyak row per baris) -- hanya
                # indikator kasar "tabel tidak kosong", ditandai di manifest.
                c="$(grep -c "^INSERT INTO .${t}." "$DUMP_FILE" || true)"
                ROWCOUNT_SOURCE="insert_lines"
            fi
            printf '%s=%s\n' "$t" "${c:-0}"
        done
        echo "rowcount_source=${ROWCOUNT_SOURCE:-live}"
    fi
} > "${WORK}/MANIFEST.txt"

# 6. Arsipkan + enkripsi. Kunci dibaca dari file, tidak pernah muncul di argv
#    proses (`ps aux` aman) maupun di log.
tar -czf - -C "$WORK" . \
    | openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt \
        -pass "file:${KEY_FILE}" \
        -out "$ARCHIVE" || { rm -f "$ARCHIVE"; fail "enkripsi arsip gagal"; }

chmod 600 "$ARCHIVE"

# 7. Verifikasi arsip hasil: dekripsi, buka, cek integritas DB.
VERIFY="${WORK}/verify"
mkdir -p "$VERIFY"
if ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:${KEY_FILE}" \
        -in "$ARCHIVE" | tar -xzf - -C "$VERIFY"; then
    rm -f "$ARCHIVE"
    fail "arsip tidak bisa dibuka kembali (dekripsi/ekstraksi gagal)"
fi

if [ "$DB_CONNECTION" = "sqlite" ]; then
    RESTORED_CHECK="$(sqlite3 "${VERIFY}/database.sqlite" 'PRAGMA integrity_check;' 2>/dev/null || echo 'unreadable')"
    if [ "$RESTORED_CHECK" != "ok" ]; then
        rm -f "$ARCHIVE"
        fail "integritas arsip hasil tidak ok: ${RESTORED_CHECK}"
    fi
else
    # Verifikasi arsip hasil (dekripsi+ekstraksi sudah lolos di atas):
    # dump di dalam arsip harus tidak kosong, berheader dump benar, dan
    # memuat CREATE TABLE. Gagal salah satu = hapus arsip + exit 1.
    [ -s "${VERIFY}/database.sql" ] || { rm -f "$ARCHIVE"; fail "dump kosong di arsip hasil"; }
    grep -q -m 1 -i "MariaDB dump\|MySQL dump" "${VERIFY}/database.sql" \
        || { rm -f "$ARCHIVE"; fail "header dump arsip hasil tidak dikenal"; }
    grep -q "^CREATE TABLE" "${VERIFY}/database.sql" \
        || { rm -f "$ARCHIVE"; fail "arsip hasil tanpa CREATE TABLE"; }
fi

BYTES="$(stat -c %s "$ARCHIVE")"
SHA="$(sha256sum "$ARCHIVE" | awk '{print $1}')"
log "sukses: ${ARCHIVE} (${BYTES} byte, sha256=${SHA:0:16}…)"

# 8. Retensi.
DELETED="$(find "$BACKUP_DIR" -maxdepth 1 -name 'dmi-*.tar.gz.enc' -type f -mtime "+${RETENTION_DAYS}" -print -delete | wc -l)"
if [ "$DELETED" -gt 0 ]; then
    log "retensi: ${DELETED} arsip lama dihapus (>${RETENTION_DAYS} hari)"
fi

exit 0
