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
    mkdir -p storage/app/public/partners bootstrap/cache
    # .env dibaca FPM, bukan ditulis: root pemiliknya, grup www-data yang baca.
    # Tanpa ini chown -R root:root di atas membuat 500 No application
    # encryption key has been specified di seluruh halaman HTML.
    if [ -f .env ]; then chown root:'$WEB_USER' .env; chmod 640 .env; fi
    if [ ! -e public/storage ]; then $PHP_BIN artisan storage:link >/dev/null; fi
    chown -R '$WEB_USER':'$WEB_USER' storage bootstrap/cache
    find storage bootstrap/cache -type d -exec chmod 775 {} +
    find storage bootstrap/cache -type f -exec chmod 664 {} +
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
    ssh "$TARGET" "set -e
        install -m 644 /tmp/99-dmi-stb.cnf.new /etc/mysql/mariadb.conf.d/99-dmi-stb.cnf
        rm -f /tmp/99-dmi-stb.cnf.new
        mariadbd --validate-config
        systemctl restart mariadb
        for i in 1 2 3 4 5 6 7 8 9 10; do systemctl is-active --quiet mariadb && break; sleep 1; done
        systemctl is-active mariadb
        mariadb -N -B -e \"SELECT CONCAT(@@global.time_zone,'|',@@global.innodb_lock_wait_timeout,'|',@@global.max_connections)\"
    " | tee /tmp/dmi-cnf-verify.txt
    grep -qx '+00:00|20|40' /tmp/dmi-cnf-verify.txt || die "verifikasi cnf pasca-restart gagal: $(cat /tmp/dmi-cnf-verify.txt)"
    note "cnf terpasang + mariadb restart; variabel terverifikasi +00:00|20|40"
fi


say "4. Migrasi & bangun cache Laravel (MARIA-P1-3: backup+maintenance bila ada pending)"
# Cek pending migration SEBELUM migrate di server tujuan. Bila tidak ada
# pending, jalur lama dipertahankan — deploy kode saja tidak boleh
# mengunci situs. Bila ADA pending, DDL MariaDB autocommit: wajib backup
# penuh + artisan down dulu. Trap EXIT mengembalikan aplikasi (`up` +
# reload FPM) HANYA bila migrasi + cache sudah selesai; kalau tidak, situs
# dibiarkan down supaya opcache (validate_timestamps=0) tidak menyajikan
# kode baru di atas skema setengah jalan.
# W20-P2-PENDING-GREP-DETECTION: `--pending=1` keluar 1 bila ADA pending
# (StatusCommand.php:87 `return $this->option('pending')`). Opsi ini
# VALUE_OPTIONAL, jadi `--pending` TANPA nilai = null -> exit 0 (tidak
# berguna; diverifikasi lewat ArgvInput). Kegagalan lain = berhenti, jangan
# pernah dianggap "tidak ada pending".
if ssh "$TARGET" "cd '$DEST' && sudo -u '$WEB_USER' $PHP_BIN artisan migrate:status --pending=1 >/dev/null 2>&1"; then
    PENDING=0
else
    RC_PENDING=$?
    if [ "$RC_PENDING" -eq 1 ]; then
        PENDING=1
    else
        die "migrate:status gagal (exit $RC_PENDING) — deploy dihentikan sebelum menyentuh skema"
    fi
fi

