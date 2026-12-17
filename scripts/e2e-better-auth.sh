#!/usr/bin/env bash
# E2E PoC better-auth DMI (additive):
# register -> verifikasi outbox -> login -> get-session -> /api/better-auth/me -> logout -> ditolak 401.
# Start/stop sendiri better-auth (3011) dan Laravel (8011); override via env.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
AUTH_DIR="$ROOT/auth-service"
LARAVEL_DIR="$ROOT"
AUTH_PORT="${AUTH_PORT:-3011}"
LARAVEL_PORT="${LARAVEL_PORT:-8011}"
AUTH_BASE="http://127.0.0.1:${AUTH_PORT}"
API_BASE="http://127.0.0.1:${LARAVEL_PORT}"
ORIGIN="$API_BASE"
TMP_DIR="$(mktemp -d)"
AUTH_PID=""
LARAVEL_PID=""
MARIADB_CONTAINER=""

cleanup() {
  [ -n "$LARAVEL_PID" ] && kill "$LARAVEL_PID" 2>/dev/null || true
  [ -n "$AUTH_PID" ] && kill "$AUTH_PID" 2>/dev/null || true
  [ -n "$LARAVEL_PID" ] && wait "$LARAVEL_PID" 2>/dev/null || true
  [ -n "$AUTH_PID" ] && wait "$AUTH_PID" 2>/dev/null || true
  if [ -n "$MARIADB_CONTAINER" ]; then
    docker rm -f "$MARIADB_CONTAINER" >/dev/null 2>&1 || true
  fi
  rm -rf "$TMP_DIR"
}
trap cleanup EXIT INT TERM

port_busy() { (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null; }
wait_for() {
  local url="$1" i
  for i in $(seq 1 100); do
    curl -fsS --max-time 1 "$url" >/dev/null 2>&1 && return 0
    sleep 0.2
  done
  return 1
}
expect_code() {
  local label="$1" want="$2" got="$3"
  if [ "$got" != "$want" ]; then
    echo "FAIL: $label expected HTTP $want, got $got" >&2
    exit 1
  fi
  echo "OK: $label -> HTTP $got"
}

for p in "$AUTH_PORT" "$LARAVEL_PORT"; do
  if port_busy "$p"; then
    echo "ERROR: port $p sudah dipakai proses lain; hentikan dulu sebelum e2e." >&2
    exit 1
  fi
done

# Secret khusus proses e2e bila .env auth-service belum diisi / tidak ada.
export BETTER_AUTH_SECRET="${BETTER_AUTH_SECRET:-$(openssl rand -hex 32)}"
export PORT="$AUTH_PORT"
export BETTER_AUTH_URL="$AUTH_BASE"
export LARAVEL_APP_URL="$ORIGIN"
export AUTH_DB_DRIVER="${AUTH_DB_DRIVER:-mariadb}"
export AUTH_OUTBOX_PATH="${AUTH_OUTBOX_PATH:-$TMP_DIR/outbox.jsonl}"

# Default e2e memakai MariaDB (sama dengan infra). Bila AUTH_DB_* tidak
# diberikan dan Docker tersedia, script menyalakan MariaDB sementara dan
# menghapusnya saat selesai. Untuk lokal tanpa Docker/MariaDB:
#   AUTH_DB_DRIVER=sqlite bash scripts/e2e-better-auth.sh
if [ "$AUTH_DB_DRIVER" = "sqlite" ]; then
  export AUTH_DB_PATH="${AUTH_DB_PATH:-$TMP_DIR/auth.sqlite}"
elif [ -z "${AUTH_DB_HOST:-}" ]; then
  if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
    echo "ERROR: AUTH_DB_DRIVER=${AUTH_DB_DRIVER} tetapi AUTH_DB_HOST belum di-set dan Docker tidak tersedia." >&2
    echo "       Set AUTH_DB_HOST/PORT/NAME/USER/PASSWORD, atau pakai AUTH_DB_DRIVER=sqlite untuk e2e lokal." >&2
    exit 1
  fi
  MARIADB_PORT="$(python3 - <<'PY'
import socket
s = socket.socket()
s.bind(("127.0.0.1", 0))
print(s.getsockname()[1])
s.close()
PY
)"
  MARIADB_CONTAINER="dmi-auth-e2e-mariadb-$$-$RANDOM"
  MARIADB_IMAGE="${AUTH_E2E_MARIADB_IMAGE:-mariadb:10.11}"
  docker run -d --name "$MARIADB_CONTAINER" \
    -e MARIADB_ROOT_PASSWORD=rootpw \
    -e MARIADB_DATABASE=dharmasagi_auth \
    -e MARIADB_USER=dharmasagi_auth \
    -e MARIADB_PASSWORD=authpw \
    -p "127.0.0.1:${MARIADB_PORT}:3306" "$MARIADB_IMAGE" >/dev/null
  READY=0
  for _ in $(seq 1 60); do
    if docker exec "$MARIADB_CONTAINER" mariadb -udharmasagi_auth -pauthpw -e 'SELECT 1' >/dev/null 2>&1; then
      READY=1
      break
    fi
    sleep 2
  done
  if [ "$READY" != "1" ]; then
    echo "ERROR: MariaDB sementara tidak siap." >&2
    docker logs --tail 20 "$MARIADB_CONTAINER" >&2 || true
    exit 1
  fi
  export AUTH_DB_HOST=127.0.0.1
  export AUTH_DB_PORT="$MARIADB_PORT"
  export AUTH_DB_NAME=dharmasagi_auth
  export AUTH_DB_USER=dharmasagi_auth
  export AUTH_DB_PASSWORD=authpw
  echo "MariaDB sementara: $MARIADB_IMAGE di 127.0.0.1:${MARIADB_PORT}"
