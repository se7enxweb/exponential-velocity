#!/usr/bin/env bash
#
# The node module (Q_WebServer_Node): GET/HEAD under a host's prefix go to its
# server-side-rendering service first, and the server answers the same request
# itself whenever the service cannot or will not.
#
#   ./tests/node-module.sh
#
# Checks, with a real server and a php -S standing in for the service: a page
# under the prefix is the service's answer, with the request's Host, a request
# id and X-Forwarded-Host; a declined page (X-Exp-SSR: pass, X-Accel-Redirect),
# a 500 and an answer slower than the timeout are served here; POST,
# "X-Exp-SSR: off", other paths and static files never reach the service; the
# connection stays usable after a fallback; with the service down every page
# is served here. Also: Cookie and Authorization reach the service only on a
# host that forwards them; a client's X-Forwarded-For is not passed on from an
# untrusted peer; a HEAD that falls back has no body; an X-Accel-Redirect
# naming a file never sends that file; a service that closes before its head,
# and one that never accepts the connect, are fallbacks, and the second does
# not hold up other requests meanwhile; an 8 MB answer streams whole to a slow
# client; `qbixctl mod:enable node` installs the shipped module into a tree.
# Exits non-zero on any failure.

set -uo pipefail

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-php}"
PASS=0; FAIL=0
TMP="$(mktemp -d)"; chmod 0755 "$TMP"
free_port() {
    for _ in $(seq 1 60); do
        _p=$(( 19000 + RANDOM % 900 ))
        ss -ltn 2>/dev/null | grep -q ":$_p " || { echo "$_p"; return; }
    done
    echo 0
}
SRV=$(free_port); NODE=$(free_port); SHUT=$(free_port)
while [ "$NODE" = "$SRV" ]; do NODE=$(free_port); done
while [ "$SHUT" = "$SRV" ] || [ "$SHUT" = "$NODE" ]; do SHUT=$(free_port); done
[ "$SRV" = 0 ] || [ "$NODE" = 0 ] || [ "$SHUT" = 0 ] && { echo "  no free port found"; exit 1; }
trap 'pkill -f "qbixserver.php.*--port=$SRV( |$)" 2>/dev/null; [ -n "${NODE_PID:-}" ] && kill "$NODE_PID" 2>/dev/null; [ -n "${SHUT_PID:-}" ] && kill "$SHUT_PID" 2>/dev/null; if [ -n "${KEEP_TMP:-}" ]; then echo "  kept $TMP"; else rm -rf "$TMP"; fi' EXIT
ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }

mkdir -p "$TMP/site/react" "$TMP/node"
for f in ok pass accel boom slow secret; do
    printf '<?php echo "php %s ", $_SERVER["REQUEST_METHOD"], "\\n";\n' "$f" > "$TMP/site/react/$f.php"
done
printf '<?php echo "php other\\n";\n' > "$TMP/site/other.php"
printf 'body{}' > "$TMP/site/react/s.css"
cat > "$TMP/node/router.php" <<PHP
<?php
\$u = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents('$TMP/node.log', \$_SERVER['REQUEST_METHOD'] . " \$u host=" . (\$_SERVER['HTTP_HOST'] ?? '') . ' fh=' . (\$_SERVER['HTTP_X_FORWARDED_HOST'] ?? '')
    . ' rid=' . (\$_SERVER['HTTP_X_REQUEST_ID'] ?? '') . "\n", FILE_APPEND);
file_put_contents('$TMP/node-creds.log', \$u . ' cookie=' . (\$_SERVER['HTTP_COOKIE'] ?? '-') . ' auth=' . (\$_SERVER['HTTP_AUTHORIZATION'] ?? '-')
    . ' xff=' . (\$_SERVER['HTTP_X_FORWARDED_FOR'] ?? '-') . "\n", FILE_APPEND);
if (\$u === '/react/secret.php') { header('X-Accel-Redirect: $TMP/secret.txt'); echo 'declined'; return; }
if (\$u === '/react/big') { header('Content-Type: application/octet-stream'); \$b = str_repeat('0123456789abcdef', 65536); for (\$i = 0; \$i < 8; \$i++) echo \$b; return; }
if (\$u === '/react/pass.php') { header('X-Exp-SSR: pass'); echo 'declined'; return; }
if (\$u === '/react/accel.php') { header('X-Accel-Redirect: @exp_ssr_php'); echo 'declined'; return; }
if (\$u === '/react/boom.php') { http_response_code(500); echo 'boom'; return; }
if (\$u === '/react/slow.php') { sleep(3); echo 'late'; return; }
header('X-Exp-Render: react-ssr');
echo "node \$u\n";
PHP
cat > "$TMP/site.json" <<JSON
{ "Q": { "webserver": {
    "node": { "enabled": true, "timeout": 5 },
    "proxy": { "trusted": ["192.0.2.1"] },
    "hosts": { "site.test": { "root": "$TMP/site",
        "node": { "upstream": "127.0.0.1:$NODE", "prefix": "/react/", "timeout": 1 } },
      "creds.test": { "root": "$TMP/site",
        "node": { "upstream": "127.0.0.1:$NODE", "prefix": "/react/", "timeout": 2, "forwardCookies": true, "forwardAuthorization": true } },
      "shut.test": { "root": "$TMP/site",
        "node": { "upstream": "127.0.0.1:$SHUT", "prefix": "/react/", "timeout": 2 } },
      "hole.test": { "root": "$TMP/site",
        "node": { "upstream": "10.255.255.1:81", "prefix": "/react/", "timeout": 5 } } }
} } }
JSON

