#!/usr/bin/env bash
#
# Regression test: with opcache.revalidate_freq above 0, a PHP file rewritten
# while the server runs is served new within the sweep interval.
#
# A command-line process has one request time, its start, so the opcode
# cache's revalidate_freq check never comes round again in a persistent
# worker: without the server's sweep (Q_WebServer_OpcacheSweep) a regenerated
# file -- an expiry list, a compiled template -- kept its first compile until
# the server restarted. The file wrapper did this for itself; uopz mode and a
# server without the compat layer did not.
#
# Cases: compat uopz (when the uopz extension is found: UOPZ_SO, or the
# build vcc installs for this PHP version) and compat off.
#
#   ./tests/opcache-sweep.sh
#   PHP=/opt/plesk/php/8.5/bin/php ./tests/opcache-sweep.sh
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
"$PHP" -d opcache.enable_cli=1 -r 'exit(function_exists("opcache_get_status") ? 0 : 1);' \
    || { echo "  skip: no opcache in $PHP"; exit 0; }

ROOT="$TMP/public"; mkdir -p "$ROOT"
printf '<?php echo include __DIR__ . "/gen.php";\n' > "$ROOT/t.php"
gen() { printf '<?php return "%s";' "$1" > "$ROOT/gen.php"; touch -d "$2" "$ROOT/gen.php"; }

PHPVER=$("$PHP" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
UOPZ="${UOPZ_SO:-/opt/exponential-velocity-uopz/$PHPVER/uopz.so}"

# run <label> <config json> <php -d args> <server args>
run() {
    local label="$1" conf="$2" phpargs="$3" srvargs="$4"
    echo "$conf" > "$TMP/conf.json"
    gen v1 '-2 hours'
    ( setsid "$PHP" -d opcache.enable_cli=1 -d opcache.revalidate_freq=60 \
        -d opcache.file_update_protection=0 $phpargs "$WS/sbin/qbixserver.php" \
        --root="$ROOT" --port=$PORT --workers=1 --pid="$TMP/server.pid" $srvargs \
        --config="$TMP/conf.json" >"$TMP/server.log" 2>&1 </dev/null & )
    for _ in $(seq 1 200); do
        sleep 0.3
        curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/t.php" 2>/dev/null && break
    done
    a=$(curl -s --max-time 5 "http://127.0.0.1:$PORT/t.php")
    [ "$a" = v1 ] && ok "$label: first answer v1" || bad "$label: first answer '$a'"
    gen v2 '-1 hour'
    # Well within the 60 s after which PHP would look by itself.
    for _ in $(seq 1 30); do
        sleep 1
        b=$(curl -s --max-time 5 "http://127.0.0.1:$PORT/t.php")
        [ "$b" = v2 ] && break
    done
    [ "$b" = v2 ] && ok "$label: rewritten file served new within the sweep" \
        || bad "$label: rewritten file still '$b' (want v2)"
    kill "$(cat "$TMP/server.pid" 2>/dev/null)" 2>/dev/null
    for _ in $(seq 1 100); do
        ss -ltn 2>/dev/null | grep -q ":$PORT " || break
        sleep 0.3
    done
}

echo "=============================================="
echo " Qbix Server — opcode cache sweep"
echo "=============================================="
echo "  port=$PORT revalidate_freq=60 opcacheSweep=1"
echo

if [ -f "$UOPZ" ]; then
    run "compat uopz" '{ "Q": { "webserver": { "opcacheSweep": 1 } } }' \
        "-d extension=$UOPZ -d uopz.exit=0" "--compat-mode=uopz"
else
    echo "  skip compat uopz: no $UOPZ"
fi
run "compat off" '{ "Q": { "webserver": { "opcacheSweep": 1 }, "compat": { "skipSourceCodeTransform": true } } }' "" ""

echo
echo "  $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ] || { echo "--- server.log (tail)"; tail -20 "$TMP/server.log"; }
exit $(( FAIL > 0 ))
