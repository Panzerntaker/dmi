#!/usr/bin/env bash
#
# Deploy dharmasagi ke VPS produksi.
#
# Tiga jebakan yang skrip ini tutup, semuanya sudah pernah menggigit:
#
#  1. `rsync -a` menyalin uid/gid numerik dari laptop (hansa = 1000) ke server
#     yang tidak punya uid itu, sehingga berkas menjadi UNKNOWN:UNKNOWN.
#     Akibatnya `bootstrap/cache` tak bisa ditulis, lalu `database/` menjadi
#     readonly — dua kali 500 di produksi. Skrip ini memakai
#     `--no-owner --no-group` dan menormalkan kepemilikan sesudahnya.
#
#  2. Pool FPM menyetel `php_admin_value[opcache.validate_timestamps] = 0`,
#     jadi berkas baru di disk TIDAK dipakai PHP sampai FPM di-reload. Reload
#     bukan opsional; tanpa itu deploy tampak "tidak ngaruh".
#
#  3. Sumber deploy adalah `git archive <ref>`, bukan working tree. Checkout
#     ini dipakai bersama, jadi perubahan yang belum di-commit tidak boleh
#     ikut terbang ke produksi.
#
# Pemakaian:
#   ./deploy/deploy.sh                 # deploy HEAD
#   ./deploy/deploy.sh --check         # bandingkan produksi dengan ref, tanpa menulis
#   ./deploy/deploy.sh --ref <commit>  # deploy commit tertentu
#   ./deploy/deploy.sh --no-prune      # JANGAN hapus berkas yang sudah tidak ada di repo
#   ./deploy/deploy.sh --skip-tests    # lewati gate `php artisan test` (darurat saja)
#
# Prune adalah DEFAULT sejak TODO100 #55: server harus persis sama dengan repo.
# Berkas milik server (.env, storage/, database SQLite + sidecar WAL, symlink
# storage, vendor/) di-exclude dan tidak pernah disentuh --delete.
#
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="${DMI_TARGET:-root@100.79.26.53}"
DEST="${DMI_DEST:-/var/www/dharmasagi}"
FPM_SERVICE="${DMI_FPM:-php8.3-fpm}"
PHP_BIN="${DMI_PHP:-php}"
WEB_USER="${DMI_WEB_USER:-www-data}"
SMOKE_HOST="${DMI_SMOKE_HOST:-127.0.0.1}"
SMOKE_SNI="${DMI_SMOKE_SNI:-100.79.26.53}"

REF="HEAD"
MODE="deploy"
PRUNE=1
RUN_TESTS=1

while [ $# -gt 0 ]; do
    case "$1" in
        --check) MODE="check" ;;
        --prune) PRUNE=1 ;;
        --no-prune) PRUNE=0 ;;
        --skip-tests) RUN_TESTS=0 ;;
        --ref)   shift; REF="${1:?--ref butuh argumen}" ;;
        -h|--help) sed -n '2,30p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "argumen tidak dikenal: $1" >&2; exit 2 ;;
    esac
    shift
done

say()  { printf '\n\033[1m== %s\033[0m\n' "$*"; }
note() { printf '   %s\n' "$*"; }
die()  { printf '\n\033[31mGAGAL:\033[0m %s\n' "$*" >&2; exit 1; }

say "0. Pemeriksaan awal"
command -v rsync >/dev/null || die "rsync tidak terpasang"
command -v ssh   >/dev/null || die "ssh tidak terpasang"
cd "$ROOT"

# Gate pdo_mysql (preflight): bila .env di SERVER memakai MariaDB/MySQL,
# ekstensi wajib ada di PHP server SEBELUM migrate di langkah 4. Baca .env
# server lewat ssh -- .env repo-lokal di-exclude dari rsync dan boleh beda.
REMOTE_DB_CONN="$(ssh "$TARGET" "sed -n 's/^DB_CONNECTION=//p' '$DEST/.env' 2>/dev/null | tail -1 | tr -d ' \t\r\"'" || true)"
REMOTE_DB_NAME="$(ssh "$TARGET" "sed -n 's/^DB_DATABASE=//p' '$DEST/.env' 2>/dev/null | tail -1 | tr -d ' \t\r\"'" || true)"
[ -n "$REMOTE_DB_NAME" ] || REMOTE_DB_NAME="dharmasagi"
if [ "$REMOTE_DB_CONN" = "mariadb" ] || [ "$REMOTE_DB_CONN" = "mysql" ]; then
    if ! ssh "$TARGET" "$PHP_BIN -m 2>/dev/null | grep -qi ^pdo_mysql$"; then
        die "DB_CONNECTION=$REMOTE_DB_CONN di server ($DEST/.env) tetapi ekstensi pdo_mysql tidak ada pada '$PHP_BIN' server — pasang paket php-mysql (mis. php8.3-mysql) lalu ulangi deploy"
    fi
    note "pdo_mysql terdeteksi di server (DB_CONNECTION=$REMOTE_DB_CONN)"
