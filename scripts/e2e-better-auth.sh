#!/usr/bin/env bash
# E2E PoC better-auth DMI (additive):
# register -> login -> get-session -> /api/better-auth/me -> logout -> ditolak 401.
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

cleanup() {
  [ -n "$LARAVEL_PID" ] && kill "$LARAVEL_PID" 2>/dev/null || true
  [ -n "$AUTH_PID" ] && kill "$AUTH_PID" 2>/dev/null || true
  [ -n "$LARAVEL_PID" ] && wait "$LARAVEL_PID" 2>/dev/null || true
  [ -n "$AUTH_PID" ] && wait "$AUTH_PID" 2>/dev/null || true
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
export AUTH_DB_PATH="${AUTH_DB_PATH:-$ROOT/storage/better-auth/auth.sqlite}"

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
(cd "$LARAVEL_DIR/public" && exec php -S "127.0.0.1:${LARAVEL_PORT}" "$LARAVEL_DIR/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php") >"$TMP_DIR/laravel.log" 2>&1 &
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

echo "== 3. Register (sign-up/email) =="
CODE=$(curl -sS -c "$COOKIE_JAR" -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\",\"name\":\"PoC User\"}" \
  -o "$TMP_DIR/signup.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-up/email")
expect_code "POST /api/auth/sign-up/email" 200 "$CODE"
python3 - "$TMP_DIR/signup.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
print("  user:", d.get("user",{}).get("email"), "| id:", d.get("user",{}).get("id"))
PY

echo "== 4. Login (sign-in/email) =="
CODE=$(curl -sS -c "$COOKIE_JAR" -H 'Content-Type: application/json' -H "Origin: $ORIGIN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}" \
  -o "$TMP_DIR/signin.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-in/email")
expect_code "POST /api/auth/sign-in/email" 200 "$CODE"
TOKEN="$(python3 - "$TMP_DIR/signin.json" <<'PY'
import json,sys
print(json.load(open(sys.argv[1])).get("token",""))
PY
)"
if [ -z "$TOKEN" ]; then echo "FAIL: token kosong dari sign-in" >&2; exit 1; fi
echo "  session token length: ${#TOKEN}"

echo "== 5. get-session =="
CODE=$(curl -sS -b "$COOKIE_JAR" -o "$TMP_DIR/session.json" -w '%{http_code}' "$AUTH_BASE/api/auth/get-session")
expect_code "GET /api/auth/get-session" 200 "$CODE"
python3 - "$TMP_DIR/session.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
print("  session user:", (d or {}).get("user",{}).get("email"), "| sessionId:", (d or {}).get("session",{}).get("id"))
PY

echo "== 6. GET /api/better-auth/me tanpa token =="
CODE=$(curl -sS -o "$TMP_DIR/me-noauth.json" -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "GET /api/better-auth/me (no token)" 401 "$CODE"

echo "== 7. GET /api/better-auth/me dengan token sesi valid =="
CODE=$(curl -sS -H "Authorization: Bearer $TOKEN" -o "$TMP_DIR/me-auth.json" -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "GET /api/better-auth/me (valid token)" 200 "$CODE"
python3 - "$TMP_DIR/me-auth.json" <<'PY'
import json,sys
d=json.load(open(sys.argv[1]))
print("  me.user:", d.get("user",{}).get("email"), "| provider:", d.get("auth",{}).get("provider"))
PY

echo "== 8. Logout (sign-out) =="
CODE=$(curl -sS -X POST -H "Authorization: Bearer $TOKEN" -H "Origin: $ORIGIN" \
  -H 'Content-Type: application/json' -d '{}' -o "$TMP_DIR/signout.json" -w '%{http_code}' "$AUTH_BASE/api/auth/sign-out")
expect_code "POST /api/auth/sign-out" 200 "$CODE"

echo "== 9. GET /api/better-auth/me lagi dengan token yang sama =="
CODE=$(curl -sS -H "Authorization: Bearer $TOKEN" -o "$TMP_DIR/me-after.json" -w '%{http_code}' "$API_BASE/api/better-auth/me")
expect_code "GET /api/better-auth/me (after logout)" 401 "$CODE"

echo "E2E PASS: register -> login -> /api/better-auth/me 200 -> logout -> /api/better-auth/me 401"
