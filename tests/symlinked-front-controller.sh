#!/usr/bin/env bash
#
# A front controller reached through a link runs in the link's directory, as PHP-FPM runs it:
# httpdocs/index.php -> public/index.php, and public/index.php requires 'vendor/autoload_runtime.php' relative to the
# working directory (a Symfony application on Plesk whose document root is the project, app.api.se7enx.com,
# 2026-11-30). Under Apache/PHP-FPM SCRIPT_FILENAME is httpdocs/index.php and the working directory httpdocs, so
# vendor/ is found; Velocity must do the same.
#
#   ./tests/symlinked-front-controller.sh
#
# Exits non-zero on any failure.

set -uo pipefail

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-php}"
PASS=0; FAIL=0
TMP="$(mktemp -d)"; chmod 0755 "$TMP"
PORT=0
for _ in $(seq 1 60); do
    _p=$(( 19000 + RANDOM % 900 ))
    ss -ltn 2>/dev/null | grep -q ":$_p " || { PORT=$_p; break; }
done
[ "$PORT" = "0" ] && { echo "  no free port found"; exit 1; }
trap 'pkill -f "qbixserver.php.*--port=$PORT" 2>/dev/null; if [ -n "${KEEP_TMP:-}" ]; then echo "  kept $TMP"; else rm -rf "$TMP"; fi' EXIT
ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }
body() { local h=$1 p=$2; shift 2; curl -s --max-time 10 -H "Host: $h" "$@" "http://127.0.0.1:$PORT$p"; }

R="$TMP/site"; mkdir -p "$R/public" "$R/vendor"
printf '<?php if (!function_exists("lib_ok")) { function lib_ok() { return "lib ok\\n"; } }\n' > "$R/vendor/lib.php"
printf '<?php require_once "vendor/lib.php"; echo lib_ok(), "cwd ", getcwd(), "\\n";\n' > "$R/public/index.php"
ln -s public/index.php "$R/index.php"
mkdir -p "$R/other"; printf '<?php echo "cwd ", getcwd(), "\\n";\n' > "$R/other/run.php"

cat > "$TMP/conf.json" <<JSON
{ "Q": { "webserver": { "hosts": {
  "app.test": { "root": "$R", "index": ["index.php"], "followSymlinks": true,
    "rewrite": [ { "dir": "", "base": "/", "rules": [
      { "pattern": "^", "target": "/index.php", "flags": { "L": true },
        "conds": [ { "test": "%{REQUEST_FILENAME}", "file": "-f", "negate": true } ] }
    ] } ] }
} } } }
JSON

echo "=============================================="
echo " Qbix Server -- a front controller reached through a link"
echo "=============================================="
( setsid "$PHP" "$WS/sbin/qbixserver.php" --root="$R" --port=$PORT --host=127.0.0.1 --workers=2 \
    --config="$TMP/conf.json" >"$TMP/server.log" 2>&1 </dev/null & )
for _ in $(seq 1 200); do sleep 0.3; curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$PORT/" && break; done

real=$(cd "$R" && pwd -P)
b=$(body app.test /)
printf '%s' "$b" | grep -q 'lib ok' && printf '%s' "$b" | grep -q "cwd $real\$" \
    && ok "/ (DirectoryIndex index.php, a link to public/index.php): runs in the link's directory, vendor/ found" \
    || bad "/: $(printf '%s' "$b" | tr '\n' ' ' | head -c 160)"
b=$(body app.test /some/route)
printf '%s' "$b" | grep -q 'lib ok' && ok "/some/route rewritten to /index.php (the link): runs in the link's directory" \
    || bad "/some/route: $(printf '%s' "$b" | tr '\n' ' ' | head -c 160)"
b=$(body app.test /other/run.php)
printf '%s' "$b" | grep -q "cwd $real/other\$" && ok "a script that is no link runs in its own directory, as before" \
    || bad "/other/run.php: $(printf '%s' "$b" | tr '\n' ' ' | head -c 160)"

echo; echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ]
