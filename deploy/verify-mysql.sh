#!/usr/bin/env bash
#
# verify-mysql.sh — buktikan kode benar-benar jalan di MySQL/MariaDB.
#
# Menjalankan migrasi + seeder + SELURUH test suite terhadap dua mesin
# sungguhan di Docker, tanpa menyentuh .env atau database lokal Anda:
#   1. MySQL 8.0   (mode ketat: ONLY_FULL_GROUP_BY + STRICT_TRANS_TABLES)
#   2. MariaDB 10.11 (versi yang akan dipasang di STB; override via
#      VERIFY_MARIADB_IMAGE=mariadb:10.6)
#
# Pemakaian:
#   ./deploy/verify-mysql.sh              # kedua mesin
#   ./deploy/verify-mysql.sh mysql        # MySQL 8 saja
#   ./deploy/verify-mysql.sh mariadb      # MariaDB saja
#
# Prasyarat: docker berjalan. Skrip tidak butuh sudo.
#
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_DIR"

WHICH="${1:-both}"
DB_NAME="dharmasagi_verify"
DB_USER="dharmasagi"
DB_PASS="verifypw"
BASE_PORT="${VERIFY_BASE_PORT:-3410}"

PREFIX="dmi-verify-$$"
CONTAINERS=()

cleanup() {
    for c in "${CONTAINERS[@]:-}"; do
        [ -n "$c" ] && docker rm -f "$c" >/dev/null 2>&1 || true
    done
}
trap cleanup EXIT

command -v docker >/dev/null || { echo "ERROR: docker tidak ditemukan."; exit 1; }
docker info >/dev/null 2>&1 || { echo "ERROR: daemon docker tidak berjalan."; exit 1; }

wait_ready() {
    local container="$1" client="$2" tries=60
    for _ in $(seq 1 "$tries"); do
        if docker exec "$container" "$client" -u"$DB_USER" -p"$DB_PASS" -e "SELECT 1" >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    return 1
}

run_engine() {
    local label="$1" image="$2" port="$3" client="$4"
    local container="${PREFIX}-${label}"

    echo
    echo "=================================================================="
    echo " $label  ($image, port $port)"
    echo "=================================================================="

    CONTAINERS+=("$container")

    local env_flags=(-e "MARIADB_ROOT_PASSWORD=rootpw" -e "MYSQL_ROOT_PASSWORD=rootpw")
    local create_flags=(-e "MARIADB_DATABASE=$DB_NAME" -e "MYSQL_DATABASE=$DB_NAME"
                        -e "MARIADB_USER=$DB_USER"     -e "MYSQL_USER=$DB_USER"
                        -e "MARIADB_PASSWORD=$DB_PASS" -e "MYSQL_PASSWORD=$DB_PASS")

    docker run -d --name "$container" "${env_flags[@]}" "${create_flags[@]}" \
        -p "127.0.0.1:${port}:3306" "$image" >/dev/null

    if ! wait_ready "$container" "$client"; then
        echo "GAGAL: $label tidak siap dalam ~120 detik."
        docker logs --tail 20 "$container" 2>&1 || true
        return 1
    fi

    echo "-> versi: $(docker exec "$container" "$client" -u"$DB_USER" -p"$DB_PASS" \
        -N -B -e 'SELECT VERSION()' 2>/dev/null)"

    # MARIA-P1-2: uji dengan TZ OS Asia/Jakarta (WIB), sama seperti STB —
    # drift TZ OS vs DB (+00:00) harus tertangkap di sini, bukan di produksi.
    export TZ=Asia/Jakarta
    # MARIA-P1-6: label "mariadb" memakai driver PRODUKSI 'mariadb' (bukan
    # 'mysql'); label "mysql8" tetap driver 'mysql' untuk MySQL 8 sungguhan.
    local drv=mysql
    [ "$label" = "mariadb" ] && drv=mariadb
    # Env inline: phpunit.xml memakai <env> tanpa force, sehingga env shell menang.
    export DB_CONNECTION="$drv" DB_HOST=127.0.0.1 DB_PORT="$port"
    export DB_DATABASE="$DB_NAME" DB_USERNAME="$DB_USER" DB_PASSWORD="$DB_PASS"

    echo "-> migrate:fresh"
    php artisan migrate:fresh --force >/dev/null

    echo "-> db:seed"
    php artisan db:seed --force >/dev/null

    echo "-> php artisan test"
    if php artisan test; then
        echo "LULUS: $label"
        return 0
    else
        echo "GAGAL: $label"
        return 1
    fi
}

FAILED=0

case "$WHICH" in
    both)
        run_engine "mysql8"  "mysql:8.0"     "$BASE_PORT"     "mysql"     || FAILED=1
        run_engine "mariadb" "${VERIFY_MARIADB_IMAGE:-mariadb:10.11}" "$((BASE_PORT+1))" "mariadb" || FAILED=1
        ;;
    mysql)
        run_engine "mysql8" "mysql:8.0" "$BASE_PORT" "mysql" || FAILED=1
        ;;
    mariadb)
        run_engine "mariadb" "${VERIFY_MARIADB_IMAGE:-mariadb:10.11}" "$BASE_PORT" "mariadb" || FAILED=1
        ;;
    *)
        echo "Pemakaian: $0 [both|mysql|mariadb]"
        exit 2
        ;;
esac

echo
if [ "$FAILED" -eq 0 ]; then
    echo "SEMUA LULUS: kode berjalan di MySQL/MariaDB."
else
    echo "ADA KEGAGALAN — lihat log di atas."
fi
exit "$FAILED"
