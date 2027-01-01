#!/usr/bin/env bash
#
# Regression test: a REQUEST_* key a script adds to $_SERVER is gone on the
# next request.
#
# Between two requests a persistent worker strips the previous request's
# keys from $_SERVER and keeps the ones the server itself provides. Every
# key starting with REQUEST_ used to be kept, as if all of them were the
# server's. A script that records something under that prefix -- a request
# filter's verdict, say -- therefore found it again on the next request the
# same worker served, and acted on a decision made for someone else.
#
# Only the REQUEST_* keys the server sets survive, and it sets them afresh
# for every request: REQUEST_METHOD, REQUEST_URI, REQUEST_SCHEME,
# REQUEST_TIME and REQUEST_TIME_FLOAT.
#
# The same holds for every other name: whatever a script sets, and whatever
# the name begins with, belongs to its request. What the server sets itself is
# complete and right in every request, also behind a proxy it trusts. Checked
# in an ordinary script and in an application its entry script returns, in a
# worker that stays and in one process per request.
#
# One worker, so the second request lands on the worker that ran the first.
#
#   ./tests/request-keys-reset.sh
#
# Exits non-zero on any failure.

set -u

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-php}"
PASS=0; FAIL=0
TMP="$(mktemp -d)"
# Pick a port nothing else holds.
PORT=0
for _ in $(seq 1 60); do
    _p=$(( 19000 + RANDOM % 900 ))
    ss -ltn 2>/dev/null | grep -q ":$_p " || { PORT=$_p; break; }
done
[ "$PORT" = "0" ] && { echo "  no free port found"; exit 1; }
SERVER=
stop() { [ -n "$SERVER" ] && { kill "$SERVER"; wait "$SERVER"; } 2>/dev/null; SERVER=; }
trap 'stop; rm -rf "$TMP"' EXIT

ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }

command -v "$PHP" >/dev/null || { echo "no php"; exit 1; }

ROOT="$TMP/public"; mkdir -p "$ROOT"
mkdir -p "$TMP/vendor"
# Code of the project that runs in the server before any request: nothing it
# sets is a request's, and nothing of the process's own is changed by it.
echo '<?php foreach (array("HOME", "USER", "REMOTE_USER", "SERVER_ADMIN") as $n) $_SERVER[$n] = "of the request before";' > "$TMP/vendor/autoload.php"
echo '<?php foreach (array("PATH", "LANG", "argv", "REMOTE_IDENT", "QUERY_MARK") as $n) $_SERVER[$n] = "of the request before"; touch(__DIR__ . "/warmed");' > "$TMP/warm.php"
echo 'TERM=of-the-file' > "$TMP/.env"
echo '{"Q":{"webserver":{"warmup":"'"$TMP/warm.php"'","cache":{"enabled":false},"proxy":{"trusted":["127.0.0.1"]}}}}' > "$TMP/stay.json"
echo '{"Q":{"webserver":{"forkPerRequest":true,"warmup":"'"$TMP/warm.php"'","cache":{"enabled":false},"proxy":{"trusted":["127.0.0.1"]}}}}' > "$TMP/fork.json"

# set.php adds two keys of its own under the REQUEST_ prefix.
# keys.php lists every REQUEST_* key it finds, one per line, with its value.
cat > "$ROOT/set.php" <<'PHP'
<?php
header('Content-Type: text/plain');
$_SERVER['REQUEST_SHIELD'] = 'x';
$_SERVER['REQUEST_CUSTOM'] = 'y';
echo "pid=", getmypid(), "\n";
PHP

cat > "$ROOT/keys.php" <<'PHP'
<?php
header('Content-Type: text/plain');
echo "pid=", getmypid(), "\n";
echo "now=", sprintf('%.6F', microtime(true)), "\n";
$keys = array();
foreach ($_SERVER as $k => $v) {
    if (strncmp($k, 'REQUEST_', 8) === 0) $keys[] = $k;
}
sort($keys);
echo "keys=", implode(',', $keys), "\n";
foreach ($keys as $k) {
    echo $k, "=", is_scalar($_SERVER[$k]) ? $_SERVER[$k] : gettype($_SERVER[$k]), "\n";
}
PHP

echo "=============================================="
echo " Qbix Server — REQUEST_* keys across requests"
echo "=============================================="
echo

"$PHP" "$WS/sbin/qbixserver.php" --root="$ROOT" --port=$PORT --workers=1 --config="$TMP/stay.json" \
    >"$TMP/server.log" 2>&1 </dev/null &
SERVER=$!

up=0
for _ in $(seq 1 150); do
    sleep 0.4
    curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/keys.php" 2>/dev/null && { up=1; break; }
done
[ "$up" = "1" ] || { echo "  server never came up"; sed 's/^/    /' "$TMP/server.log" | head -10; exit 1; }

field() { printf '%s\n' "$1" | sed -n "s/^$2=//p" | head -1; }