echo "=============================================="
echo " Qbix Server -- the node module"
echo "=============================================="
echo "  server=$SRV node=$NODE"
PHP_CLI_SERVER_WORKERS=3 "$PHP" -S "127.0.0.1:$NODE" "$TMP/node/router.php" >/dev/null 2>&1 &
NODE_PID=$!
# A service that accepts, reads the request and closes without a word.
cat > "$TMP/node/shut.php" <<'PHP'
<?php
$s = stream_socket_server('tcp://127.0.0.1:' . $argv[1], $e, $m);
while ($c = @stream_socket_accept($s, -1)) { @fread($c, 8192); fclose($c); }
PHP
"$PHP" "$TMP/node/shut.php" "$SHUT" >/dev/null 2>&1 &
SHUT_PID=$!
printf "TOP SECRET FILE\n" > "$TMP/secret.txt"
( setsid "$PHP" "$WS/sbin/qbixserver.php" --root="$TMP/site" --port=$SRV --host=127.0.0.1 --workers=2 \
    --config="$TMP/site.json" >"$TMP/server.log" 2>&1 </dev/null & )
for p in $SRV $NODE; do
    for _ in $(seq 1 200); do sleep 0.3; curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$p/" && break; done
done
H=(-H 'Host: site.test')
U="http://127.0.0.1:$SRV"

