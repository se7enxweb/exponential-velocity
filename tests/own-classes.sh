#!/usr/bin/env bash
#
# The server's own classes come from the server's own files, even when the
# application it serves carries an older copy of this engine in vendor/.
#
# v0.0.4.95 answered 500 to every request on such sites (2026-12-12):
# "Call to undefined method Q_WebServer_State::headersList()". The site's
# Composer autoloader, loaded by the warm-up in the server process, mapped
# Q_WebServer_State to the site's v0.0.4.88 copy; Composer registers itself
# in front of every other autoloader, so that copy was loaded next to the new
# Compat, which calls a method only the new State has.
#
# Checked on a real server with persistent workers and the warm-up:
#   A. a site whose vendor/ holds a State without headersList() (a stand-in
#      for any older copy), its autoloader loaded by the warm-up and again by
#      the request: header_remove() and headers_list() answer 200;
#   B. the upgrade as vcc does it, when the tag is at hand: a checkout of
#      v0.0.4.88, fetched and checked out to this tree's HEAD, serving a site
#      whose vendor/ holds v0.0.4.88.
#
#   ./tests/own-classes.sh
#   PHP_ARGS="-d extension=/path/uopz.so -d uopz.exit=0" QBIX_ARGS=--compat-mode=uopz ./tests/own-classes.sh
#
# Exits non-zero on any failure.

set -uo pipefail

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
PHP="${PHP:-php}"
PASS=0; FAIL=0
TMP="$(cd "$(mktemp -d)" && pwd -P)"
PORTS=()
trap 'for p in "${PORTS[@]:-}"; do [ -n "$p" ] && pkill -f "qbixserver.php.*--port=$p" 2>/dev/null; done; rm -rf "$TMP"' EXIT

ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }
command -v "$PHP" >/dev/null || { echo "no php"; exit 1; }

freeport() {
    local p
    for _ in $(seq 1 60); do
        p=$(( 19000 + RANDOM % 900 ))
        ss -ltn 2>/dev/null | grep -q ":$p " || { echo $p; return; }
    done
    echo 0
}

# site <dir> <engine copy's src/Q/WebServer>: a document root whose
# vendor/autoload.php maps every Q_WebServer_* class to that copy, prepended
# as Composer's ClassLoader is, and a warm-up that loads it in the server.
site() {
    local d="$1" copy="$2"
    mkdir -p "$d/vendor"
    cat > "$d/vendor/autoload.php" <<PHP
<?php
spl_autoload_register(function (\$c) {
	static \$map = null;
	if (\$map === null) {
		\$map = array();
		\$base = '$copy/';
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\$base)) as \$f) {
			if (substr(\$f, -4) === '.php') {
				\$map['Q_WebServer_' . str_replace('/', '_', substr((string) \$f, strlen(\$base), -4))] = (string) \$f;
			}
		}
	}
	if (isset(\$map[\$c])) require \$map[\$c];
}, true, true);
PHP
    cat > "$d/index.php" <<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';
header('Last-Modified: x');
header('X-Keep: 1');
header_remove('Last-Modified');
$own = (new ReflectionClass('Q_WebServer_State'))->getFileName();
echo json_encode(array('list' => headers_list(), 'state' => $own), JSON_UNESCAPED_SLASHES);
PHP
    echo "<?php require '$d/vendor/autoload.php';" > "$d/warmup.php"
    echo "{\"Q\":{\"webserver\":{\"warmup\":\"$d/warmup.php\"}}}" > "$d/site.conf"
    echo static > "$d/s.txt"
}