fi

# Preflight intl: opsional untuk lockout (tabel PHP murni selalu jalan),
# tapi tanpa intl, NFKC IdentifierService::isLegacyCertificateId jadi
# no-op — ID legacy fullwidth lolos gerbang. Ingatkan, jangan gagalkan.
if ssh "$TARGET" "$PHP_BIN -m 2>/dev/null | grep -qi ^intl$"; then
    note "intl terdeteksi di server"
else
    note "PERINGATAN: ekstensi intl tidak ada pada '$PHP_BIN' server — lockout tetap jalan (tabel PHP murni), tapi NFKC IdentifierService no-op; pasang php8.3-intl untuk paritas penuh"
fi

# Preflight Node: auth-service (branch better-auth) bagian dari deploy. STB
# tidak punya node dari apt; runtime dipasang manual dari tarball nodejs.org
# arm64 ke /opt/node (lihat BETTER_AUTH_POC.md bagian Live STB).
NODE_VERSION="$(ssh "$TARGET" "/opt/node/bin/node -v 2>/dev/null || true")"
if [ -z "$NODE_VERSION" ]; then
    die "runtime Node tidak ada di /opt/node pada server — pasang tarball nodejs.org arm64 ke /opt/node dulu (BETTER_AUTH_POC.md bagian Live STB)"
fi
note "node auth-service: $NODE_VERSION (/opt/node/bin/node)"

COMMIT="$(git rev-parse --short "$REF")"
COMMIT_LONG="$(git rev-parse "$REF")"
note "sumber : $ROOT"
note "ref    : $REF -> $COMMIT"
note "tujuan : $TARGET:$DEST"

# Working tree kotor bukan alasan untuk berhenti (sumbernya `git archive`,
# bukan working tree), tapi operator harus tahu bahwa ada perubahan yang
# TIDAK akan ikut ter-deploy.
if [ -n "$(git status --porcelain)" ]; then
    note "PERINGATAN: working tree tidak bersih. Perubahan berikut TIDAK ikut deploy:"
    git status --porcelain | sed 's/^/     /'
fi

if ! git diff --quiet "$REF" -- deploy/rsync-exclude.txt 2>/dev/null; then
    note "catatan: deploy/rsync-exclude.txt berbeda dari ref, yang dipakai versi ref"
fi

# Gate tes: kode yang tidak lolos suite tidak boleh naik ke produksi. Dulu
# skrip ini hanya smoke-test dua URL, jadi regresi logika lolos selama halaman
# utama masih 200.
if [ "$RUN_TESTS" -eq 1 ]; then
    say "0b. Gate tes (paratest -p4, exit code langsung)"
    if ! TZ=Asia/Jakarta "$PHP_BIN" vendor/bin/paratest -p4 --no-progress >/tmp/dmi-deploy-tests.log 2>&1; then
        tail -30 /tmp/dmi-deploy-tests.log >&2
        die "suite tes gagal — deploy dibatalkan (log: /tmp/dmi-deploy-tests.log)"
    fi
    note "$(grep -E '^(OK|Tests:|FAILURES|ERRORS)' /tmp/dmi-deploy-tests.log | tail -1 | sed 's/^ *//')"
fi

WORK="$(mktemp -d "${TMPDIR:-/tmp}/dmi-deploy.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
# mktemp membuat 0700. `rsync -p` ikut menerapkan mode direktori sumber ke
# direktori tujuan, jadi tanpa chmod ini /var/www/dharmasagi ikut menjadi 700
# dan www-data kehilangan izin menembusnya -> 500 di seluruh situs.
chmod 755 "$WORK"
git archive "$COMMIT_LONG" | tar -x -C "$WORK"
note "isi    : $(find "$WORK" -type f | wc -l) berkas"

# Berkas yang dimiliki server, bukan repo: .env, unggahan pengguna, cache,
# symlink storage. Dengan --prune pun semuanya harus selamat — termasuk
# (MARIA-P2-6: exclude database.sqlite{,-wal,-shm,-journal} dihapus —
# SQLite sudah dipurge dari STB wave-16; tidak ada berkas yang dilindungi.)
EXCLUDES=(
    --exclude=/storage/
    --exclude=/bootstrap/cache/
    --exclude=/.env
    --exclude=/.env.*
    --exclude=/public/storage
    --exclude=/vendor/
    --exclude=/node_modules/
    --exclude=/tests/
    --exclude=/phpunit.xml
    --exclude=/.phpunit.result.cache
)

RSYNC=(rsync -rlptDc --no-owner --no-group
    --exclude-from="$WORK/deploy/rsync-exclude.txt"
    "${EXCLUDES[@]}")
