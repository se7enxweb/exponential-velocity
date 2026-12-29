#!/usr/bin/env bash
#
# Regression test: the server sends nothing through PHP's output layer
# before an application runs, so PHP never thinks headers have been sent.
#
# The server printed its start-up lines ("[HTTP] Listening on ...", "Pool
# ...") with echo. Under the CLI SAPI the first byte that reaches PHP's
# output layer outside a buffer marks the headers as sent, for the rest of
# the process, and a forked worker inherits that mark. Every PHP function
# that refuses to run once headers are out then failed in every worker:
#
#     session_set_save_handler(): Session save handler cannot be changed
#     after headers have already been sent (sent from .../Q/WebServer.php
#     on line 520)
#
# Symfony's NativeSessionStorage calls it on every request with a session,
# and its error handler turns the warning into an exception: every Symfony
# site answered 500. Console lines now go to the STDOUT stream directly,
# which is not the output layer.
#
#   ./tests/no-output-before-app.sh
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
trap 'rm -rf "$TMP"; pkill -f "qbixserver.*--port=$PORT" 2>/dev/null' EXIT

ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }

command -v "$PHP" >/dev/null || { echo "no php"; exit 1; }

ROOT="$TMP/public"; mkdir -p "$ROOT"

# What Symfony's NativeSessionStorage does, inside a namespace, with an
# error handler that turns every warning into an exception.
cat > "$ROOT/session.php" <<'PHP'
<?php
namespace Symfony\Component\HttpFoundation\Session\Storage;
set_error_handler(function ($no, $msg) { throw new \ErrorException($msg, 0, $no); });
try {
    session_set_save_handler(new \SessionHandler(), false);
    session_cache_limiter('');
    echo "SESSION-OK";
} catch (\ErrorException $e) {
    echo "SESSION-FAIL: ", $e->getMessage();
}
restore_error_handler();
PHP

echo "=============================================="
echo " Velocity — no output before the application"
echo "=============================================="
echo

( setsid "$PHP" "$WS/sbin/qbixserver.php" --root="$ROOT" --port=$PORT --workers=2 \
    >"$TMP/server.log" 2>&1 </dev/null & )

up=0
for _ in $(seq 1 150); do
    sleep 0.4
    if curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/session.php" 2>/dev/null; then
        up=1; break
    fi
done
if [ "$up" != "1" ]; then
    echo "  server on port $PORT never came up — log:"
    sed -e 's/^/    /' "$TMP/server.log" | head -12
    exit 1
fi

for i in 1 2 3 4; do
    body=$(curl -s --max-time 15 "http://127.0.0.1:$PORT/session.php" 2>/dev/null)
    if [ "$body" = "SESSION-OK" ]; then
        ok "request $i: session_set_save_handler() and session_cache_limiter() accepted"
    else
        bad "request $i: $(printf '%s' "$body" | head -c 200)"
    fi
done

# The start-up lines must still reach the console (the journal under systemd).
if grep -q "Listening on http://" "$TMP/server.log"; then
    ok "the start-up lines still reach the console"
else
    bad "no 'Listening on' line in the server's output"
fi

echo
echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" = "0" ]
