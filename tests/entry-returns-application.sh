#!/usr/bin/env bash
#
# Regression test: an entry script that returns the application is run for
# every request.
#
# Such a script includes a file with require_once, returns a closure, and the
# included file does the rest: it loads the autoloader with
#
#     if (true === (require_once __DIR__.'/autoload.php')) { return; }
#
# includes the entry script again for the closure, calls it and exits. Where
# every request has a process of its own each of these files runs once per
# request. The server loads the project's autoloader when it starts, so the
# condition was true, nothing ran the application, and every page was an
# empty 200 -- with no word in the log.
#
#   PHP=php8.4 ./tests/entry-returns-application.sh
#
# Exits non-zero on any failure.

set -u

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
SERVER=
stop() { [ -n "$SERVER" ] && { kill "$SERVER"; wait "$SERVER"; } 2>/dev/null; SERVER=; }
trap 'stop; rm -rf "$TMP"' EXIT

ok()  { PASS=$((PASS+1)); printf "  ok   %s\n" "$1"; }
bad() { FAIL=$((FAIL+1)); printf "  FAIL %s\n" "$1"; }
is()  { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1"; printf '         got  %s\n         want %s\n' "$2" "$3"; fi; }

command -v "$PHP" >/dev/null || { echo "no php"; exit 1; }

P="$TMP/project"; mkdir -p "$P/public" "$P/vendor/composer" "$P/src"
# The autoloader, built as Composer builds it: a class declared once, the
# loader kept in a static, and a file of functions included once per process.
cat > "$P/vendor/autoload.php" <<'PHP'
<?php
require_once __DIR__ . '/composer/autoload_real.php';
return ComposerAutoloaderInitTest::getLoader();
PHP
cat > "$P/vendor/composer/autoload_real.php" <<'PHP'
<?php
if (!class_exists('MiniLoader', false)) {
    class MiniLoader {
        function loadClass($c) {
            $f = dirname(__DIR__, 2) . '/src/' . $c . '.php';
            if (is_file($f)) require $f;
        }
    }
}
class ComposerAutoloaderInitTest {
    private static $loader;
    public static function getLoader() {
        if (null !== self::$loader) return self::$loader;
        self::$loader = new MiniLoader();
        require __DIR__ . '/autoload_static.php';
        spl_autoload_register(array(self::$loader, 'loadClass'), true, true);
        if (empty($GLOBALS['__composer_autoload_files']['functions'])) {
            $GLOBALS['__composer_autoload_files']['functions'] = true;
            require __DIR__ . '/functions.php';
        }
        return self::$loader;
    }
}
PHP
echo '<?php class ComposerStaticInitTest { public static $files = array(); }' > "$P/vendor/composer/autoload_static.php"
echo '<?php function greeting() { return "hello"; }' > "$P/vendor/composer/functions.php"
cat > "$P/vendor/autoload_runtime.php" <<'PHP'
<?php

if (true === (require_once __DIR__.'/autoload.php') || empty($_SERVER['SCRIPT_FILENAME'])) {
    return;
}

// The application reads its own files, and what is set already wins.
foreach (array('.env.local', '.env') as $file) {
    foreach (parse_ini_file(dirname(__DIR__) . '/' . $file) as $name => $value) {
        if (isset($_SERVER[$name]) and !isset($_ENV[$name])) $_ENV[$name] = $_SERVER[$name];
        if (!isset($_ENV[$name]) and !isset($_SERVER[$name])) { $_ENV[$name] = $_SERVER[$name] = $value; putenv("$name=$value"); }
    }
}

$app = require $_SERVER['SCRIPT_FILENAME'];

if (!is_object($app)) {
    throw new TypeError('Invalid return value: callable object expected');
}

exit($app($_SERVER));
PHP
cat > "$P/src/Kernel.php" <<'PHP'
<?php
class Kernel {
    public $handled = 0;
    public function handle(array $context) {
        ++$this->handled;
        header('Content-Type: text/plain');
        if (isset($_GET['fail'])) { http_response_code(503); echo 'busy'; return 1; }
        if (isset($_GET['nothing'])) return 0;
        if (isset($_GET['env'])) {
            foreach (array('SECRET', 'NAME', 'GIVEN', 'EXTRA') as $n) echo $_ENV["QTEST_$n"] ?? '-', '/', getenv("QTEST_$n") ?: '-', ' ';
            return 0;
        }
        if (isset($_GET['server'])) {
            foreach (array('QTEST_GIVEN', 'HTTPS', 'HTTP_QTEST', 'HTTP_HOST', 'REMOTE_ADDR', 'CONTENT_TYPE', 'REQUEST_URI',
                'QUERY_STRING', 'PATH_INFO', 'AUTH_TYPE', 'PHP_AUTH_USER', 'SERVER_NAME', 'QTEST_LEFT') as $n) echo $_SERVER[$n] ?? 'none', ' ';
            $_SERVER['QTEST_LEFT'] = 'left';
            return 0;
        }
        if (isset($_GET['throw'])) throw new RuntimeException('on purpose');
        if (isset($_GET['exit'])) { (function () { echo 'left'; exit; })(); }
        echo greeting(), ' ', $_SERVER['REQUEST_METHOD'], ' ', $_GET['n'] ?? '-', ' ', $_POST['a'] ?? '-', ' ', $this->handled;
        return 0;
    }
}
PHP
cat > "$P/public/index.php" <<'PHP'
<?php

use Some\Name;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (array $context) {
    return (new Kernel())->handle($context);
};
PHP
# A second application beside it with an autoloader of its own. One package is
# in both (the same key, as Composer makes it), one only here. It is used by
# itself, and together with the first one.
mkdir -p "$P/second/composer"
sed -e 's/ComposerAutoloaderInitTest/ComposerAutoloaderInitSecond/' "$P/vendor/autoload.php" > "$P/second/autoload.php"
sed -e 's/ComposerAutoloaderInitTest/ComposerAutoloaderInitSecond/' -e "s#^        return self::\$loader;#        if (empty(\$GLOBALS['__composer_autoload_files']['second'])) {\n            \$GLOBALS['__composer_autoload_files']['second'] = true;\n            require __DIR__ . '/second.php';\n        }\n&#" "$P/vendor/composer/autoload_real.php" > "$P/second/composer/autoload_real.php"
cp "$P/vendor/composer/functions.php" "$P/second/composer/functions.php"
echo '<?php class ComposerStaticInitSecond { public static $files = array(); }' > "$P/second/composer/autoload_static.php"
echo '<?php function second() { return "second"; }' > "$P/second/composer/second.php"
cat > "$P/public/second.php" <<'PHP'
<?php
$loader = require __DIR__ . '/../second/autoload.php';
echo greeting(), ' ', second(), ' ', get_class($loader);
PHP
cat > "$P/public/both.php" <<'PHP'
<?php
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../second/autoload.php';
echo greeting(), ' ', second(), ' ', get_class(new Kernel());
PHP
echo ready > "$P/public/ready.txt"
printf 'QTEST_SECRET=\nQTEST_NAME=file\nQTEST_GIVEN=file\n' > "$P/.env"
export QTEST_GIVEN=process
# Names of a request in the environment of the process: never the request's.
export HTTPS=on HTTP_QTEST=process HTTP_HOST=process REMOTE_ADDR=process CONTENT_TYPE=process \
    REQUEST_URI=/process QUERY_STRING=process PATH_INFO=/process AUTH_TYPE=process PHP_AUTH_USER=process SERVER_NAME=process
cat > "$P/public/server.php" <<'PHP'
<?php echo json_encode(array_intersect_key($_SERVER, array_flip(array('QTEST_GIVEN', 'QTEST_LEFT', 'HTTPS', 'HTTP_QTEST', 'AUTH_TYPE', 'PHP_AUTH_USER', 'CONTENT_TYPE'))));
PHP
cat > "$P/public/env.php" <<'PHP'
<?php foreach (array('SECRET', 'NAME', 'GIVEN', 'EXTRA') as $n) echo '[', $_ENV["QTEST_$n"] ?? 'none', '/', getenv("QTEST_$n"), ']';
PHP
# Takes every loader away and leaves it so.
cat > "$P/public/unregister.php" <<'PHP'
<?php
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../second/autoload.php';
foreach (spl_autoload_functions() as $f) if (is_array($f) and $f[0] instanceof MiniLoader) spl_autoload_unregister($f);
echo class_exists('Other') ? 'there' : 'gone';
PHP
# Not Kernel, which the worker may have declared already.
for c in 1 2 3; do echo "<?php class Fresh$c {}" > "$P/src/Fresh$c.php"; done
echo '<?php class Other {}' > "$P/src/Other.php"
echo '<?php require __DIR__ . "/../vendor/autoload.php"; $c = "Fresh" . (int) $_GET["c"]; echo get_class(new $c);' > "$P/public/fresh.php"
# Nothing ever runs this one: that is said in the log.
echo '<?php return function () { echo "never"; };' > "$P/public/unrun.php"

U="http://127.0.0.1:$PORT"
get() { curl -s --max-time 20 -w ' %{http_code}' "$@" 2>/dev/null; }

php_env() { "$PHP" -r 'echo ini_get("variables_order");'; }

run() {
    local name="$1"; shift
    printf 'QTEST_SECRET=local\nQTEST_EXTRA=extra\n' > "$P/.env.local"
    echo "-- $name"
    "$PHP" "$WS/sbin/qbixserver.php" --root="$P/public" --port="$PORT" "$@" >"$TMP/server.log" 2>&1 </dev/null &
    SERVER=$!
    local up=0
    for _ in $(seq 1 100); do
        curl -s -o /dev/null --max-time 5 "$U/ready.txt" 2>/dev/null && { up=1; break; }
        sleep 0.2
    done
    [ "$up" = 1 ] || { bad "$name: the server did not start"; tail -5 "$TMP/server.log"; stop; return; }
    is "first request" "$(get "$U/index.php?n=1")" "hello GET 1 - 1 200"
    is "second request" "$(get "$U/index.php?n=2")" "hello GET 2 - 1 200"
    is "a POST" "$(get -d a=x "$U/index.php?n=3")" "hello POST 3 x 1 200"
    is "exit code 1 with a status of its own" "$(get "$U/index.php?fail=1")" "busy 503"
    is "an answer that is empty on purpose" "$(get "$U/index.php?nothing=1")" " 200"
    local bad100=0
    for i in $(seq 6 100); do [ "$(get "$U/index.php?n=$i")" = "hello GET $i - 1 200" ] || bad100=$((bad100+1)); done
    is "requests 6 to 100" "$bad100 wrong" "0 wrong"
    local wrong=0
    for i in $(seq 1 7); do
        [ "$(get "$U/second.php")" = "hello second MiniLoader 200" ] || wrong=$((wrong+1))
        [ "$(get "$U/index.php?n=$i")" = "hello GET $i - 1 200" ] || wrong=$((wrong+1))
        [ "$(get "$U/both.php")" = "hello second Kernel 200" ] || wrong=$((wrong+1))
    done
    is "two autoloaders with a package in common, 21 requests in turn" "$wrong wrong" "0 wrong"
    [ "$wrong" = 0 ] || get "$U/second.php" | head -c 300
    is "each request has a worker that lives" "$(grep -c 'died before answering' "$TMP/server.log")" "0"
    local env="local/local file/file process/process extra/extra  200" plain="[/][file/file][file/file][none/] 200"
    is "the application's own .env.local wins over .env" "$(get "$U/index.php?env=1"),$(get "$U/index.php?env=1")" "$env,$env"
    echo 'QTEST_SECRET=changed' > "$P/.env.local"
    is "a changed .env.local counts at once" "$(get "$U/index.php?env=1")" "changed/changed file/file process/process -/-  200"
    printf 'QTEST_SECRET=local\nQTEST_EXTRA=extra\n' > "$P/.env.local"
    case "$*" in *--project-root=none*) plain="[none/][none/][process/process][none/] 200";; esac
    case "$(php_env)" in *E*) ;; *) case "$*" in *--project-root=none*) plain="[none/][none/][none/process][none/] 200";; esac;; esac
    is "another script has the project's .env" "$(get "$U/env.php"),$(get "$U/index.php?env=1"),$(get "$U/env.php")" "$plain,$env,$plain"
    local host="127.0.0.1:$PORT"
    local names="process none none $host 127.0.0.1 none /index.php?server=1 server=1  none none 127.0.0.1 none  200"
    is "the process's variables, but none of a request's names" "$(get "$U/index.php?server=1")" "$names"
    is "nothing of it in another script" "$(get "$U/server.php")" "[] 200"
    is "nor in the next request" "$(get "$U/index.php?server=1")" "$names"
    is "a request's own values" "$(get -u me:x -H 'QTest: client' -H 'Content-Type: text/x' "$U/index.php?server=1")" \
        "process none client $host 127.0.0.1 text/x /index.php?server=1 server=1  none me 127.0.0.1 none  200"
    is "an uncaught error" "$(get -o /dev/null "$U/index.php?throw=1")" " 500"
    is "and the script after it" "$(get "$U/env.php")" "$plain"
    is "exit in a function" "$(get "$U/index.php?exit=1")" "left 200"
    is "and the script after it" "$(get "$U/env.php")" "$plain"
    is "a script that unregisters Composer's loaders" "$(get "$U/unregister.php")" "gone 200"
    is "and classes after it" "$(get "$U/fresh.php?c=1"),$(get "$U/index.php?n=7"),$(get "$U/both.php"),$(get "$U/fresh.php?c=2")" \
        "Fresh1 200,hello GET 7 - 1 200,hello second Kernel 200,Fresh2 200"
    is "still no worker has died" "$(grep -c 'died before answering' "$TMP/server.log")" "0"
    is "a path below the entry script" "$(get "$U/some/page?n=101")" "hello GET 101 - 1 200"
    grep -q 'index.php returned an object and printed nothing' "$TMP/server.log" \
        && bad "the log blames a script that ran" || ok "nothing in the log about a script that ran"
    is "a script nobody runs is empty" "$(get "$U/unrun.php")" " 200"
    sleep 0.3
    grep -q 'unrun.php returned an object and printed nothing' "$TMP/server.log" \
        && ok "and the log says so" || bad "and the log says so"
    stop
}

