<?php

/**
 * The optional uopz compat mode (Q.compat.mode "uopz", --compat-mode=uopz,
 * VELOCITY_COMPAT_MODE=uopz).
 *
 * With the uopz extension loaded, header(), setcookie(), http_response_code(),
 * session_start(), exit and die are replaced in place instead of through the
 * file:// wrapper and the source transform. Asserted against a real server
 * with two persistent workers, from code in an INCLUDED file:
 *
 *   - header(), setcookie(), http_response_code() reach the response;
 *   - session_start() sends the session cookie and keeps $_SESSION;
 *   - exit and die end the request with what was printed, never the worker;
 *   - the file:// wrapper is not registered;
 *   - asked for without the extension, the server warns and falls back to
 *     the wrapper, which still works.
 *
 * Needs a uopz.so built for this PHP: VELOCITY_UOPZ_SO, else
 * /opt/exponential-velocity-uopz/<major.minor>/uopz.so. Skipped without one.
 *
 *   php tests/unit-compat-uopz-mode.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);

$pass = 0;
$fail = 0;

function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}

if (!function_exists('pcntl_fork')) { printf("  skip  needs pcntl for the worker pool\n"); exit(0); }
if (PHP_VERSION_ID < 80400) { printf("  skip  uopz mode hooks exit(), a function since PHP 8.4\n"); exit(0); }
$so = getenv('VELOCITY_UOPZ_SO') ?: '/opt/exponential-velocity-uopz/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '/uopz.so';
if (!is_file($so)) { printf("  skip  no uopz.so at %s\n", $so); exit(0); }

$server = __DIR__ . '/../sbin/qbixserver.php';
$base = sys_get_temp_dir() . DS . 'qbix-uopz-' . getmypid();
$root = $base . DS . 'web';
@mkdir($root, 0700, true);
@mkdir($base . DS . 'sess', 0700, true);

// Everything that needs the compat layer lives in an included file.
file_put_contents($root . DS . 'lib.php', '<?php
function probe_headers()
{
	header("X-Probe: yes");
	setcookie("probe", "c1", 0, "/");
	http_response_code(201);
	echo "HEADERS";
}
function probe_session()
{
	session_start();
	$_SESSION["n"] = ($_SESSION["n"] ?? 0) + 1;
	echo "N=" . $_SESSION["n"];
}
function probe_exit()
{
	header("X-Before-Exit: 1");
	echo "BYE";
	exit;
	echo "NOT-REACHED";
}
function probe_die()
{
	die("DIED");
}
function probe_exit_code()
{
	http_response_code(404);
	echo "GONE";
	exit(3);
}
// Callbacks only their own class may call, as Monolog StreamHandler hands set_error_handler() its private
// customErrorHandler: the shims call the native functions from Q_WebServer_Compat (v0.0.4.87 threw a TypeError).
class PrivateCallbacks
{
	public $seen = array();
	public static $s = "";
	function errorViaPrivate()
	{
		set_error_handler(array($this, "onError"));
		trigger_error("probe", E_USER_WARNING);
		restore_error_handler();
		return implode(",", $this->seen);
	}
	private function onError($no, $str) { $this->seen[] = "err:" . $str; return true; }
	function autoloadViaPrivate()
	{
		$ok = spl_autoload_register(array($this, "load"));
		class_exists("UopzProbeAutoloaded" . mt_rand(), true);
		$un = spl_autoload_unregister(array($this, "load"));
		return ($ok ? "reg" : "noreg") . "," . implode(",", $this->seen) . "," . ($un ? "unreg" : "nounreg");
	}
	private function load($c) { $this->seen[] = "load"; }
	static function staticViaString()
	{
		set_error_handler("PrivateCallbacks::onStatic");
		trigger_error("s", E_USER_NOTICE);
		restore_error_handler();
		return self::$s;
	}
	private static function onStatic($n, $m) { self::$s = "static:" . $m; return true; }
	function exceptionViaPrivate()
	{
		set_exception_handler(array($this, "onException"));
		restore_exception_handler();
		return "exc";
	}
	private function onException($e) {}
	function shutdownViaPrivate($file)
	{
		register_shutdown_function(array($this, "atEnd"), $file);
		return "registered";
	}
	private function atEnd($file) { file_put_contents($file, "shutdown-ran"); }
}
');
file_put_contents($root . DS . 'index.php', '<?php
require __DIR__ . "/lib.php";
$a = $_GET["a"] ?? "";
if ($a === "headers") { probe_headers(); return; }
if ($a === "session") { probe_session(); return; }
if ($a === "exit") { probe_exit(); return; }
if ($a === "die") { probe_die(); echo "NOT-REACHED"; return; }
if ($a === "exitcode") { probe_exit_code(); return; }
if ($a === "private") { $p = new PrivateCallbacks(); echo $p->errorViaPrivate(), "|", (new PrivateCallbacks())->autoloadViaPrivate(), "|", PrivateCallbacks::staticViaString(), "|", $p->exceptionViaPrivate(); return; }
if ($a === "shutdown") { @unlink(__DIR__ . "/shutdown.txt"); echo (new PrivateCallbacks())->shutdownViaPrivate(__DIR__ . "/shutdown.txt"); return; }
if ($a === "mode") {
	echo Q_WebServer_Compat::mode(), " wrapper=", Q_WebServer_Compat::wrapperInstalled() ? "yes" : "no",
		" uopz=", extension_loaded("uopz") ? "yes" : "no", " pid=", getmypid();
	return;
}
echo "INDEX";
');

file_put_contents($base . DS . 'config.json', json_encode(array('Q' => array(
	'compat' => array('skipSourceCodeTransform' => false),
	'session' => array('savePath' => $base . DS . 'sess'),
))));

$procs = array();
register_shutdown_function(function () use ($base, $root, &$procs) {
	foreach ($procs as $proc) {
		$st = @proc_get_status($proc);
		if ($st and !empty($st['running'])) {
			@proc_terminate($proc, 15);
			for ($i = 0; $i < 40; ++$i) {
				$now = @proc_get_status($proc);
				if (!$now or empty($now['running'])) break;
				usleep(250000);
			}
			$now = @proc_get_status($proc);
			if ($now and !empty($now['running'])) @proc_terminate($proc, 9);
		}
		@proc_close($proc);
	}
	foreach (glob($base . '/sess/*') ?: array() as $f) @unlink($f);
	foreach (array($root . '/index.php', $root . '/lib.php', $base . '/config.json',
		$base . '/log-uopz', $base . '/log-fallback', $root . '/shutdown.txt') as $f) @unlink($f);
	@rmdir($base . '/sess'); @rmdir($root); @rmdir($base);
});

function free_port()
{
	for ($i = 0; $i < 40; ++$i) {
		$p = 20400 + random_int(0, 600);
		$probe = @stream_socket_server("tcp://127.0.0.1:$p", $e1, $e2);
		if ($probe) { fclose($probe); return $p; }
	}
	return 0;
}

function start_server($phpArgs, $log, &$procs)
{
	global $server, $base, $root;
	$port = free_port();
	if (!$port) return 0;
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . $phpArgs . ' ' . escapeshellarg($server)
		. ' --config=' . escapeshellarg($base . DS . 'config.json')
		. ' --root=' . escapeshellarg($root) . ' --port=' . $port . ' --workers=2 --compat-mode=uopz';
	$proc = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'),
		1 => array('file', $log, 'w'), 2 => array('file', $log, 'a')), $pipes);
	if (!is_resource($proc)) return 0;
	$procs[] = $proc;
	for ($i = 0; $i < 60; ++$i) {
		$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1);
		if ($s) { fclose($s); return $port; }
		usleep(500000);
	}
	return 0;
}

/** @return array status, headers (lowercased name => list of values), body */
function fetch($path, $port, $cookie = '')
{
	$opts = array('ignore_errors' => true, 'timeout' => 10, 'follow_location' => 0);
	if ($cookie !== '') $opts['header'] = "Cookie: $cookie\r\n";
	$body = @file_get_contents("http://127.0.0.1:$port" . $path, false, stream_context_create(array('http' => $opts)));
	$status = 0;
	$headers = array();
	foreach ($http_response_header ?? array() as $h) {
		if (strpos($h, 'HTTP/') === 0) { $status = (int) (explode(' ', $h)[1] ?? 0); continue; }
		if (strpos($h, ':') === false) continue;
		list($k, $v) = explode(':', $h, 2);
		$headers[strtolower(trim($k))][] = trim($v);
	}
	return array($status, $headers, (string) $body);
}