# W20-P2-DEPLOY-TRAP-ORDER: flag dinyalakan SEBELUM `artisan down`, supaya
# ssh yang putus setelah berkas maintenance tertulis tidak meninggalkan situs
# dalam mode maintenance tanpa jejak.
DOWN_ATTEMPTED=0
# HUNT-BACKEND-05: flag stop worker/scheduler dinyalakan SEBELUM stop, sama
# seperti DOWN_ATTEMPTED, supaya trap selalu bisa menyalakan ulang keduanya.
WORKERS_STOPPED=0
# W20-P2-DEPLOY-TRAP-UPS-HALF-MIGRATED: pisahkan "migrasi belum selesai" dari
# "migrasi selesai, langkah berikutnya gagal". Trap hanya menyalakan aplikasi
# kalau skema sudah final — DDL MariaDB autocommit bisa berhenti di tengah.
MIGRATE_OK=0
recover_app() {
    local rc=$?
    # W33-BE-07: trap EXIT pertama (rm $WORK) tertimpa trap ini — bersihkan
    # di sini juga supaya direktori kerja deploy tidak tertinggal di /tmp.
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
    note "ada pending migration -> backup penuh + maintenance mode"
    ssh "$TARGET" "/usr/local/bin/dmi-backup.sh" || die "backup pra-migrasi gagal — deploy dibatalkan sebelum migrate"
    DOWN_ATTEMPTED=1
    # HUNT-BACKEND-05: hentikan PENULIS latar sebelum down+migrate. Worker
    # memakai config baru (sesi +00:00) setelah rsync, jadi baris yang
    # ditulisnya sudah-UTC; UPDATE backfill tidak membedakannya dari baris
    # lama T-7j. Timer dicegah memicu scheduler baru; service (oneshot)
    # yang sedang jalan dibiarkan selesai sendiri.
    WORKERS_STOPPED=1
    ssh "$TARGET" "systemctl stop dmi-queue-worker >/dev/null 2>&1 || true; systemctl stop dmi-scheduler.timer >/dev/null 2>&1 || true" || true
    if ! ssh "$TARGET" "cd '$DEST' && sudo -u '$WEB_USER' $PHP_BIN artisan down --retry=60"; then
        # Bedakan dua kasus: 'down' gagal sebelum menulis penanda (situs masih
        # hidup, aman) vs ssh putus setelah penanda tertulis (situs bisa saja
        # sudah maintenance). Hanya yang kedua diserahkan ke trap.
        if ssh "$TARGET" "test -f '$DEST/storage/framework/down'"; then
            die "artisan down gagal setelah penanda maintenance tertulis — deploy dihentikan, situs dibiarkan down (lihat instruksi trap)"
        fi
        DOWN_ATTEMPTED=0
        if [ "$WORKERS_STOPPED" = "1" ]; then
            ssh "$TARGET" "systemctl start dmi-queue-worker dmi-scheduler.timer >/dev/null 2>&1 || true" || true
            WORKERS_STOPPED=0
        fi
        die "artisan down gagal — deploy dibatalkan sebelum menyentuh skema"
    fi
else
    note "tidak ada pending migration; migrate --force tetap dijalankan (no-op aman) tanpa down"
fi
ssh "$TARGET" "set -e
    cd '$DEST'
    sudo -u '$WEB_USER' $PHP_BIN artisan migrate --force
    # Clear lalu BANGUN ULANG. Dulu hanya `optimize:clear`, sehingga config /
    # route / view cache tidak pernah ada di produksi: setiap request membaca
    # ulang seluruh config/*.php dan me-render ulang view terkompilasi dari nol.
    # Di VPS 1,8 GB dengan 24 worker itu biaya tetap yang tidak perlu.
    sudo -u '$WEB_USER' $PHP_BIN artisan optimize:clear
    sudo -u '$WEB_USER' $PHP_BIN artisan config:cache
    sudo -u '$WEB_USER' $PHP_BIN artisan route:cache
    sudo -u '$WEB_USER' $PHP_BIN artisan view:cache
    sudo -u '$WEB_USER' $PHP_BIN artisan event:cache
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

# Window HUNT-BACKEND-W21-04 sudah lewat (worker hidup lagi di atas) — matikan
# trap recovery supaya EXIT normal sesudahnya tidak menyentuh apa pun.
# Cleanup $WORK ada di akhir skrip: step 6-7 masih membaca berkas dari $WORK.
# W34-BE-03: pasang ulang trap cleanup pertama (bukan hapus trap) supaya
# kegagalan sesudah titik ini (smoke die, set -e step 7) tetap membersihkan.
trap 'rm -rf "$WORK"' EXIT


say "6. Smoke test"
STATUS="$(ssh "$TARGET" "curl -s -o /dev/null -w '%{http_code}' -H 'Host: $SMOKE_SNI' http://$SMOKE_HOST/")"
API="$(ssh "$TARGET" "curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' http://$SMOKE_HOST/api/programs")"
note "GET /             -> $STATUS"
note "GET /api/programs -> $API"
[ "$STATUS" = "200" ] || die "halaman utama mengembalikan $STATUS"
[ "$API" = "200" ]    || die "/api/programs mengembalikan $API"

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
