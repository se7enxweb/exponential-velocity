#!/usr/bin/env bash
#
# header_remove() over HTTP: a removed header is not sent at all.
#
# header_remove('Last-Modified') used to be carried out as
# header('Last-Modified:'), which kept the header with no value, so the
# response carried "last-modified:" (2026-12-12). Checked on a real server
# with persistent workers:
#   - header_remove($name) leaves no line of that name, in any case, and
#     leaves the others;
#   - header($h, false) sends both values;
#   - header_remove() drops every header and cookie and keeps the status;
#   - headers_list() reports what is in force.
#
#   ./tests/header-remove.sh
#   PHP_ARGS="-d extension=/path/uopz.so -d uopz.exit=0" QBIX_ARGS=--compat-mode=uopz ./tests/header-remove.sh
#
# Exits non-zero on any failure.

set -uo pipefail

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-php}"
PASS=0; FAIL=0
TMP="$(mktemp -d)"
PORT=0
for _ in $(seq 1 60); do
    _p=$(( 19000 + RANDOM % 900 ))
    ss -ltn 2>/dev/null | grep -q ":$_p " || { PORT=$_p; break; }
done
[ "$PORT" = "0" ] && { echo "  no free port found"; exit 1; }
trap 'rm -rf "$TMP"; pkill -f "qbixserver.php.*--port=$PORT" 2>/dev/null' EXIT

ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }

command -v "$PHP" >/dev/null || { echo "no php"; exit 1; }

ROOT="$TMP/public"; mkdir -p "$ROOT"
cat > "$ROOT/one.php" <<'PHP'
<?php
http_response_code(203);
header('Last-Modified: Sat, 12 Dec 2026 00:00:00 GMT');
header('X-Keep: yes');
header('Vary: Accept', false);
header('Vary: Cookie', false);
header('X-Gone: 1');
header('x-gone: 2', false);
header_remove('Last-Modified');
header_remove('X-GONE');
echo json_encode(headers_list());
PHP
cat > "$ROOT/all.php" <<'PHP'
<?php
http_response_code(203);
header('X-A: 1');
setcookie('c', '1');
header('Set-Cookie: d=2', false);
header_remove();
header('X-After: 1');
echo json_encode(headers_list());
PHP

echo "=============================================="
echo " Qbix Server — header_remove()"
echo "=============================================="
echo

( setsid "$PHP" ${PHP_ARGS:-} "$WS/sbin/qbixserver.php" --root="$ROOT" --port=$PORT --host=127.0.0.1 --workers=2 ${QBIX_ARGS:-} \
    >"$TMP/server.log" 2>&1 </dev/null & )

for _ in $(seq 1 150); do
    sleep 0.4
    curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/one.php" 2>/dev/null && break
done

# Each script twice: the second request lands on a worker that has served one.
for round in 1 2; do
    H=$(curl -s -D - -o "$TMP/body" --max-time 12 "http://127.0.0.1:$PORT/one.php" 2>/dev/null | tr -d '\r')
    B=$(cat "$TMP/body" 2>/dev/null)
    echo "$H" | grep -qi '^last-modified' \
        && bad "[$round] header_remove('Last-Modified'): still sent ($(echo "$H" | grep -i '^last-modified'))" \
        || ok "[$round] header_remove('Last-Modified'): no Last-Modified line"
    echo "$H" | grep -qi '^x-gone' \
        && bad "[$round] header_remove('X-GONE'): x-gone still sent" \
        || ok "[$round] header_remove('X-GONE'): every value, any case, gone"
    echo "$H" | grep -qi '^x-keep: yes$' && ok "[$round] other headers stay" || bad "[$round] X-Keep lost"
    echo "$H" | grep -qi '^vary: accept, cookie$' \
        && ok "[$round] header(h, false): both values sent" \
        || bad "[$round] header(h, false): got '$(echo "$H" | grep -i '^vary')'"
    echo "$H" | head -1 | grep -q ' 203' && ok "[$round] status kept" || bad "[$round] status: $(echo "$H" | head -1)"
    [ "$B" = '["X-Keep: yes","Vary: Accept","Vary: Cookie"]' ] \
        && ok "[$round] headers_list(): what is in force, one entry per call" \
        || bad "[$round] headers_list(): $B"

    H=$(curl -s -D - -o "$TMP/body" --max-time 12 "http://127.0.0.1:$PORT/all.php" 2>/dev/null | tr -d '\r')
    B=$(cat "$TMP/body" 2>/dev/null)
    echo "$H" | grep -qiE '^(x-a|set-cookie):' \
        && bad "[$round] header_remove(): left $(echo "$H" | grep -iE '^(x-a|set-cookie):' | tr '\n' ' ')" \
        || ok "[$round] header_remove(): no header, no cookie"
    echo "$H" | grep -qi '^x-after: 1$' && ok "[$round] a header sent after it is kept" || bad "[$round] X-After lost"
    echo "$H" | head -1 | grep -q ' 203' && ok "[$round] header_remove() keeps the status" \
        || bad "[$round] header_remove() status: $(echo "$H" | head -1)"
    [ "$B" = '["X-After: 1"]' ] && ok "[$round] headers_list() after header_remove()" \
        || bad "[$round] headers_list() after header_remove(): $B"
done

if [ "$FAIL" -ne 0 ]; then echo "  server log:"; tail -20 "$TMP/server.log"; fi
echo
echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ] || exit 1