function run_cases($port, $label)
{
	list($st, $h, $body) = fetch('/index.php?a=headers', $port);
	check("$label: header() from an included file", $h['x-probe'][0] ?? null, 'yes');
	check("$label: http_response_code() sets the status", $st, 201);
	$cookies = implode("\n", $h['set-cookie'] ?? array());
	check("$label: setcookie() sends Set-Cookie", strpos($cookies, 'probe=c1') !== false, true);
	check("$label: the body", trim($body), 'HEADERS');

	list($st, $h, $body) = fetch('/index.php?a=session', $port);
	$sid = '';
	foreach ($h['set-cookie'] ?? array() as $c) {
		if (preg_match('/^(PHPSESSID|[A-Za-z0-9_]+)=([^;]+)/', $c, $m) and $m[1] !== 'probe') { $sid = $m[1] . '=' . $m[2]; }
	}
	check("$label: session_start() sends a session cookie", $sid !== '', true);
	check("$label: first session request", trim($body), 'N=1');
	list($st, $h, $body) = fetch('/index.php?a=session', $port, $sid);
	check("$label: the session is kept across requests", trim($body), 'N=2');

	for ($i = 0; $i < 4; ++$i) {
		list($st, $h, $body) = fetch('/index.php?a=exit', $port);
		check("$label: exit ends the request, not the worker (#$i)", $st . ' ' . trim($body), '200 BYE');
		check("$label: a header set before exit stands (#$i)", $h['x-before-exit'][0] ?? null, '1');
		list($st, $h, $body) = fetch('/index.php?a=die', $port);
		check("$label: die(\"msg\") prints and ends the request (#$i)", $st . ' ' . trim($body), '200 DIED');
	}
	list($st, $h, $body) = fetch('/index.php?a=exitcode', $port);
	check("$label: exit(3) after http_response_code(404)", $st . ' ' . trim($body), '404 GONE');
	for ($i = 0; $i < 3; ++$i) {
		list($st, $h, $body) = fetch('/index.php?a=private', $port);
		check("$label: private-method callbacks: error handler, autoloader (unregistered), Class::private, exception handler (#$i)",
			$st . ' ' . trim($body), '200 err:probe|reg,load,unreg|static:s|exc');
	}
	global $root;
	@unlink($root . '/shutdown.txt');
	list($st, $h, $body) = fetch('/index.php?a=shutdown', $port);
	check("$label: a private-method shutdown function is registered", $st . ' ' . trim($body), '200 registered');
	for ($i = 0; $i < 300 && !@filesize($root . '/shutdown.txt'); ++$i) { usleep(100000); clearstatcache(); }
	check("$label: ...and runs at the end of the request", (string) @file_get_contents($root . '/shutdown.txt'), 'shutdown-ran');
	list($st, $h, $body) = fetch('/index.php', $port);
	check("$label: ordinary requests still work afterwards", $st . ' ' . trim($body), '200 INDEX');
}

