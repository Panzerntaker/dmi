#!/usr/bin/env bash
#
# Backup harian Dharma Masagi TUK (SQLite + storage unggahan + konfigurasi).
#
# Dipasang di STB sebagai /usr/local/bin/dmi-backup.sh dan dijalankan oleh
# systemd timer dmi-backup.timer (lihat deploy/dmi-backup.timer).
#
# Sifat backup:
#   - Konsisten: memakai `sqlite3 .backup` (bukan `cp`) supaya tidak menyalin
#     file yang sedang ditulis (WAL/journal) dan menghasilkan DB rusak.
#   - Terenkripsi: AES-256-CBC + PBKDF2, kunci di /root/.config/dmi/backup.key
#     (mode 600, root saja). Tanpa kunci, isi arsip tidak bisa dibaca meski
#     file backup bocor keluar server.
#   - Terverifikasi: setiap arsip dibuka ulang dan `PRAGMA integrity_check`
#     dijalankan pada salinan DB. Arsip yang gagal verifikasi dihapus dan
#     skrip keluar non-zero (systemd menandainya failed).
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
DB_FILE="${APP_DIR}/database/database.sqlite"

STAMP="$(date +%Y%m%d-%H%M%S)"
WORK="$(mktemp -d /tmp/dmi-backup.XXXXXX)"
ARCHIVE="${BACKUP_DIR}/dmi-${STAMP}.tar.gz.enc"
LOG_TAG="dmi-backup"

cleanup() { rm -rf "$WORK"; }
trap cleanup EXIT

log() { logger -t "$LOG_TAG" -- "$*" || true; echo "[$(date -Is)] $*"; }

fail() { log "GAGAL: $*"; exit 1; }

[ -r "$KEY_FILE" ] || fail "kunci backup tidak ada: $KEY_FILE"
[ -r "$DB_FILE" ] || fail "database tidak ditemukan: $DB_FILE"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

log "mulai backup ${STAMP}"

# 1. Snapshot konsisten SQLite.
sqlite3 "$DB_FILE" ".timeout 15000" ".backup '${WORK}/database.sqlite'" || fail "sqlite .backup gagal"

# 2. Verifikasi snapshot sebelum diarsipkan.
INTEGRITY="$(sqlite3 "${WORK}/database.sqlite" 'PRAGMA integrity_check;' || true)"
[ "$INTEGRITY" = "ok" ] || fail "integrity_check snapshot tidak ok: ${INTEGRITY}"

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
    echo "php=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
    echo "app_version=$(cd "$APP_DIR" && git rev-parse --short HEAD 2>/dev/null || echo no-git)"
    echo "db_bytes=$(stat -c %s "${WORK}/database.sqlite")"
    echo "users=$(sqlite3 "${WORK}/database.sqlite" 'select count(*) from users;' 2>/dev/null || echo '?')"
    echo "registrations=$(sqlite3 "${WORK}/database.sqlite" 'select count(*) from registrations;' 2>/dev/null || echo '?')"
    echo "certificates=$(sqlite3 "${WORK}/database.sqlite" 'select count(*) from certificates;' 2>/dev/null || echo '?')"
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

RESTORED_CHECK="$(sqlite3 "${VERIFY}/database.sqlite" 'PRAGMA integrity_check;' 2>/dev/null || echo 'unreadable')"
if [ "$RESTORED_CHECK" != "ok" ]; then
    rm -f "$ARCHIVE"
    fail "integritas arsip hasil tidak ok: ${RESTORED_CHECK}"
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
