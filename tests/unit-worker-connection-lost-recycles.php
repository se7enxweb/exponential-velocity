<?php

/**
 * A persistent worker whose connection broke is replaced, instead of failing
 * every request it serves from then on.
 *
 * A worker keeps what its requests leave in the process. When a database
 * connection it kept is ended by the server (overload, restart, failover, an
 * administrator's kill), the next request fails on the dead handle -- and so
 * did every later one on that worker, until someone restarted the server. On
 * a site with four workers that is enough 500s to trip the host's fallback.
 *
 * Asserted against a real server with one worker, so every request lands on
 * the same process. "Broken" is a mark the test page leaves for its own
 * process id, so it lasts as long as the process and no longer, exactly as a
 * dead connection held by the worker does:
 *
 *   - an uncaught exception whose message says the connection is gone
 *     (libpq's "no connection to the server", MySQL's "server has gone away")
 *     is answered 500 and the worker is replaced at once: the next request is
 *     200 from another process;
 *   - a worker that keeps answering 500 for a reason the server cannot read
 *     is replaced after Q.webserver.recycleAfterErrors of them in a row;
 *     503 does not count, a good answer starts the count again, 0 turns it off;
 *   - an exception that does not say so (a bug in a page) leaves the worker.
 *
 *   php tests/unit-worker-connection-lost-recycles.php
 */

require_once __DIR__ . '/fixtures/eventually.php';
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

$serverScript = __DIR__ . '/../sbin/qbixserver.php';
$base = sys_get_temp_dir() . DS . 'qbix-connlost-' . getmypid();
$root = $base . DS . 'web';
@mkdir($root, 0700, true);