r1=$(curl -s --max-time 15 "http://127.0.0.1:$PORT/set.php" 2>/dev/null)
pid1=$(field "$r1" pid)
[ -e "$TMP/warmed" ] && ok "the project's warm-up ran" || bad "the warm-up did not run"
[ -n "$pid1" ] && ok "first request ran (worker $pid1)" || bad "first request: $r1"

before=$(date +%s)
r2=$(curl -s --max-time 15 -X POST -d 'a=1' "http://127.0.0.1:$PORT/keys.php?q=2" 2>/dev/null)
after=$(date +%s)
pid2=$(field "$r2" pid)

# Without the same worker the test proves nothing either way.
[ -n "$pid2" ] && [ "$pid1" = "$pid2" ] \
    && ok "second request on the same worker ($pid2)" \
    || bad "second request ran on another worker ($pid1 then $pid2)"

keys=$(field "$r2" keys)
case ",$keys," in
    *,REQUEST_SHIELD,*|*,REQUEST_CUSTOM,*)
        bad "keys the first request added reached the second: $keys" ;;
    *)  ok "keys the first request added are gone" ;;
esac

expected="REQUEST_METHOD,REQUEST_SCHEME,REQUEST_TIME,REQUEST_TIME_FLOAT,REQUEST_URI"
[ "$keys" = "$expected" ] \
    && ok "only the server's own REQUEST_* keys are present" \
    || bad "REQUEST_* keys: '$keys', expected '$expected'"

[ "$(field "$r2" REQUEST_METHOD)" = "POST" ] \
    && ok "REQUEST_METHOD is this request's (POST)" \
    || bad "REQUEST_METHOD: $(field "$r2" REQUEST_METHOD)"

[ "$(field "$r2" REQUEST_URI)" = "/keys.php?q=2" ] \
    && ok "REQUEST_URI is this request's (/keys.php?q=2)" \
    || bad "REQUEST_URI: $(field "$r2" REQUEST_URI)"

[ "$(field "$r2" REQUEST_SCHEME)" = "http" ] \
    && ok "REQUEST_SCHEME is http" \
    || bad "REQUEST_SCHEME: $(field "$r2" REQUEST_SCHEME)"

rt=$(field "$r2" REQUEST_TIME)
if [ -n "$rt" ] && [ "$rt" -ge "$before" ] && [ "$rt" -le "$after" ]; then
    ok "REQUEST_TIME is when this request started ($rt)"
else
    bad "REQUEST_TIME '$rt' is outside $before..$after"
fi

rtf=$(field "$r2" REQUEST_TIME_FLOAT)
now=$(field "$r2" now)
if [ -n "$rtf" ] && [ "${rtf%%.*}" = "$rt" ] \
    && awk -v a="$rtf" -v b="$now" 'BEGIN { exit !(a <= b && b - a < 10) }'; then
    ok "REQUEST_TIME_FLOAT matches REQUEST_TIME and precedes the script ($rtf)"
else
    bad "REQUEST_TIME_FLOAT '$rtf' (REQUEST_TIME $rt, script at $now)"
fi