# Jangan ditulis `[ ... ] && ...`: di bawah `set -e` hasil 1 dari tes itu
# mengakhiri skrip sebelum deploy berjalan.
if [ "$PRUNE" -eq 1 ]; then
    RSYNC+=(--delete)
fi

if [ "$MODE" = "check" ]; then
    say "1. Bandingkan produksi dengan $COMMIT (tanpa menulis)"
    RSYNC+=(--dry-run --itemize-changes)
    "${RSYNC[@]}" "$WORK/" "$TARGET:$DEST/"
    say "Selesai — tidak ada perubahan ditulis."
    exit 0
fi

say "0c. Pre-check migrasi + maintenance mode SEBELUM rsync (W38 N-02)"
# Rsync live non-atomik: tanpa down lebih dulu, pengunjung bisa menerima
# campuran kode lama/baru (atau 500 di tengah) selama transfer. Bila ADA
# migrasi yang belum jalan, situs dimatikan (down) SEBELUM berkas pertama
# ditulis; trap recover_app yang sama menjaga pemulihan di titik mana pun.
# Diagnosis pending TIDAK memakai `migrate:status` kode lama di server —
# migrasi baru dari commit ini belum ada di server sehingga tak terlihat.
# Bandingkan berkas migrasi repo (WORK) dengan tabel `migrations` server.
PENDING=0
REPO_MIGRATIONS="$(find "$WORK/database/migrations" -maxdepth 1 -name '*.php' -printf '%f\n' | sed 's/\.php$//' | sort)"
SERVER_MIGRATIONS="$(ssh "$TARGET" "mysql -N -B '$REMOTE_DB_NAME' -e 'SELECT migration FROM migrations' 2>/dev/null | sort" || true)"
if [ -z "$SERVER_MIGRATIONS" ]; then
    die "tidak bisa membaca tabel migrations di server — deploy dibatalkan sebelum menulis apa pun"
fi
MISSING_MIGRATIONS="$(comm -23 <(printf '%s\n' "$REPO_MIGRATIONS") <(printf '%s\n' "$SERVER_MIGRATIONS"))"
if [ -n "$MISSING_MIGRATIONS" ]; then
    PENDING=1
    note "migrasi baru terdeteksi: $(printf '%s' "$MISSING_MIGRATIONS" | tr '\n' ' ')"
fi

# Flag + trap dipasang sejak dini (sebelum down/rsync) dengan semantik sama
# persis seperti sebelumnya: trap hanya menyalakan aplikasi bila MIGRATE_OK=1.
DOWN_ATTEMPTED=0
WORKERS_STOPPED=0
MIGRATE_OK=0
recover_app() {
    local rc=$?
    rm -rf "$WORK"
    if [ "$DOWN_ATTEMPTED" = "1" ] && [ "$MIGRATE_OK" = "1" ]; then
        note "trap: mengembalikan aplikasi (artisan up + reload $FPM_SERVICE)"
        ssh "$TARGET" "cd '$DEST' && sudo -u '$WEB_USER' $PHP_BIN artisan up >/dev/null 2>&1 || true; systemctl reload '$FPM_SERVICE' >/dev/null 2>&1 || true" || true
        DOWN_ATTEMPTED=0
        if [ "$WORKERS_STOPPED" = "1" ]; then
            note "trap: menyalakan ulang worker/scheduler"
            ssh "$TARGET" "systemctl start dmi-queue-worker dmi-scheduler.timer >/dev/null 2>&1 || true" || true
            WORKERS_STOPPED=0
        fi
    elif [ "$DOWN_ATTEMPTED" = "1" ]; then
        note "trap: migrasi BELUM selesai — aplikasi DIBIARKAN dalam maintenance mode"
        note "      skema mungkin setengah jalan. Pulihkan:"
        note "      ssh $TARGET \"cd $DEST && sudo -u '$WEB_USER' $PHP_BIN artisan migrate --force && sudo -u '$WEB_USER' $PHP_BIN artisan up\""
        note "      atau restore arsip dmi-backup terakhir (deploy/BACKUP-RESTORE.md)."
        if [ "$WORKERS_STOPPED" = "1" ]; then
            note "      worker/scheduler tetap berhenti — nyalakan lagi setelah pemulihan:"
            note "      ssh $TARGET \"systemctl start dmi-queue-worker dmi-scheduler.timer\""
        fi
    elif [ "$WORKERS_STOPPED" = "1" ]; then
        note "trap: worker/scheduler masih berhenti — menyalakan ulang"
        ssh "$TARGET" "systemctl start dmi-queue-worker dmi-scheduler.timer >/dev/null 2>&1 || true" || true
        WORKERS_STOPPED=0
    fi
    exit "$rc"
}
trap recover_app EXIT

