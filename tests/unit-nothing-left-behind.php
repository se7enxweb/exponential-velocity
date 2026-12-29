<?php
/**
 * What one request sets, the next one does not find.
 *
 * Without fork the pages of handlers/ run in reused worker processes, as PHP scripts
 * do, and without a pool in the server's own, one after the other. Each part here is set by
 * one page; after it another page, asked over a connection of its own, tells what
 * it finds. The same for reused workers where there is fork.
 *
 * Run: php tests/unit-nothing-left-behind.php
 *   QBIX_PLATFORM_DIR=/path/to/Platform/platform php tests/unit-nothing-left-behind.php    with the Platform too
 */
require __DIR__ . '/fixtures/race-harness.php';

list($base, $root) = rh_setup('nothing-left');
mkdir("$base/ini");
file_put_contents("$base/ini/no-fork.ini", "disable_functions=pcntl_fork\n");
// Without workers either, as there is no way to start one.
@mkdir("$base/ini/none");
file_put_contents("$base/ini/none/none.ini", "disable_functions=pcntl_fork,proc_open\n");

$parts = array(
	'a status' => 'http_response_code(418);',
	'a status of Q_Response' => 'Q_Response::code(418);',
	'the stream flag' => 'header("Content-Type: text/event-stream");',
	'a header' => 'header("X-Who: FIRST");',
	'a header of Q_Response' => 'Q_Response::header("X-Who: FIRST");',
	'a cookie' => 'setcookie("who", "FIRST");',
	'a cookie in a header' => 'header("Set-Cookie: who=FIRST");',
	'a cookie of Q_Response' => 'Q_Response::setCookie("who", "FIRST");',
	'a cookie in a header of Q_Response' => 'Q_Response::header("Set-Cookie: who=FIRST");',
	'a redirect' => 'Q_Response::redirect("/FIRST");',
	'a session' => 'session_save_path(sys_get_temp_dir()); session_start(); $_SESSION["who"] = "FIRST";',
	'session data' => '$_SESSION["who"] = "FIRST";',
	'an error of Q_Response' => 'Q_Response::addError(new Exception("FIRST"));',
	'an error handler' => 'set_error_handler(function () { echo "FIRST"; return true; });',
	'an exception handler' => 'set_exception_handler(function () { echo "FIRST"; });',
	'output buffers' => 'ob_start(); ob_start(); echo "FIRST";',
	'a shutdown function' => 'register_shutdown_function(function () { echo "FIRST"; });',
	'an ini value' => 'ini_set("precision", "5");',
	'the environment' => 'putenv("WHO=FIRST");',
	'the directory' => 'chdir("/");',
	'the superglobals' => '$_GET["who"] = $_POST["who"] = $_COOKIE["who"] = $_REQUEST["who"] = $_SERVER["WHO"] = "FIRST"; $_FILES["who"] = array(1);',
	'the body' => 'file_get_contents("php://input");',
	'an error that was silenced' => '@trigger_error("FIRST", E_USER_NOTICE);',
	'the level of errors' => 'error_reporting(0);',
	'the time zone' => 'date_default_timezone_set("Asia/Tokyo");',
	'the locale' => 'setlocale(LC_TIME, "C.UTF-8", "C.utf8", "en_US.UTF-8", "POSIX");',
	'the umask' => 'umask(0111);',
	'the character set' => 'if (function_exists("mb_internal_encoding")) mb_internal_encoding("ISO-8859-1");',
	'errors of libxml' => 'if (function_exists("libxml_use_internal_errors")) { libxml_use_internal_errors(true); simplexml_load_string("<FIRST"); }',
	'$_ENV' => '$_ENV["WHO"] = "FIRST";',
);
// The application's own; without a pool these stay (docs/routing.md).
$own = array(
	'a global' => '$GLOBALS["who"] = "FIRST";',
	'a static property' => 'Mine::$who = "FIRST";',
);
$read = <<<'E'
$o = array('session' => session_status(), 'id' => session_id(), 'data' => $_SESSION ?? null,
	'errors' => count((array) Q_Response::getErrors()), 'redirected' => empty(Q_Response::$redirected),
	'cookies' => empty(Q_Response::$cookies), 'code' => http_response_code(), 'buffers' => ob_get_level(),
	'precision' => ini_get('precision'), 'env' => array(getenv('WHO'), $_ENV['WHO'] ?? null), 'dir' => getcwd(),
	'vars' => array($_GET, $_POST, $_COOKIE, $_REQUEST, $_SERVER['WHO'] ?? null, $_SERVER['HTTP_X_FROM'] ?? null, $_FILES),
	'own' => array($GLOBALS['who'] ?? null, Mine::$who),
	'input' => method_exists('Q_Request', 'input') ? Q_Request::input() : null,
	'body' => file_get_contents('php://input'), 'raw' => (string) ($GLOBALS['HTTP_RAW_POST_DATA'] ?? ''),
	'from' => function_exists('getallheaders') ? (getallheaders()['X-From'] ?? null) : null, 'list' => headers_list(),
	'level' => error_reporting(), 'zone' => date_default_timezone_get(), 'locale' => setlocale(LC_ALL, 0), 'umask' => umask(),
	'charset' => function_exists('mb_internal_encoding') ? mb_internal_encoding() : null,
	'libxml' => function_exists('libxml_get_errors') ? array(count(libxml_get_errors()), libxml_use_internal_errors()) : null);