fi

echo "== 1. Migrasi & start better-auth ($AUTH_BASE) =="
(cd "$AUTH_DIR" && node --import tsx src/migrate.ts)
(cd "$AUTH_DIR" && exec node --import tsx src/server.ts) >"$TMP_DIR/auth.log" 2>&1 &
AUTH_PID=$!
if ! wait_for "$AUTH_BASE/health"; then
  echo "better-auth gagal start:" >&2
  cat "$TMP_DIR/auth.log" >&2
  exit 1
fi
echo "better-auth health: $(curl -sS "$AUTH_BASE/health")"

echo "== 2. Start Laravel DMI ($API_BASE) =="
(cd "$LARAVEL_DIR/public" && export CORS_ALLOWED_ORIGINS="$ORIGIN" && exec php -S "127.0.0.1:${LARAVEL_PORT}" "$LARAVEL_DIR/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php") >"$TMP_DIR/laravel.log" 2>&1 &
LARAVEL_PID=$!
if ! wait_for "$API_BASE/api/better-auth/ping"; then
  echo "Laravel gagal start / ping:" >&2
  cat "$TMP_DIR/laravel.log" >&2
  exit 1
fi
echo "Laravel ping: $(curl -sS "$API_BASE/api/better-auth/ping")"

EMAIL="poc-$(date +%s)-$RANDOM@gmail.com"
PASSWORD='SandiKuat123!'
COOKIE_JAR="$TMP_DIR/cookies.txt"
echo "Test user: $EMAIL"

echo "== 3. Register (sign-up/email) — respons seragam, tanpa autoSignIn =="
CODE=$(curl -sS -c "$COOKIE_JAR" -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\",\"name\":\"PoC User\"}" \
  -o "$TMP_DIR/signup.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-up/email")
expect_code "POST /api/auth/sign-up/email" 200 "$CODE"
python3 - "$TMP_DIR/signup.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d.get("token") is not None:
    raise SystemExit("FAIL: sign-up tidak boleh memberi token/sesi")
if d.get("user",{}).get("emailVerified") is not False:
    raise SystemExit("FAIL: user baru harus emailVerified=false")
print("  user:", d.get("user",{}).get("email"), "| token: null | emailVerified:", d.get("user",{}).get("emailVerified"))
PY

echo "== 4. Sign-in sebelum verifikasi ditolak =="
CODE=$(curl -sS -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}" \
  -o "$TMP_DIR/signin-unverified.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-in/email")
expect_code "POST /api/auth/sign-in/email (belum verifikasi)" 403 "$CODE"
python3 - "$TMP_DIR/signin-unverified.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d.get("code") != "EMAIL_NOT_VERIFIED":
    raise SystemExit("FAIL: kode email belum terverifikasi tidak sesuai: "+str(d))
print("  belum verifikasi:", d.get("code"))
PY

echo "== 5. Verifikasi email via token dari outbox lokal =="
VTOKEN="$(python3 - "$AUTH_OUTBOX_PATH" "$EMAIL" <<'PY'
import json,sys
path,email=sys.argv[1],sys.argv[2]
found=None
for line in open(path):
    line=line.strip()
    if not line: continue
    entry=json.loads(line)
    if entry.get("type")=="verification" and entry.get("email")==email:
        found=entry.get("token")
if not found:
    raise SystemExit("FAIL: token verifikasi tidak ditemukan di outbox")
print(found)
PY
)"
CODE=$(curl -sS -G --data-urlencode "token=$VTOKEN" -o "$TMP_DIR/verify.json" -w '%{http_code}' "$AUTH_BASE/api/auth/verify-email")
expect_code "GET /api/auth/verify-email (token outbox)" 200 "$CODE"

echo "== 6. Sign-in setelah verifikasi diterima =="
CODE=$(curl -sS -c "$COOKIE_JAR" -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}" \
  -o "$TMP_DIR/signin.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-in/email")
expect_code "POST /api/auth/sign-in/email (terverifikasi)" 200 "$CODE"
TOKEN="$(python3 - "$TMP_DIR/signin.json" <<'PY'
import json,sys
print(json.load(open(sys.argv[1])).get("token",""))
PY
)"
if [ -z "$TOKEN" ]; then echo "FAIL: token kosong dari sign-in" >&2; exit 1; fi
echo "  session token length: ${#TOKEN}"