if [ "$PENDING" = "1" ]; then
    note "ada migrasi pending -> backup penuh + maintenance mode SEBELUM rsync"
    ssh "$TARGET" "/usr/local/bin/dmi-backup.sh" || die "backup pra-migrasi gagal — deploy dibatalkan sebelum menulis berkas"
    DOWN_ATTEMPTED=1
    WORKERS_STOPPED=1
    ssh "$TARGET" "systemctl stop dmi-queue-worker >/dev/null 2>&1 || true; systemctl stop dmi-scheduler.timer >/dev/null 2>&1 || true" || true
    if ! ssh "$TARGET" "cd '$DEST' && sudo -u '$WEB_USER' $PHP_BIN artisan down --retry=60"; then
        if ssh "$TARGET" "test -f '$DEST/storage/framework/down'"; then
            die "artisan down gagal setelah penanda maintenance tertulis — deploy dihentikan, situs dibiarkan down (lihat instruksi trap)"
        fi
        DOWN_ATTEMPTED=0
        ssh "$TARGET" "systemctl start dmi-queue-worker dmi-scheduler.timer >/dev/null 2>&1 || true" || true
        WORKERS_STOPPED=0
        die "artisan down gagal — deploy dibatalkan sebelum menyentuh berkas"
    fi
    note "situs dalam maintenance mode — rsync aman dari campuran kode"
else
    note "tidak ada migrasi pending; rsync berjalan tanpa down (campuran kode sesaat tetap mungkin, tanpa perubahan skema)"
fi

say "1. Sinkronisasi berkas (--no-owner --no-group)"
note "prune: $([ "$PRUNE" -eq 1 ] && echo ya || echo tidak)"
"${RSYNC[@]}" "$WORK/" "$TARGET:$DEST/"

say "2. Normalisasi kepemilikan"
# Direktori yang ditulis FPM: cache, log, sesi, unggahan. (MARIA-P2-6:
# `database/` dulu wajib www-data untuk SQLite; produksi MariaDB, direktori
# itu HANYA kode migrasi — jangan beri proses web hak tulis di sana.)
ssh "$TARGET" "set -e
    cd '$DEST'
    # Kode milik root (bukan uid 1000 yang tidak ada di server), 755 supaya
    # www-data bisa menembus direktori. Yang ditulis FPM diurus di bawah.
    chown -R root:root '$DEST'
    chmod 755 '$DEST'
    mkdir -p storage/app/public/partners bootstrap/cache storage/better-auth
    # .env dibaca FPM, bukan ditulis: root pemiliknya, grup www-data yang baca.
    # Tanpa ini chown -R root:root di atas membuat 500 No application
    # encryption key has been specified di seluruh halaman HTML.
    if [ -f .env ]; then chown root:'$WEB_USER' .env; chmod 640 .env; fi
    # .env auth-service dibaca proses Node (www-data), bukan root/FPM.
    if [ -f auth-service/.env ]; then chown '$WEB_USER':'$WEB_USER' auth-service/.env; chmod 600 auth-service/.env; fi
    if [ ! -e public/storage ]; then $PHP_BIN artisan storage:link >/dev/null; fi
    chown -R '$WEB_USER':'$WEB_USER' storage bootstrap/cache
    find storage bootstrap/cache -type d -exec chmod 775 {} +
    find storage bootstrap/cache -type f -exec chmod 664 {} +
    chmod 700 storage/better-auth
"
note "storage, bootstrap/cache -> $WEB_USER:$WEB_USER 775/664 (database TIDAK disentuh, MARIA-P2-6)"

# Repo tidak pernah mengirim tests/ maupun phpunit.xml (keduanya di-exclude),
# jadi yang ada di server adalah sisa deploy lama. Artefak basi itu menyesatkan:
# siapa pun yang menjalankan suite DI SERVER melihat puluhan kegagalan yang
# tidak ada di repo. Hapus, lalu laporkan jumlahnya.
STALE="$(ssh "$TARGET" "cd '$DEST' && n=0; for p in tests phpunit.xml .phpunit.result.cache; do if [ -e \"\$p\" ]; then rm -rf \"\$p\"; n=\$((n+1)); fi; done; echo \$n")"
if [ "$STALE" != "0" ]; then
    note "artefak tes basi di server dihapus: $STALE entri (tests/, phpunit.xml, .phpunit.result.cache)"
fi

# Dependensi: /vendor/ di-exclude dari rsync, jadi bump composer.lock TIDAK
# pernah sampai ke server. Dulu tidak ada langkah ini sama sekali dan smoke
# test tetap 200 walau kode memanggil library yang belum terpasang. Sekarang:
# - lock berubah sejak deploy terakhir -> composer install (wajib);
# - vendor hilang padahal kode ada -> gagal keras, jangan sajikan situs rusak.
say "3. Sinkronisasi dependensi (composer)"
# Hash lock dari TREE commit yang di-deploy (bukan working tree kotor, TODO100 #54/84-05)
LOCK_HASH="$(git show "$COMMIT_LONG:composer.lock" 2>/dev/null | sha1sum | cut -d' ' -f1)"
REMOTE_LOCK="$(ssh "$TARGET" "test -f '$DEST/storage/app/deployed-composer-lock' && cat '$DEST/storage/app/deployed-composer-lock' || echo belum-pernah")"
REMOTE_VENDOR="$(ssh "$TARGET" "test -d '$DEST/vendor/laravel' && echo ada || echo hilang")"