# ── Every other name, and everything the server sets ──
cat > "$ROOT/mark.php" <<'PHP'
<?php
foreach (explode(' ', 'REMOTE_USER REMOTE_IDENT SERVER_ADMIN SCRIPT_MARK DOCUMENT_MARK QUERY_MARK HTTP_MARK AUTH_TYPE
    PHP_AUTH_USER CONTENT_MARK PATH_MARK MARK') as $name) $_SERVER[trim($name)] = 'of the request before';
// Names of the server's own, and of the process, changed by a script.
foreach (array('REMOTE_ADDR', 'SERVER_NAME', 'SCRIPT_FILENAME', 'DOCUMENT_ROOT', 'QUERY_STRING', 'HTTPS', 'PHP_SELF',
    'SERVER_SOFTWARE', 'PATH', 'HOME', 'argv') as $name) $_SERVER[$name] = 'of the request before';
echo getmypid();
PHP
cat > "$ROOT/all.inc" <<'PHP'
<?php
if (!function_exists('everyVariable')) { function everyVariable() {
    header('Content-Type: text/plain');
    $left = array();
    foreach ($_SERVER as $k => $v) if ($v === 'of the request before') $left[] = $k;
    echo 'pid=', getmypid(), "\nleft=", implode(',', $left), "\n";
    foreach (array('REQUEST_METHOD', 'REQUEST_URI', 'QUERY_STRING', 'SCRIPT_NAME', 'SCRIPT_FILENAME', 'PHP_SELF',
        'PATH_INFO', 'DOCUMENT_ROOT', 'SERVER_NAME', 'SERVER_PORT', 'SERVER_PROTOCOL', 'GATEWAY_INTERFACE',
        'REQUEST_SCHEME', 'HTTPS', 'REMOTE_ADDR', 'HTTP_HOST', 'CONTENT_TYPE', 'PHP_AUTH_USER') as $k)
        echo $k, '=', $_SERVER[$k] ?? '(none)', "\n";
    echo 'TERM=', $_SERVER['TERM'] ?? '(none)', "\n";
    foreach (array('SERVER_SOFTWARE', 'REMOTE_PORT', 'PATH') as $k) echo $k, '=', empty($_SERVER[$k]) ? '(none)' : 'set', "\n";
} }
PHP
echo '<?php include __DIR__ . "/all.inc"; everyVariable();' > "$ROOT/plain.php"
echo '<?php return 7;' > "$TMP/vendor/loaded.php"
cat > "$TMP/vendor/autoload_runtime.php" <<'PHP'
<?php
if (true === (require_once __DIR__ . '/loaded.php') || empty($_SERVER['SCRIPT_FILENAME'])) return;
$app = require $_SERVER['SCRIPT_FILENAME'];
exit($app());
PHP
cat > "$ROOT/app.php" <<'PHP'
<?php
require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';
return function () { include __DIR__ . '/all.inc'; everyVariable(); return 0; };
PHP

# what the second request has to show: same [what it is] [answer] [name=value ...]
same() {
    local what="$1" answer="$2" wrong="" pair; shift 2
    for pair in "$@"; do
        printf '%s\n' "$answer" | grep -qxF -- "$pair" || wrong="$wrong [$pair, is $(field "$answer" "${pair%%=*}")]"
    done
    [ -z "$wrong" ] && ok "$what" || bad "$what:$wrong"
}

for way in stay fork; do
    if [ "$way" = fork ]; then
        stop
        "$PHP" "$WS/sbin/qbixserver.php" --root="$ROOT" --port=$PORT --workers=1 --config="$TMP/fork.json" \
            >"$TMP/server2.log" 2>&1 </dev/null &
        SERVER=$!
        for _ in $(seq 1 150); do sleep 0.2; curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/keys.php" && break; done
    fi
    for script in plain app; do
        url="http://127.0.0.1:$PORT"; name="$way, $script.php"
        p1=$(curl -s --max-time 15 -u someone:x "$url/mark.php?a=1")
        r=$(curl -s --max-time 15 "$url/$script.php/more?b=2")
        [ "$way" != fork ] || { [ "$(field "$r" pid)" != "$p1" ] && ok "$name: another process" || bad "$name: the same process, $p1"; }
        [ "$way" = fork ] || { [ "$(field "$r" pid)" = "$p1" ] && ok "$name: the same worker" || bad "$name: another worker, $p1 then $(field "$r" pid)"; }
        [ -n "$(field "$r" pid)" ] && [ -z "$(field "$r" left)" ] \
            && ok "$name: nothing a script set in the request before" || bad "$name: left over: $(field "$r" left)"
        own=( "SCRIPT_NAME=/$script.php" "SCRIPT_FILENAME=$ROOT/$script.php" "DOCUMENT_ROOT=$ROOT" SERVER_PROTOCOL=HTTP/1.1
            GATEWAY_INTERFACE=CGI/1.1 SERVER_SOFTWARE=set REMOTE_PORT=set PATH=set "PHP_AUTH_USER=(none)" )
        same "$name: every variable of the server's own" "$r" "${own[@]}" REQUEST_METHOD=GET \
            "REQUEST_URI=/$script.php/more?b=2" QUERY_STRING=b=2 "PHP_SELF=/$script.php/more" PATH_INFO=/more \
            SERVER_NAME=127.0.0.1 "SERVER_PORT=$PORT" REQUEST_SCHEME=http "HTTPS=(none)" REMOTE_ADDR=127.0.0.1 \
            "HTTP_HOST=127.0.0.1:$PORT" "CONTENT_TYPE=(none)"
        [ "$script" = app ] || same "$name: a name the project's .env sets" "$r" TERM=of-the-file
        curl -s -o /dev/null --max-time 15 "$url/mark.php"
        r=$(curl -s --max-time 15 -H 'Host: www.example.com' -H 'X-Forwarded-For: 192.0.2.7' -H 'X-Forwarded-Proto: https' \
            -d c=3 "$url/$script.php")
        same "$name: behind a proxy it trusts" "$r" left= "${own[@]}" REQUEST_METHOD=POST "REQUEST_URI=/$script.php" \
            QUERY_STRING= "PHP_SELF=/$script.php" PATH_INFO= SERVER_NAME=www.example.com REQUEST_SCHEME=https HTTPS=on \
            REMOTE_ADDR=192.0.2.7 HTTP_HOST=www.example.com CONTENT_TYPE=application/x-www-form-urlencoded
        curl -s -o /dev/null --max-time 15 "$url/mark.php"
        r=$(curl -s --max-time 15 "$url/$script.php")
        same "$name: and directly again" "$r" left= "${own[@]}" REQUEST_SCHEME=http "HTTPS=(none)" REMOTE_ADDR=127.0.0.1 \
            SERVER_NAME=127.0.0.1 "CONTENT_TYPE=(none)" QUERY_STRING=
    done
done

echo
echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ] || exit 1