// ── uopz mode ───────────────────────────────────────────────────

$port = start_server('-d extension=' . escapeshellarg($so) . ' -d uopz.exit=0', $base . '/log-uopz', $procs);
if (!$port) { fwrite(STDERR, "  FAIL - uopz server never listened\n" . @file_get_contents($base . '/log-uopz')); exit(1); }
list($st, $h, $body) = fetch('/index.php?a=mode', $port);
if (strpos($body, 'uopz=yes') === false) {
	printf("  skip  %s does not load in this PHP (%s)\n", $so, substr(trim($body), 0, 300));
	exit(0);
}
check('uopz mode is in effect', (bool) preg_match('/^uopz wrapper=no uopz=yes/', trim($body)), true);
run_cases($port, 'uopz');
list($st, $h, $body2) = fetch('/index.php?a=mode', $port);
check('uopz: the workers survived every exit (still answering)', $st, 200);

// ── Fallback: asked for, not loaded ─────────────────────────────

$port2 = start_server('', $base . '/log-fallback', $procs);
if (!$port2) { fwrite(STDERR, "  FAIL - fallback server never listened\n"); exit(1); }
list($st, $h, $body) = fetch('/index.php?a=mode', $port2);
check('without the extension: falls back to the wrapper', (bool) preg_match('/^wrapper wrapper=yes uopz=no/', trim($body)), true);
check('...and says so in the log', strpos((string) @file_get_contents($base . '/log-fallback'),
	'mode uopz was requested but the uopz extension is not loaded') !== false, true);
run_cases($port2, 'fallback');

// ── The default is unchanged ────────────────────────────────────

$compat = file_get_contents(__DIR__ . '/../src/Q/WebServer/Compat.php');
check('the default mode is the wrapper',
	(bool) preg_match("/\\\$env : 'wrapper'\\);/", $compat), true);

if ($fail) {
	printf("\n  FAIL - %d of %d case(s)\n", $fail, $pass + $fail);
	foreach (array('log-uopz', 'log-fallback') as $l) {
		printf("  %s:\n", $l);
		foreach (array_slice(explode("\n", (string) @file_get_contents("$base/$l")), -15) as $line) printf("    %s\n", $line);
	}
	exit(1);
}
printf("  PASS - %d case(s)\n", $pass);