if [ "$REMOTE_VENDOR" = "hilang" ]; then
    die "vendor/ tidak ada di server. Jalankan composer install manual lebih dulu, jangan deploy di atas instalasi rusak."
fi

if [ "$LOCK_HASH" != "$REMOTE_LOCK" ]; then
    note "composer.lock berubah (lokal $LOCK_HASH, server $REMOTE_LOCK) -> composer install"
    ssh "$TARGET" "set -e
        cd '$DEST'
        COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
    "
    ssh "$TARGET" "printf '%s' '$LOCK_HASH' > '$DEST/storage/app/deployed-composer-lock'"
    note "composer install selesai"
else
    note "composer.lock tidak berubah; composer install dilewati"
fi


# auth-service (Node/TS): auth-service/node_modules di-exclude dari rsync,
# jadi bump package-lock.json harus memicu npm ci — pola sama dengan
# composer.lock di atas. Runtime Node ada di /opt/node (preflight step 0).
say "3a. Sinkronisasi dependensi auth-service (npm)"
NPM_LOCK_HASH="$(git show "$COMMIT_LONG:auth-service/package-lock.json" 2>/dev/null | sha1sum | cut -d' ' -f1)"
REMOTE_NPM_LOCK="$(ssh "$TARGET" "test -f '$DEST/storage/app/deployed-auth-npm-lock' && cat '$DEST/storage/app/deployed-auth-npm-lock' || echo belum-pernah")"
if [ "$NPM_LOCK_HASH" != "$REMOTE_NPM_LOCK" ]; then
    note "auth-service/package-lock.json berubah (lokal ${NPM_LOCK_HASH:0:12}, server ${REMOTE_NPM_LOCK:0:12}) -> npm ci"
    ssh "$TARGET" "set -e
        cd '$DEST/auth-service'
        PATH=/opt/node/bin:\$PATH npm ci --no-audit --no-fund
    "
    ssh "$TARGET" "printf '%s' '$NPM_LOCK_HASH' > '$DEST/storage/app/deployed-auth-npm-lock'"
    note "npm ci selesai"
else
    note "auth-service/package-lock.json tidak berubah; npm ci dilewati"
fi

# Wave-22 HUNT-SEC-W21-CNF-DEPLOY-GAP: cnf MariaDB wajib terpasang dari repo,
# bukan pin manual. sha256 sama -> tidak ada tulis/restart. Berubah -> tulis ke
# berkas sementara, validasi config, baru pasang + restart + verifikasi variabel.
say "3b. Sinkronisasi cnf MariaDB (hanya bila berubah)"
CNF_STATE="$(ssh "$TARGET" "printf '%s %s\n' \"\$(sha256sum /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf 2>/dev/null | cut -d' ' -f1)\" \"\$(test -f /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf && echo ada || echo hilang)\"")"
REMOTE_CNF_HASH="$(printf '%s' "$CNF_STATE" | cut -d' ' -f1)"
LOCAL_CNF_SHA="$(sha256sum "$WORK/deploy/mariadb-stb.cnf" | cut -d' ' -f1)"
if [ "$REMOTE_CNF_HASH" = "$LOCAL_CNF_SHA" ]; then
    note "99-dmi-stb.cnf sudah sama dengan repo ($LOCAL_CNF_SHA) — tanpa tulis/restart"