echo "== 7. get-session (cookie dari sign-in) =="
CODE=$(curl -sS -b "$COOKIE_JAR" -o "$TMP_DIR/session.json" -w '%{http_code}' "$AUTH_BASE/api/auth/get-session")
expect_code "GET /api/auth/get-session" 200 "$CODE"
python3 - "$TMP_DIR/session.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
print("  session user:", (d or {}).get("user",{}).get("email"), "| sessionId:", (d or {}).get("session",{}).get("id"))
PY

echo "== 8. CORS preflight (trusted origin) auth-service + Laravel =="
CODE=$(curl -sS -X OPTIONS -H "Origin: $ORIGIN" -H 'Access-Control-Request-Method: POST' \
  -H 'Access-Control-Request-Headers: content-type, authorization' -D "$TMP_DIR/cors-auth.headers" \
  -o /dev/null -w '%{http_code}' "$AUTH_BASE/api/auth/sign-in/email")
expect_code "OPTIONS auth-service /api/auth/sign-in/email" 204 "$CODE"
tr -d '\r' < "$TMP_DIR/cors-auth.headers" | grep -qi "^access-control-allow-origin: ${ORIGIN}$" || {
  echo "FAIL: ACAO auth-service tidak sesuai" >&2; cat "$TMP_DIR/cors-auth.headers" >&2; exit 1;
}
CODE=$(curl -sS -X OPTIONS -H "Origin: $ORIGIN" -H 'Access-Control-Request-Method: GET' \
  -H 'Access-Control-Request-Headers: authorization' -D "$TMP_DIR/cors-laravel.headers" \
  -o /dev/null -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "OPTIONS Laravel /api/better-auth/me" 204 "$CODE"
tr -d '\r' < "$TMP_DIR/cors-laravel.headers" | grep -qi "^access-control-allow-origin: ${ORIGIN}$" || {
  echo "FAIL: ACAO Laravel tidak sesuai" >&2; cat "$TMP_DIR/cors-laravel.headers" >&2; exit 1;
}
echo "OK: CORS preflight auth-service + Laravel mengizinkan origin $ORIGIN"

echo "== 9. Sign-up duplikat seragam (bukan 422 enumerasi) =="
CODE=$(curl -sS -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\",\"name\":\"PoC User\"}" \
  -o "$TMP_DIR/signup-dup.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-up/email")
expect_code "POST /api/auth/sign-up/email (duplikat)" 200 "$CODE"
python3 - "$TMP_DIR/signup-dup.json" <<'PY'
import json,sys
raw=open(sys.argv[1]).read()
d=json.loads(raw)
if d.get("token") is not None:
    raise SystemExit("FAIL: duplikat tidak boleh memberi token")
if "USER_ALREADY_EXISTS" in raw or "already exists" in raw.lower():
    raise SystemExit("FAIL: respons duplikat membocorkan email terdaftar")
print("  duplikat: HTTP 200, token null, tanpa pesan 'already exists'")
PY

echo "== 10. Password lemah ditolak =="
CODE=$(curl -sS -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"weak-$EMAIL\",\"password\":\"123456789012\",\"name\":\"Weak\"}" \
  -o "$TMP_DIR/weak.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-up/email")
expect_code "POST /api/auth/sign-up/email (password lemah)" 400 "$CODE"
python3 - "$TMP_DIR/weak.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
if d.get("code") != "WEAK_PASSWORD":
    raise SystemExit("FAIL: kode password lemah tidak sesuai: "+str(d))
print("  password lemah:", d.get("code"))
PY

echo "== 11. GET /api/better-auth/me tanpa token =="
CODE=$(curl -sS -o "$TMP_DIR/me-noauth.json" -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "GET /api/better-auth/me (no token)" 401 "$CODE"

echo "== 12. GET /api/better-auth/me dengan token sesi valid =="
CODE=$(curl -sS -H "Authorization: Bearer $TOKEN" -o "$TMP_DIR/me-auth.json" -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "GET /api/better-auth/me (valid token)" 200 "$CODE"
python3 - "$TMP_DIR/me-auth.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
print("  me.user:", d.get("user",{}).get("email"), "| provider:", d.get("auth",{}).get("provider"))
PY

echo "== 13. Logout (sign-out) =="
CODE=$(curl -sS -X POST -H "Authorization: Bearer $TOKEN" -H "Origin: $ORIGIN" \
  -H 'Content-Type: application/json' -d '{}' -o "$TMP_DIR/signout.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-out")
expect_code "POST /api/auth/sign-out" 200 "$CODE"

echo "== 14. GET /api/better-auth/me lagi dengan token yang sama =="
CODE=$(curl -sS -H "Authorization: Bearer $TOKEN" -o "$TMP_DIR/me-after.json" -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "GET /api/better-auth/me (after logout)" 401 "$CODE"

echo "E2E PASS: register -> verifikasi outbox -> login -> me 200 -> logout -> me 401"