file_put_contents($root . DS . 'index.php', '<?php
$a = isset($_GET["a"]) ? $_GET["a"] : "";
$mark = ' . var_export($base, true) . ' . "/broken-" . getmypid();
if ($a === "break" or $a === "silent") { file_put_contents($mark, $a); echo "MARKED ", getmypid(); return; }
if ($a === "busy") { http_response_code(503); echo "BUSY ", getmypid(); return; }
if ($a === "bug") { throw new LogicException("a page with a bug"); }
if (is_file($mark)) {
	if (file_get_contents($mark) === "break") {
		$inner = new PDOException("SQLSTATE[HY000]: General error: 7 no connection to the server");
		throw new Exception("dfs/postgresql DB error: HY000: the query failed", 0, $inner);
	}
	http_response_code(500);
	echo "DB ERROR ", getmypid();
	return;
}
echo "PID ", getmypid();
');

$servers = array();
register_shutdown_function(function () use (&$servers, $base, $root) {
	foreach ($servers as $proc) {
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
	foreach (glob($base . '/*') ?: array() as $f) if (is_file($f)) @unlink($f);
	@unlink($root . '/index.php'); @rmdir($root); @rmdir($base);
});

function freePort()
{
	for ($i = 0; $i < 40; ++$i) {
		$p = 21000 + random_int(0, 600);
		$probe = @stream_socket_server("tcp://127.0.0.1:$p", $e1, $e2);
		if ($probe) { fclose($probe); return $p; }
	}
	return 0;
}

function startServer($name, $config, &$servers)
{
	global $serverScript, $base, $root;
	$port = freePort();
	if (!$port) { fwrite(STDERR, "  FAIL - no free port\n"); exit(1); }
	file_put_contents("$base/$name.json", json_encode($config));
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($serverScript)
		. ' --config=' . escapeshellarg("$base/$name.json")
		. ' --root=' . escapeshellarg($root) . ' --port=' . $port . ' --workers=1'
		. ' --pid=' . escapeshellarg("$base/$name.pid");
	$proc = proc_open($cmd, array(
		0 => array('file', '/dev/null', 'r'),
		1 => array('file', "$base/$name.log", 'w'),
		2 => array('file', "$base/$name.log", 'a'),
	), $pipes);
	if (!is_resource($proc)) { fwrite(STDERR, "  FAIL - could not start\n"); exit(1); }
	$servers[] = $proc;
	for ($i = 0; $i < 60; ++$i) {
		$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1);
		if ($s) { fclose($s); return $port; }
		usleep(500000);
	}
	fwrite(STDERR, "  FAIL - $name never listened\n" . @file_get_contents("$base/$name.log"));
	exit(1);
}

function fetch($path, $port)
{
	$ctx = stream_context_create(array('http' => array('ignore_errors' => true, 'timeout' => 15)));
	$body = @file_get_contents("http://127.0.0.1:$port" . $path, false, $ctx);
	$status = 0;
	foreach ($http_response_header ?? array() as $h) {
		if (strpos($h, 'HTTP/') === 0) { $bits = explode(' ', $h); $status = (int) ($bits[1] ?? 0); }
	}
	return array($status, (string) $body);
}

function pidOf($body)
{
	return preg_match('/(\d+)\s*$/', $body, $m) ? (int) $m[1] : 0;
}

// -- A lost connection: replaced after the request that found it --

$port = startServer('lost', array('Q' => array('webserver' => array('recycleAfterErrors' => 0))), $servers);
list($st, $b) = fetch('/index.php', $port);
check('a healthy worker answers', $st, 200);
$first = pidOf($b);
list($st, $b) = fetch('/index.php?a=bug', $port);
check('a page with a bug answers 500', $st, 500);
list($st, $b) = fetch('/index.php', $port);
check('...and leaves the worker in place', pidOf($b), $first);
fetch('/index.php?a=break', $port);
list($st, $b) = fetch('/index.php', $port);
check('the request that finds the connection gone answers 500', $st, 500);
list($st, $b) = fetch('/index.php', $port);
check('the next request is answered', $st, 200);
check('...by a fresh worker', pidOf($b) !== $first && pidOf($b) > 0, true);
check('the log says why the worker was replaced', eventually(function () use ($base) { return strpos((string) @file_get_contents("$base/lost.log"), 'connection lost: SQLSTATE[HY000]: General error: 7 no connection to the server') !== false; }), true);

// -- Server errors in a row --

$port = startServer('run', array('Q' => array('webserver' => array('recycleAfterErrors' => 3))), $servers);
list(, $b) = fetch('/index.php', $port);
$first = pidOf($b);
fetch('/index.php?a=silent', $port);
$st1 = fetch('/index.php', $port)[0];
$st2 = fetch('/index.php', $port)[0];
list($st, $b) = fetch('/index.php?a=busy', $port);
check('503 is answered by the same worker', pidOf($b), $first);
list($st3, $b) = fetch('/index.php', $port);
check('two 500s, a 503, a third 500', array($st1, $st2, $st3, pidOf($b)), array(500, 500, 500, $first));
list($st, $b) = fetch('/index.php', $port);
check('after the third 500 in a row a fresh worker answers', array($st, pidOf($b) !== $first), array(200, true));

// A good answer starts the count again.
$second = pidOf($b);
fetch('/index.php?a=busy', $port);
check('a 500 then a good answer then two 500s', array(
	fetch('/index.php?a=bug', $port)[0], fetch('/index.php', $port)[0],
	fetch('/index.php?a=bug', $port)[0], fetch('/index.php?a=bug', $port)[0]), array(500, 200, 500, 500));
list(, $b) = fetch('/index.php', $port);
check('...leave the worker in place', pidOf($b), $second);

// -- Off --

$port = startServer('off', array('Q' => array('webserver' => array('recycleAfterErrors' => 0))), $servers);
list(, $b) = fetch('/index.php', $port);
$first = pidOf($b);
fetch('/index.php?a=silent', $port);
$bad = 0;
for ($i = 0; $i < 8; ++$i) if (fetch('/index.php', $port)[0] === 500) ++$bad;
check('recycleAfterErrors 0: the worker is kept, as before', $bad, 8);

printf("%s  %d passed, %d failed  (%s)\n", $fail ? 'FAIL' : 'PASS', $pass, $fail, basename(__FILE__));
exit($fail ? 1 : 0);