else
    note "99-dmi-stb.cnf berbeda/hilang (server ${REMOTE_CNF_HASH:-hilang}, repo $LOCAL_CNF_SHA) -> sinkronkan"
    scp -q "$WORK/deploy/mariadb-stb.cnf" "$TARGET:/tmp/99-dmi-stb.cnf.new"
    # W38 N-01: `mariadbd --validate-config` TIDAK bisa jadi gate di server
    # hidup (mencoba start penuh, menunggu lock aria 30 dtk, selalu gagal —
    # terverifikasi di STB). Jaring nyatanya = simpan cnf lama, pasang kandidat,
    # restart, verifikasi variabel; gagal -> rollback cnf lama + restart lagi.
    ssh "$TARGET" "test -f /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf && cp /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf /tmp/99-dmi-stb.cnf.bak || true"
    ssh "$TARGET" "set -e
        install -m 644 /tmp/99-dmi-stb.cnf.new /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf
        rm -f /tmp/99-dmi-stb.cnf.new
        systemctl restart mariadb
        for i in 1 2 3 4 5 6 7 8 9 10; do systemctl is-active --quiet mariadb && break; sleep 1; done
        systemctl is-active mariadb
        mariadb -N -B -e \"SELECT CONCAT(@@global.time_zone,'|',@@global.innodb_lock_wait_timeout,'|',@@global.max_connections)\" 2>/dev/null || printf 'gagal-query\n'
    " | tee /tmp/dmi-cnf-verify.txt || true
    if ! grep -qx '+00:00|20|40' /tmp/dmi-cnf-verify.txt; then
        note "verifikasi cnf kandidat gagal ($(cat /tmp/dmi-cnf-verify.txt)) -> rollback cnf lama"
        ssh "$TARGET" "if [ -f /tmp/99-dmi-stb.cnf.bak ]; then install -m 644 /tmp/99-dmi-stb.cnf.bak /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf; systemctl restart mariadb; fi; rm -f /tmp/99-dmi-stb.cnf.bak" || true
        die "verifikasi cnf pasca-restart gagal — cnf lama dipulihkan, deploy dibatalkan sebelum migrasi"
    fi
    ssh "$TARGET" "rm -f /tmp/99-dmi-stb.cnf.bak"
    note "cnf terpasang + mariadb restart; variabel terverifikasi +00:00|20|40"
fi


# W38 N-03: unit systemd + skrip backup + pool FPM wajib dari repo (sebelumnya
# hanya dipasang manual sekali — drift antara deploy/ dan server tak terlihat).
# Pola sama dengan cnf: hash sama -> tanpa tulis; berubah -> install +
# daemon-reload + restart unit terkait (pool berubah -> reload FPM agar
# opcache.validate_timestamps=0 memuat pool baru).
say "3c. Sinkronisasi unit systemd & pool FPM (hanya bila berubah)"
sync_unit() {
    local src="$1" dest="$2" mode="$3" restart_arg="$4"
    local rh lh
    rh="$(ssh "$TARGET" "test -f '$dest' && sha256sum '$dest' | cut -d' ' -f1 || echo hilang")"
    lh="$(sha256sum "$WORK/$src" | cut -d' ' -f1)"
    if [ "$rh" = "$lh" ]; then
        note "$(basename "$dest") sudah sama dengan repo — tanpa tulis"
        return 0
    fi
    note "$(basename "$dest") berbeda/hilang (server ${rh:0:12}, repo ${lh:0:12}) -> pasang"
    scp -q "$WORK/$src" "$TARGET:/tmp/dmi-unit.new"
    ssh "$TARGET" "set -e; install -m $mode /tmp/dmi-unit.new '$dest'; rm -f /tmp/dmi-unit.new"
    UNIT_CHANGED=1
    if [ -n "$restart_arg" ]; then
        UNITS_TO_RESTART="$UNITS_TO_RESTART $restart_arg"
    fi
}
UNIT_CHANGED=0
UNITS_TO_RESTART=""
sync_unit deploy/dmi-queue-worker.service /etc/systemd/system/dmi-queue-worker.service 644 dmi-queue-worker.service
sync_unit deploy/dmi-scheduler.service /etc/systemd/system/dmi-scheduler.service 644 ""
sync_unit deploy/dmi-scheduler.timer /etc/systemd/system/dmi-scheduler.timer 644 dmi-scheduler.timer
sync_unit deploy/dmi-tunnel.service /etc/systemd/system/dmi-tunnel.service 644 dmi-tunnel.service
sync_unit deploy/dmi-backup.service /etc/systemd/system/dmi-backup.service 644 ""
sync_unit deploy/dmi-backup.timer /etc/systemd/system/dmi-backup.timer 644 dmi-backup.timer
sync_unit deploy/dmi-backup.sh /usr/local/bin/dmi-backup.sh 750 ""
sync_unit deploy/dmi-auth.service /etc/systemd/system/dmi-auth.service 644 ""
sync_unit deploy/php-fpm-dmi.conf /etc/php/8.3/fpm/pool.d/dmi.conf 644 ""
if [ "$UNIT_CHANGED" = "1" ]; then
    ssh "$TARGET" "set -e; systemctl daemon-reload"
    note "systemctl daemon-reload"
fi
# Restart unit yang berubah DITUNDA ke langkah 5 (sesudah up+start worker):
# pada jalur pending, worker sudah distop di 0c — restart di sini akan
# menghidupkannya kembali sebelum migrasi selesai (W38 N-02 urutan).


