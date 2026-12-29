#!/usr/bin/env bash
#
# Regression test: a password file the server may read only through an
# access list (or a further group) is read, not taken for unreadable.
#
# HostRules asked is_readable() first. Under the compat file wrapper PHP
# answers is_readable() from the mode bits of the wrapper's stat, so a file
# such as /etc/nagios/passwd (root:apache 0640, setfacl u:nag:r) was
# unreadable to the server, and every request that carried a password
# answered 500 ("access: cannot read user file") where Apache answered 401
# or the page.
#
# Needs root (to give the file away and to drop the server to nobody) and
# setfacl; skipped otherwise.
#
#   ./tests/host-auth-acl.sh

set -uo pipefail

WS="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="${PHP:-php}"
[ "$(id -u)" = 0 ] || { echo "SKIP: needs root"; exit 0; }
command -v setfacl >/dev/null || { echo "SKIP: no setfacl"; exit 0; }
PASS=0; FAIL=0
TMP="$(mktemp -d)"; chmod 0755 "$TMP"
PORT=0
for _ in $(seq 1 60); do
    _p=$(( 19000 + RANDOM % 900 ))
    ss -ltn 2>/dev/null | grep -q ":$_p " || { PORT=$_p; break; }
done
[ "$PORT" = "0" ] && { echo "  no free port found"; exit 1; }
trap 'pkill -f "qbixserver.php.*--port=$PORT" 2>/dev/null; rm -rf "$TMP"' EXIT
ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }
code() { local p=$1; shift; curl -s -o /dev/null -w '%{http_code}' --max-time 5 -H "Host: acl.test" "$@" "http://127.0.0.1:$PORT$p"; }

R="$TMP/site"; mkdir -p "$R"
printf 'plain\n' > "$R/plain.txt"
printf '<?php echo "page";\n' > "$R/index.php"
chmod -R a+rX "$TMP"
printf '<?php echo "alice:", password_hash("s3cret", PASSWORD_BCRYPT), "\\n";\n' > "$TMP/mk.php"
"$PHP" "$TMP/mk.php" > "$TMP/users"
# Readable by root's group only, and by nobody through the access list.
chown root:root "$TMP/users"; chmod 0640 "$TMP/users"; setfacl -m u:nobody:r "$TMP/users"

cat > "$TMP/conf.json" <<JSON
{ "Q": { "webserver": { "hosts": {
  "acl.test": { "root": "$R", "access": { "auth": [ { "dir": "", "realm": "Site", "userFile": "$TMP/users" } ] } }
} } } }
JSON

echo "=============================================="
echo " Velocity -- a password file readable through an access list"
echo "=============================================="
( setsid "$PHP" "$WS/sbin/qbixserver.php" --root="$R" --port=$PORT --host=127.0.0.1 --workers=2 --user=nobody --drop-master \
    --config="$TMP/conf.json" >"$TMP/server.log" 2>&1 </dev/null & )
up=0; for _ in $(seq 1 200); do sleep 0.3; curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$PORT/" && { up=1; break; }; done
[ "$up" = 1 ] || { echo "  server never came up:"; sed -e "s/^/    /" "$TMP/server.log" | tail -12; exit 1; }

[ "$(code /plain.txt)" = 401 ] && ok "no password: 401" || bad "no password: $(code /plain.txt)"
[ "$(code /plain.txt -u alice:wrong)" = 401 ] && ok "a wrong password: 401, not 500" || bad "a wrong password: $(code /plain.txt -u alice:wrong)"
[ "$(code /plain.txt -u alice:s3cret)" = 200 ] && ok "the password: 200" || bad "the password: $(code /plain.txt -u alice:s3cret)"
[ "$(code /index.php -u alice:s3cret)" = 200 ] && ok "a script with the password: 200" || bad "script: $(code /index.php -u alice:s3cret)"

echo
echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" = "0" ]