# serve <engine dir> <site dir> <label>
serve() {
    local e="$1" d="$2" label="$3" port body code
    port=$(freeport); [ "$port" = 0 ] && { bad "$label: no free port"; return; }
    PORTS+=("$port")
    ( setsid "$PHP" ${PHP_ARGS:-} "$e/sbin/qbixserver.php" --root="$d" --project-root=none --port=$port \
        --host=127.0.0.1 --workers=2 --config="$d/site.conf" ${QBIX_ARGS:-} >"$d/server.log" 2>&1 </dev/null & )
    for _ in $(seq 1 150); do
        sleep 0.4
        curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$port/s.txt" 2>/dev/null && break
    done
    for round in 1 2 3; do
        body=$(curl -s -o "$d/body" -w '%{http_code}' --max-time 15 "http://127.0.0.1:$port/index.php" 2>/dev/null)
        code="$body"; body=$(cat "$d/body" 2>/dev/null)
        if [ "$code" = 200 ] && echo "$body" | grep -q '"list":\["X-Keep: 1"\]'; then
            ok "$label [$round]: 200, header_remove() and headers_list() work"
        else
            bad "$label [$round]: $code $(echo "$body" | head -c 200)"
            grep -i "error" "$d/server.log" | head -3
        fi
        case "$body" in
            *"\"state\":\"$e/"*) ok "$label [$round]: Q_WebServer_State is the server's own" ;;
            *) bad "$label [$round]: Q_WebServer_State from elsewhere: $(echo "$body" | grep -o '"state":"[^"]*"')" ;;
        esac
    done
    grep -q "was loaded from" "$d/server.log" \
        && bad "$label: the server reported a class loaded from the site's copy" \
        || ok "$label: no class of the server's loaded from the site's copy"
    pkill -f "qbixserver.php.*--port=$port" 2>/dev/null
}

echo "=============================================="
echo " Qbix Server — its own classes beside an application's copy"
echo "=============================================="
echo

# A. An older State: this tree's, without headersList().
OLD="$TMP/old/src/Q/WebServer"; mkdir -p "$OLD"
cat > "$TMP/strip.php" <<'PHP'
<?php
$s = file_get_contents($argv[1]);
$s = preg_replace("/\n\t\/\*\*(?:(?!\*\/).)*\*\/\n\tstatic function headersList\(\).*?\n\t\}\n/s", "\n", $s, 1, $n);
if ($n !== 1) { fwrite(STDERR, "could not strip headersList()\n"); exit(1); }
file_put_contents($argv[2], $s);
PHP
"$PHP" "$TMP/strip.php" "$WS/src/Q/WebServer/State.php" "$OLD/State.php" || bad "A: could not build the older State"
grep -q "function headersList" "$OLD/State.php" && bad "A: the older State still has headersList()"
site "$TMP/a" "$OLD"
serve "$WS" "$TMP/a" "A (older State in the site's vendor/)"

# B. The upgrade as vcc does it: fetch, checkout; the site's vendor/ at the old tag.
OLDTAG=v0.0.4.88
if git -C "$WS" rev-parse -q --verify "refs/tags/$OLDTAG" >/dev/null 2>&1; then
    git clone -q --no-checkout "$WS" "$TMP/engine" \
      && git -C "$TMP/engine" -c advice.detachedHead=false checkout -q "$OLDTAG" \
      && git clone -q --no-checkout "$WS" "$TMP/vendorcopy" \
      && git -C "$TMP/vendorcopy" -c advice.detachedHead=false checkout -q "$OLDTAG" \
      && git -C "$TMP/engine" fetch -q "$WS" HEAD \
      && git -C "$TMP/engine" -c advice.detachedHead=false checkout -q FETCH_HEAD \
      || bad "B: could not prepare the upgraded checkout"
    # Uncommitted and new files in this tree count too: the test is of the tree.
    (cd "$WS" && git diff HEAD -- src sbin) | git -C "$TMP/engine" apply - 2>/dev/null
    for f in $(git -C "$WS" ls-files --others --exclude-standard -- src sbin); do
        mkdir -p "$TMP/engine/$(dirname "$f")"; cp "$WS/$f" "$TMP/engine/$f"
    done
    site "$TMP/b" "$TMP/vendorcopy/src/Q/WebServer"
    serve "$TMP/engine" "$TMP/b" "B ($OLDTAG upgraded to this tree, site on $OLDTAG)"
else
    echo "  skip B: tag $OLDTAG not in this clone (git fetch --tags)"
fi

echo
echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ] || exit 1