say "4. Migrasi & bangun cache Laravel (MARIA-P1-3: backup+maintenance bila ada pending)"
# Pending/backup/down sudah ditangani di langkah 0c SEBELUM rsync (W38 N-02);
# di sini hanya migrasi + pembangunan cache. Flag/trap yang sama berlaku.
ssh "$TARGET" "set -e
    cd '$DEST'
    sudo -u '$WEB_USER' $PHP_BIN artisan migrate --force
    # Clear lalu BANGUN ULANG. Dulu hanya optimize:clear, sehingga config /
    # route / view cache tidak pernah ada di produksi: setiap request membaca
    # ulang seluruh config/*.php dan me-render ulang view terkompilasi dari nol.
    # Di VPS 1,8 GB dengan 24 worker itu biaya tetap yang tidak perlu.
    sudo -u '$WEB_USER' $PHP_BIN artisan optimize:clear
    sudo -u '$WEB_USER' $PHP_BIN artisan config:cache
    sudo -u '$WEB_USER' $PHP_BIN artisan route:cache
    sudo -u '$WEB_USER' $PHP_BIN artisan view:cache
    sudo -u '$WEB_USER' $PHP_BIN artisan event:cache
    # Skema better-auth (MariaDB dharmasagi_auth) ikut dimigrasi tiap deploy;
    # migrate.ts exit 1 bila ada perubahan tak aman/masalah skema.
    if [ -f auth-service/.env ] && [ -d auth-service/node_modules ]; then
        (cd auth-service && sudo -u '$WEB_USER' /opt/node/bin/node --import tsx src/migrate.ts)
    fi
"
# Skema final + seluruh cache terbangun: mulai titik ini aman menyalakan
# aplikasi lagi walau langkah setelahnya gagal.
MIGRATE_OK=1
note "config/route/view/event cache dibangun ulang"

say "5. Reload $FPM_SERVICE (opcache.validate_timestamps=0)"
ssh "$TARGET" "systemctl reload '$FPM_SERVICE' && systemctl is-active '$FPM_SERVICE'"

if [ "$DOWN_ATTEMPTED" = "1" ]; then
    ssh "$TARGET" "cd '$DEST' && sudo -u '$WEB_USER' $PHP_BIN artisan up"
    DOWN_ATTEMPTED=0
fi

if [ "$WORKERS_STOPPED" = "1" ]; then
    note "menyalakan ulang worker/scheduler"
    ssh "$TARGET" "systemctl start dmi-queue-worker dmi-scheduler.timer"
    WORKERS_STOPPED=0
fi

# W38 N-03: restart unit yang berubah (ditunda dari 3c, lihat catatan di sana).
if [ -n "$UNITS_TO_RESTART" ]; then
    # shellcheck disable=SC2086 — daftar unit dibangun skrip ini sendiri.
    ssh "$TARGET" "set -e; systemctl restart $UNITS_TO_RESTART"
    note "unit di-restart:$UNITS_TO_RESTART"
fi

# auth-service Node memuat modul sekali di memori (berbeda dari PHP: reload
# FPM cukup). Jadi KODE BARU hanya berlaku bila proses Node di-restart — tiap
# deploy, bukan hanya saat unit berubah. Tunggu /health 200 sebelum lanjut.
say "5b. Restart auth-service (dmi-auth.service)"
ssh "$TARGET" bash -s <<'REMOTE'
set -e
systemctl enable dmi-auth.service >/dev/null 2>&1 || true
systemctl restart dmi-auth.service
code="000"
for i in $(seq 1 30); do
    code="$(curl -s --max-time 2 -o /dev/null -w '%{http_code}' http://127.0.0.1:3011/health || true)"
    [ "$code" = "200" ] && break
    sleep 1
done
if [ "$code" != "200" ]; then
    echo "auth-service /health mengembalikan $code setelah 30 dtk" >&2
    journalctl -u dmi-auth.service -n 30 --no-pager >&2 || true
    exit 1
fi
systemctl is-active dmi-auth.service
REMOTE
note "dmi-auth.service aktif dan /health 200"

# Window HUNT-BACKEND-W21-04 sudah lewat (worker hidup lagi di atas) — matikan
# trap recovery supaya EXIT normal sesudahnya tidak menyentuh apa pun.
# Cleanup $WORK ada di akhir skrip: step 6-7 masih membaca berkas dari $WORK.
# W34-BE-03: pasang ulang trap cleanup pertama (bukan hapus trap) supaya
# kegagalan sesudah titik ini (smoke die, set -e step 7) tetap membersihkan.
trap 'rm -rf "$WORK"' EXIT