r=$(curl -s -D "$TMP/h" --max-time 5 "${H[@]}" "$U/react/ok.php?x=1")
[[ "$r" == "node /react/ok.php"* ]] && grep -qi '^X-Exp-Render: react-ssr' "$TMP/h" && ok "a page under the prefix is the service's answer" || bad "GET: $r"
grep -Eq '^GET /react/ok.php host=site.test fh=site.test rid=[0-9a-f]{32}$' "$TMP/node.log" && ok "the service gets the Host, X-Forwarded-Host and a request id" || bad "node log: $(cat "$TMP/node.log")"
r=$(curl -s -I --max-time 5 "${H[@]}" "$U/react/ok.php")
grep -q '^HEAD /react/ok.php' "$TMP/node.log" && ok "HEAD goes to the service" || bad "HEAD: $r"
r=$(curl -s --max-time 5 "${H[@]}" "$U/react/pass.php")
[ "$r" = "php pass GET" ] && ok "X-Exp-SSR: pass: served here" || bad "pass: $r"
r=$(curl -s --max-time 5 "${H[@]}" "$U/react/accel.php")
[ "$r" = "php accel GET" ] && ok "X-Accel-Redirect: served here" || bad "accel: $r"
r=$(curl -s --max-time 5 "${H[@]}" "$U/react/boom.php")
[ "$r" = "php boom GET" ] && ok "a 500 from the service: served here" || bad "boom: $r"
t0=$(date +%s%N)
r=$(curl -s --max-time 10 "${H[@]}" "$U/react/slow.php")
ms=$(( ($(date +%s%N) - t0) / 1000000 ))
[ "$r" = "php slow GET" ] && [ "$ms" -lt 2900 ] && ok "slower than the timeout (1 s): served here ($ms ms)" || bad "slow: $r ($ms ms)"
: > "$TMP/node.log"
r=$(curl -s --max-time 5 "${H[@]}" --data 'a=1' "$U/react/ok.php")
[ "$r" = "php ok POST" ] && [ ! -s "$TMP/node.log" ] && ok "POST never reaches the service" || bad "POST: $r"
r=$(curl -s --max-time 5 "${H[@]}" -H 'X-Exp-SSR: off' "$U/react/ok.php")
[ "$r" = "php ok GET" ] && [ ! -s "$TMP/node.log" ] && ok '"X-Exp-SSR: off" never reaches the service' || bad "off: $r"
r=$(curl -s --max-time 5 "${H[@]}" "$U/other.php")
[ "$r" = "php other" ] && [ ! -s "$TMP/node.log" ] && ok "a path outside the prefix never reaches the service" || bad "other: $r"
r=$(curl -s --max-time 5 "${H[@]}" "$U/react/s.css")
[ "$r" = "body{}" ] && [ ! -s "$TMP/node.log" ] && ok "a static file under the prefix is served from disk" || bad "css: $r"
r=$(curl -s --max-time 10 "${H[@]}" "$U/react/pass.php" "$U/other.php" "$U/react/ok.php")
[ "$r" = $'php pass GET\nphp other\nnode /react/ok.php' ] && ok "one connection: a fallback, then a page here, then the service" || bad "keep-alive: $r"
n=0
for i in $(seq 1 30); do [ "$(curl -s --max-time 5 "${H[@]}" "$U/react/pass.php")" = "php pass GET" ] && n=$((n+1)); done
[ $n -eq 30 ] && ok "30 fallbacks in a row" || bad "only $n of 30 fallbacks"
: > "$TMP/node-creds.log"
curl -s -o /dev/null --max-time 5 "${H[@]}" -H 'Cookie: sid=secret' -H 'Authorization: Basic eDp5' -H 'X-Forwarded-For: 6.6.6.6' "$U/react/ok.php"
grep -q '^/react/ok.php cookie=- auth=- xff=127.0.0.1$' "$TMP/node-creds.log" && ok "Cookie, Authorization and a client's X-Forwarded-For do not reach the service by default" || bad "creds: $(cat "$TMP/node-creds.log")"
: > "$TMP/node-creds.log"
curl -s -o /dev/null --max-time 5 -H 'Host: creds.test' -H 'Cookie: sid=secret' -H 'Authorization: Basic eDp5' "$U/react/ok.php"
grep -q '^/react/ok.php cookie=sid=secret auth=Basic eDp5 ' "$TMP/node-creds.log" && ok "forwardCookies and forwardAuthorization pass them on" || bad "creds on: $(cat "$TMP/node-creds.log")"
r=$(curl -s -i -I --max-time 5 "${H[@]}" "$U/react/pass.php")
echo "$r" | head -1 | grep -q ' 200' && ! echo "$r" | grep -q 'php pass' && ok "HEAD that falls back: served here, no body" || bad "HEAD fallback: $r"
r=$(curl -s --max-time 5 "${H[@]}" "$U/react/secret.php")
[ "$r" = "php secret GET" ] && ! echo "$r" | grep -q 'TOP SECRET' && ok "an X-Accel-Redirect naming a file never sends it: the request is served here" || bad "accel file: $r"
r=$(curl -s --max-time 5 -H 'Host: shut.test' "$U/react/ok.php")
[ "$r" = "php ok GET" ] && ok "a service that closes before its head: served here" || bad "shut: $r"
t0=$(date +%s%N)
curl -s -o "$TMP/hole.out" --max-time 10 -H 'Host: hole.test' "$U/react/ok.php" &
HOLE=$!
sleep 0.2
t1=$(date +%s%N)
r=$(curl -s --max-time 5 "${H[@]}" "$U/other.php")
ms1=$(( ($(date +%s%N) - t1) / 1000000 ))
wait "$HOLE"
ms=$(( ($(date +%s%N) - t0) / 1000000 ))
[ "$(cat "$TMP/hole.out")" = "php ok GET" ] && [ "$ms" -lt 3500 ] && ok "a service that never accepts: served here within the 2 s connect bound ($ms ms)" || bad "hole: $(cat "$TMP/hole.out") ($ms ms)"
[ "$r" = "php other" ] && [ "$ms1" -lt 1000 ] && ok "...and other requests are answered meanwhile ($ms1 ms)" || bad "blocked: $r ($ms1 ms)"
sum_want=$("$PHP" -r 'echo md5(str_repeat(str_repeat("0123456789abcdef", 65536), 8));')
sum_got=$(curl -s --max-time 30 --limit-rate 4M "${H[@]}" "$U/react/big" | md5sum | cut -d' ' -f1)
[ "$sum_got" = "$sum_want" ] && ok "an 8 MB answer streams whole to a slow client" || bad "big: $sum_got"
CT="$TMP/ctl"; mkdir -p "$CT/mods-available"
"$PHP" "$WS/sbin/qbixctl.php" mod:enable node --conf-dir="$CT" >"$TMP/ctl.out" 2>&1
[ -f "$CT/mods-available/node.conf" ] && [ -L "$CT/mods-enabled/node.conf" ] && cmp -s "$CT/mods-available/node.conf" "$WS/packaging/etc/qbix/mods-available/node.conf" \
    && ok "qbixctl mod:enable node installs the shipped module and links it" || bad "mod:enable: $(cat "$TMP/ctl.out")"
"$PHP" "$WS/sbin/qbixctl.php" mod:disable node --conf-dir="$CT" >/dev/null 2>&1
[ ! -e "$CT/mods-enabled/node.conf" ] && [ -f "$CT/mods-available/node.conf" ] && ok "qbixctl mod:disable node removes the link only" || bad "mod:disable"
pkill -P "$NODE_PID" 2>/dev/null; kill "$NODE_PID" 2>/dev/null; wait "$NODE_PID" 2>/dev/null; NODE_PID=
for _ in $(seq 1 100); do curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$NODE/"; [ $? = 7 ] && break; sleep 0.2; done
t0=$(date +%s%N)
r=$(curl -s --max-time 5 "${H[@]}" "$U/react/ok.php")
ms=$(( ($(date +%s%N) - t0) / 1000000 ))
[ "$r" = "php ok GET" ] && ok "the service down: served here at once ($ms ms)" || bad "down: $r"

echo; echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ]