$h = set_error_handler(function () { return true; }); restore_error_handler();
$o['handler'] = is_object($h) ? 'closure' : $h;
$h = set_exception_handler(null); restore_exception_handler();
$o['exceptions'] = $h instanceof Closure ? (new ReflectionFunction($h))->getFileName() : null;
echo json_encode($o);
E;
$write = function ($name, $code) use ($base, $root) {
	@mkdir("$base/handlers/t/$name", 0777, true);
	$code = "require_once '$base/mine.php'; $code";
	file_put_contents("$base/handlers/t/$name/post.php", "<?php function t_{$name}_post(&\$p, &\$r) { $code }");
	file_put_contents("$base/handlers/t/$name/get.php", "<?php function t_{$name}_get(&\$p, &\$r) { $code }");
	file_put_contents("$root/$name.php", "<?php $code");
};
file_put_contents("$base/mine.php", '<?php class Mine { public static $who; }');
$write('read', $read);
$names = array();
foreach ($parts + $own as $what => $code) $write($names[$what] = 'p' . count($names), $code);

// All of them in one page, for the Platform, where only fallback.handler names one.
$cases = '';
foreach ($parts + $own as $what => $code) $cases .= "case '{$names[$what]}': $code return;\n";
$write('any', 'switch (substr($_SERVER["REQUEST_URI"], 5, strcspn($_SERVER["REQUEST_URI"], "?", 5))) { ' . $cases . '} ' . $read);

$ask = function ($path, $first = false) use (&$port) {
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	if (!$s) return 'no server';
	stream_set_timeout($s, 10);
	fwrite($s, $first
		? "POST $path?q=FIRST HTTP/1.1\r\nHost: x\r\nX-From: FIRST\r\nCookie: c=FIRST\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: 7\r\nConnection: close\r\n\r\nb=FIRST"
		: "GET $path HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
	$r = explode("\r\n\r\n", (string) stream_get_contents($s), 2) + array('', '');
	$head = preg_grep('/^(?:date|etag|last-modified|content-length):/i', explode("\r\n", $r[0]), PREG_GREP_INVERT);
	return array(array_values($head), json_decode($r[1], true) ?? $r[1]);
};
/** What differs, by name. */
$other = function ($now, $clean) {
	if (!is_array($now) or !is_array($now[1])) return $now;
	$d = array();
	if ($now[0] !== $clean[0]) $d['head'] = array_values(array_diff($now[0], $clean[0]));
	foreach ($now[1] as $k => $v) if ($v !== $clean[1][$k]) $d[$k] = $v;
	return $d;
};

$ways = array(
	'a page, no fork, no pool' => array('/t/%s', $parts, false, array()),
	'a page, no fork, no pool, no transform' => array('/t/%s', $parts, false, array('compat' => array('skipSourceCodeTransform' => true))),
	'a page, no fork' => array('/t/%s', $parts + $own, false, array()),
	'a script, no fork' => array('/%s.php', $parts + $own, false, array()),
	'a script in a reused worker' => array('/%s.php', $parts + $own, true, array()),
	'a page, no fork, no pool, --app' => array('/t/%s', $parts, false, array()),
	'a page, no fork, --app' => array('/t/%s', $parts + $own, false, array()),
);
$n = 0;
$platform = getenv('QBIX_PLATFORM_DIR');
if ($platform) {
	$app = "$base/app";
	shell_exec('bash ' . escapeshellarg(__DIR__ . '/fixtures/make-app.sh') . ' ' . escapeshellarg($platform) . ' ' . escapeshellarg($app) . ' 2>&1');
	foreach (array('index', 'action') as $f) unlink("$app/web/$f.php");
	shell_exec('cp -r ' . escapeshellarg("$base/handlers/t") . ' ' . escapeshellarg("$app/handlers/t"));
	foreach (array(', no pool' => $parts, '' => $parts + $own) as $pool => $p) {
		$ways["a page, no fork$pool, Platform"] = array('/any/%s', $p, false, array('webserver' => array('fallback' => array('handler' => 't/any'))));
	}
} else rh_note('no QBIX_PLATFORM_DIR: the Platform not run');
foreach ($ways as $how => list($path, $what, $fork, $settings)) {
	if ($fork and !function_exists('pcntl_fork')) continue;
	if (!$fork) putenv('PHP_INI_SCAN_DIR=' . PHP_CONFIG_FILE_SCAN_DIR . ":$base/ini" . (strpos($how, 'no pool') ? '/none' : ''));
	$GLOBALS['rh_extra_args'] = strpos($how, 'Platform') ? array("--app=$app") : (strpos($how, '--app') ? array("--app=$base") : array());
	$port = rh_start($name = 'left' . (++$n), array('Q' => $settings + array('routes' => array('$module/$action' => new stdClass))), strpos($how, 'no pool') ? 0 : 1);
	putenv('PHP_INI_SCAN_DIR');
	$ask(sprintf($path, 'read'));
	$clean = $ask(sprintf($path, 'read'));
	check("$how: tells what it finds", is_array($clean[1] ?? null), true);
	foreach ($what as $part => $_) {
		$ask(sprintf($path, $names[$part]), true);
		$now = $ask(sprintf($path, 'read'));
		check("$how: $part is gone", $other($now, $clean), array());
		$clean = $now;   // so that each part is named once
	}
	rh_stop($GLOBALS['rh']['servers'][$name]);
}
rh_finish();