say "6. Smoke test"
# W38 N-04: timeout eksplisit (--max-time) agar curl macet tidak menggantung
# deploy; tambah /up dan is-active keenam service — commit deployed hanya
# ditulis bila SEMUA hijau.
STATUS="$(ssh "$TARGET" "curl -s --max-time 15 -o /dev/null -w '%{http_code}' -H 'Host: $SMOKE_SNI' http://$SMOKE_HOST/")"
API="$(ssh "$TARGET" "curl -s --max-time 15 -o /dev/null -w '%{http_code}' -H 'Accept: application/json' http://$SMOKE_HOST/api/programs")"
UPCODE="$(ssh "$TARGET" "curl -s --max-time 15 -o /dev/null -w '%{http_code}' -H 'Host: $SMOKE_SNI' http://$SMOKE_HOST/up")"
AUTHPING="$(ssh "$TARGET" "curl -s --max-time 15 -o /dev/null -w '%{http_code}' -H 'Host: $SMOKE_SNI' http://$SMOKE_HOST/api/better-auth/ping")"
AUTHHEALTH="$(ssh "$TARGET" "curl -s --max-time 15 -o /dev/null -w '%{http_code}' http://127.0.0.1:3011/health")"
AUTH_ROUTES_FLAG="$(ssh "$TARGET" "sed -n 's/^BETTER_AUTH_ROUTES_ENABLED=//p' '$DEST/.env' 2>/dev/null | tail -1 | tr -d ' \t\r\"'" || true)"
AUTH_ROUTES_FLAG="$(printf '%s' "$AUTH_ROUTES_FLAG" | tr '[:upper:]' '[:lower:]')"
case "$AUTH_ROUTES_FLAG" in
    true|1|yes|on) AUTH_ROUTES_EXPECTED="200" ;;
    *) AUTH_ROUTES_EXPECTED="404" ;;
esac
note "GET /                  -> $STATUS"
note "GET /api/programs      -> $API"
note "GET /up                -> $UPCODE"
note "GET /api/better-auth/ping -> $AUTHPING (flag=${AUTH_ROUTES_FLAG:-<unset>}, diharapkan $AUTH_ROUTES_EXPECTED)"
note "GET :3011/health       -> $AUTHHEALTH"
[ "$STATUS" = "200" ] || die "halaman utama mengembalikan $STATUS"
[ "$API" = "200" ]    || die "/api/programs mengembalikan $API"
[ "$UPCODE" = "200" ] || die "/up mengembalikan $UPCODE"
[ "$AUTHPING" = "$AUTH_ROUTES_EXPECTED" ] || die "/api/better-auth/ping mengembalikan $AUTHPING (diharapkan $AUTH_ROUTES_EXPECTED; BETTER_AUTH_ROUTES_ENABLED=${AUTH_ROUTES_FLAG:-<unset>})"
[ "$AUTHHEALTH" = "200" ] || die "auth-service /health mengembalikan $AUTHHEALTH"
for svc in php8.3-fpm nginx mariadb dmi-tunnel dmi-queue-worker dmi-scheduler.timer dmi-auth; do
    state="$(ssh "$TARGET" "systemctl is-active '$svc' 2>/dev/null || echo tidak-aktif")"
    note "service $svc -> $state"
    [ "$state" = "active" ] || die "service $svc tidak active ($state)"
done

ssh "$TARGET" "printf '%s %s\n' '$COMMIT' \"\$(date -u +%Y-%m-%dT%H:%M:%SZ)\" > '$DEST/storage/app/deployed-commit'"

say "7. Cek nginx (baca-saja, TODO100 #57)"
# sites-enabled WAJIB symlink ke sites-available: berkas biasa membuat edit di
# sites-available tidak berpengaruh (pernah terjadi). Cek ini tidak menulis apa
# pun — perbedaan hash hanya diperingatkan, perbaikan tetap manual sadar.
LOCAL_NGINX_HASH="$(sha256sum "$WORK/deploy/nginx.conf" | cut -d' ' -f1)"
NGINX_STATE="$(ssh "$TARGET" bash -s -- "$LOCAL_NGINX_HASH" <<'REMOTE'
set +e
if [ -L /etc/nginx/sites-enabled/dharmasagi ]; then link=symlink; elif [ -e /etc/nginx/sites-enabled/dharmasagi ]; then link=berkas-biasa; else link=hilang; fi
remote_hash="$(sha256sum /etc/nginx/sites-available/dharmasagi 2>/dev/null | cut -d' ' -f1)"
if [ -z "$remote_hash" ]; then sama=tak-ada; elif [ "$remote_hash" = "$1" ]; then sama=ya; else sama=tidak; fi
printf '%s %s\n' "$link" "$sama"
REMOTE
)"
note "sites-enabled/dharmasagi: $NGINX_STATE (symlink + ya = sehat)"
case "$NGINX_STATE" in
    "symlink ya") ;;
    *) note "PERINGATAN: nginx server menyimpang dari repo — periksa manual (DEPLOY.md §7), deploy tidak diubah." ;;
esac

say "Selesai — $COMMIT terpasang di $TARGET:$DEST"

# W33-BE-07: bersihkan $WORK di jalur sukses (trap EXIT pertama sudah
# tertimpa trap recover_app; jalur gagal dibersihkan recover_app).
rm -rf "$WORK"