echo "=============================================="
echo " Qbix Server — entry scripts that return the application"
echo "=============================================="

echo '{"Q":{"webserver":{"forkPerRequest":true}}}' > "$TMP/fork.json"
run "one persistent worker" --workers=1
run "one persistent worker, --preset=symfony" --workers=1 --preset=symfony
run "a process per request" --workers=1 --config="$TMP/fork.json"
run "no project loaded, one persistent worker" --workers=1 --preset=symfony --project-root=none
run "no project loaded, a process per request" --workers=1 --project-root=none --config="$TMP/fork.json"

# Compiles an older version left on the disk: here those of the source as it
# is, which a server without the transform wrote. Without the JIT: with it PHP
# writes no such files.
echo "-- OPcache's files of an older version"
if "$PHP" -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.file_cache="$TMP" -r 'exit(($s = @opcache_get_status(false)) && $s["opcache_enabled"] ? 0 : 1);' 2>/dev/null; then
    # The directory is not the server's alone: a file that is no compile, and
    # the entry of a script the server has nothing to do with.
    mkdir "$TMP/opcache"
    echo keep > "$TMP/opcache/foreign"
    echo '<?php exit(0);' > "$TMP/other.php"
    touch -d '1 hour ago' "$TMP/other.php"
    "$PHP" -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.file_cache="$TMP/opcache" "$TMP/other.php"
    is "the entry of another script" "$(find "$TMP/opcache" -name 'other.php.bin' | wc -l | tr -d ' ')" "1"
    find "$P" -name '*.php' -exec touch -d '1 hour ago' {} +
    echo '{"Q":{"compat":{"skipSourceCodeTransform":true}}}' > "$TMP/skip.json"
    for config in "$TMP/skip.json" "$TMP/none.json"; do
        [ -f "$config" ] || echo '{}' > "$config"
        "$PHP" -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.file_cache="$TMP/opcache" "$WS/sbin/qbixserver.php" \
            --root="$P/public" --port="$PORT" --workers=1 --config="$config" >"$TMP/server.log" 2>&1 </dev/null &
        SERVER=$!
        for _ in $(seq 1 100); do
            curl -s -o /dev/null --max-time 5 "$U/ready.txt" 2>/dev/null && break
            sleep 0.2
        done
        answers="$(get "$U/index.php?n=1"),$(get "$U/index.php?n=2"),$(get "$U/index.php?n=3")"
        stop
        [ "$config" = "$TMP/skip.json" ] && is "written by a server without the transform" \
            "$(find "$TMP/opcache" -name 'index.php.bin' | wc -l | tr -d ' ')" "1"
    done
    is "the other script's entry and the foreign file are still there" \
        "$(find "$TMP/opcache" -name 'other.php.bin' -o -name foreign | wc -l | tr -d ' ')" "2"
    is "three requests after that" "$answers" "hello GET 1 - 1 200,hello GET 2 - 1 200,hello GET 3 - 1 200"
else
    echo "  skip  this PHP has no OPcache for the command line"
fi

echo
echo "  passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ] || exit 1
