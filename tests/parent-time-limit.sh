#!/usr/bin/env bash
#
# Regression test: the server parent has no time limit.
#
# PHP on Linux counts max_execution_time in CPU seconds (ITIMER_PROF) for the
# whole CLI process. A server started with -d max_execution_time=600 (as a
# supervisor that passes one ini list to every PHP it runs will do) died after
# 600 CPU seconds of its parent -- "Maximum execution time of 600 seconds
# exceeded" inside stream_select() -- and took every worker with it.
#
# Here the limit is one second, and the parent is made to spend more than
# that serving a large static file. It must still answer afterwards, and the
# per-request limit (requestTimeout, enforced by the parent on the wall
# clock) must still end a request that runs too long with a 504.
#
#   ./tests/parent-time-limit.sh
#   PHP=/opt/plesk/php/8.5/bin/php ./tests/parent-time-limit.sh
#
# Exits non-zero on any failure.

set -uo pipefail

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-php}"
LIMIT=1           # max_execution_time given to the server, CPU seconds
BURN_TARGET=250   # parent CPU to reach, clock ticks (2.5 s at 100 Hz)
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
printf '<?php echo "alive";\n' > "$ROOT/t.php"
# A request that runs longer than requestTimeout below: on CPU, so a CPU
# limit inherited by the worker would end it too (with a 500, not a 504).
printf '<?php $t = microtime(true); while (microtime(true) - $t < 8) { $x = md5((string) $t); } echo "finished";\n' > "$ROOT/slow.php"
head -c 4194304 /dev/urandom > "$ROOT/big.txt"
cat > "$TMP/conf.json" <<JSON
{ "Q": { "webserver": { "requestTimeout": 3, "requestTimeoutGrace": 1 } } }
JSON

echo "=============================================="
echo " Qbix Server — parent without a time limit"
echo "=============================================="
echo "  port=$PORT max_execution_time=${LIMIT}s parent CPU target=${BURN_TARGET} ticks"
echo

( setsid "$PHP" -d max_execution_time=$LIMIT "$WS/sbin/qbixserver.php" \
    --root="$ROOT" --port=$PORT --workers=2 --pid="$TMP/server.pid" \
    --config="$TMP/conf.json" >"$TMP/server.log" 2>&1 </dev/null & )

for _ in $(seq 1 200); do
    sleep 0.3
    curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/t.php" 2>/dev/null && break
done

PARENT=$(cat "$TMP/server.pid" 2>/dev/null)
[ -n "$PARENT" ] && kill -0 "$PARENT" 2>/dev/null && ok "server started (parent $PARENT)" || {
    bad "server did not start"; tail -20 "$TMP/server.log"; exit 1; }

cpu() { awk '{print $14 + $15}' "/proc/$1/stat" 2>/dev/null || echo -1; }

# Burn parent CPU: the parent answers static files itself. Bounded: at most
# 400 rounds of 8 parallel downloads, stopping when the target is reached.
for _ in $(seq 1 400); do
    kill -0 "$PARENT" 2>/dev/null || break
    [ "$(cpu "$PARENT")" -ge "$BURN_TARGET" ] && break
    for _j in 1 2 3 4 5 6 7 8; do
        curl -s -o /dev/null --max-time 10 "http://127.0.0.1:$PORT/big.txt" &
    done
    wait
done
SPENT=$(cpu "$PARENT")
echo "  parent CPU spent: $SPENT ticks"

if kill -0 "$PARENT" 2>/dev/null; then
    [ "$SPENT" -ge "$BURN_TARGET" ] && ok "parent alive after $SPENT ticks of CPU (limit ${LIMIT}s)" \
        || bad "parent alive but only reached $SPENT ticks: test did not burn enough"
else
    bad "parent died (CPU $SPENT ticks)"
fi
grep -q "Maximum execution time" "$TMP/server.log" && bad "log has 'Maximum execution time'" \
    || ok "no 'Maximum execution time' in the log"

c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$PORT/t.php")
[ "$c" = 200 ] && ok "a PHP request still answers 200" || bad "PHP request: $c"

# requestTimeout still ends a request that runs too long.
r=$(curl -s -o /dev/null -w '%{http_code} %{time_total}' --max-time 15 "http://127.0.0.1:$PORT/slow.php")
c=${r% *}; dt=${r#* }
if [ "$c" = 504 ] && awk -v t="$dt" 'BEGIN { exit !(t < 7) }'; then
    ok "requestTimeout ends a long request: 504 after ${dt}s"
else
    bad "long request: $c after ${dt}s (want 504 within ~3-5s)"
fi
c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$PORT/t.php")
[ "$c" = 200 ] && ok "pool answers 200 after the killed worker" || bad "after kill: $c"
kill -0 "$PARENT" 2>/dev/null && ok "parent still the same process" || bad "parent gone at the end"

echo
echo "  $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ] || { echo "--- server.log (tail)"; tail -20 "$TMP/server.log"; }
exit $(( FAIL > 0 ))
