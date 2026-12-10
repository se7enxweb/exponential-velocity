<?php

/**
 * Entry scripts that cannot run in a warm worker run in a fresh process, and
 * a document root of links runs the scripts it lists.
 *
 * The site is laid out as Exponential's installations sharing one copy of the
 * sources are: every script in the document root is a link into another
 * directory. The warm-up declares a function at the top level, as the
 * Exponential kernel does, and the SOAP-like and WebDAV-like scripts declare
 * it again, as index_soap.php and index_webdav.php do. Asserted, in both
 * worker modes:
 *
 *   - a listed script reached through a link runs, instead of the request
 *     going to the front controller (was: "kernel (20)" from index.php);
 *   - the SOAP-like script answers a text/xml POST from php://input, again
 *     and again, though it redeclares a function the warm-up declared;
 *   - the WebDAV-like script answers every WebDAV method, with PATH_INFO,
 *     its body, its status (207), its headers and each cookie;
 *   - both run in a process that is not the worker's, and the front
 *     controller still runs in the worker;
 *   - an unlisted script is not run, even if freshProcess lists it.
 *
 * Skipped where there is no php-cgi beside PHP_BINARY.
 *
 *   php tests/unit-fresh-process-scripts.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer/FreshProcess.php';

$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

if (!function_exists('pcntl_fork')) { printf("  skip  needs pcntl for the worker pool\n"); exit(0); }
if (Q_WebServer_FreshProcess::binary() === false) { printf("  skip  no php-cgi beside %s\n", PHP_BINARY); exit(0); }

$server = __DIR__ . '/../sbin/qbixserver.php';

function freePort()
{
	for ($i = 0; $i < 40; ++$i) {
		$p = 19100 + random_int(0, 1400);
		$probe = @stream_socket_server("tcp://127.0.0.1:$p", $e1, $e2);
		if ($probe) { fclose($probe); return $p; }
	}
	return 0;
}

/** One HTTP/1.1 request: array(status, headers (lower-case name => list), body). */
function request($port, $method, $path, $body = '', array $headers = array())
{
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	if (!$s) return array(0, array(), '');
	stream_set_timeout($s, 20);
	$headers += array('Host' => 'site.test');
	if ($body !== '' or in_array($method, array('POST', 'PUT'), true)) $headers['Content-Length'] = strlen($body);
	$lines = '';
	foreach ($headers as $n => $v) $lines .= "$n: $v\r\n";
	fwrite($s, "$method $path HTTP/1.1\r\n{$lines}Connection: close\r\n\r\n$body");
	$raw = '';
	while (!feof($s)) {
		$chunk = fread($s, 8192);
		if ($chunk === false or $chunk === '') {
			if (stream_get_meta_data($s)['timed_out']) break;
			continue;
		}
		$raw .= $chunk;
	}
	fclose($s);
	$split = strpos($raw, "\r\n\r\n");
	if ($split === false) return array(0, array(), $raw);
	$head = explode("\r\n", substr($raw, 0, $split));
	$status = (int) (explode(' ', array_shift($head))[1] ?? 0);
	$hs = array();
	foreach ($head as $line) {
		$c = strpos($line, ':');
		if ($c === false) continue;
		$hs[strtolower(trim(substr($line, 0, $c)))][] = trim(substr($line, $c + 1));
	}
	$b = substr($raw, $split + 4);
	if (stripos(implode(',', $hs['transfer-encoding'] ?? array()), 'chunked') !== false) {
		$out = '';
		while ($b !== '') {
			$nl = strpos($b, "\r\n");
			if ($nl === false) break;
			$len = hexdec(substr($b, 0, $nl));
			if ($len === 0) break;
			$out .= substr($b, $nl + 2, $len);
			$b = substr($b, $nl + 2 + $len + 2);
		}
		$b = $out;
	}
	return array($status, $hs, $b);
}

$soap = <<<'PHP'
<?php
// As index_soap.php: a function the warm-up has declared already.
function appUpdateDebugSettings() { return 'script'; }
$in = file_get_contents('php://input');
header('Content-Type: text/xml; charset=utf-8');
echo '<r method="' . $_SERVER['REQUEST_METHOD'] . '" pid="' . getmypid() . '" script="' . $_SERVER['SCRIPT_NAME']
	. '" self="' . $_SERVER['PHP_SELF'] . '" user="' . ($_SERVER['PHP_AUTH_USER'] ?? '') . '">'
	. htmlspecialchars($in) . '</r>';
PHP;

$dav = <<<'PHP'
<?php
function appUpdateDebugSettings() { return 'script'; }
$in = file_get_contents('php://input');
$m = $_SERVER['REQUEST_METHOD'];
if ($m === 'PROPFIND') header('HTTP/1.1 207 Multi-Status');
elseif ($m === 'MKCOL' or $m === 'PUT') http_response_code(201);
elseif ($m === 'DELETE') http_response_code(204);
header('DAV: 1, 2');
header('X-Depth: ' . ($_SERVER['HTTP_DEPTH'] ?? ''));
header('X-Destination: ' . ($_SERVER['HTTP_DESTINATION'] ?? ''));
setcookie('one', '1');
setcookie('two', '2');
if ($m !== 'DELETE') echo $m . '|' . ($_SERVER['PATH_INFO'] ?? '') . '|' . strlen($in) . '|' . md5($in) . '|' . getmypid();
PHP;

$files = array(
	'install/index.php'  => '<?php echo "front " . getmypid() . " " . appUpdateDebugSettings();',
	'install/soap.php'   => $soap,
	'install/dav.php'    => $dav,
	'install/tool.php'   => '<?php echo "tool";',
	'install/warmup.php' => '<?php function appUpdateDebugSettings() { return "warm"; }',
);

foreach (array(false, true) as $forkPerRequest) {
	$mode = $forkPerRequest ? 'fresh worker per request' : 'persistent workers';
	$base = sys_get_temp_dir() . DS . 'qbix-fresh-' . getmypid() . '-' . (int) $forkPerRequest;
	@mkdir($base . DS . 'install', 0700, true);
	@mkdir($base . DS . 'site', 0700, true);
	foreach ($files as $name => $content) file_put_contents($base . DS . $name, $content);
	foreach (array('index.php', 'soap.php', 'dav.php', 'tool.php') as $f) {
		@symlink($base . DS . 'install' . DS . $f, $base . DS . 'site' . DS . $f);
	}
	$config = array('Q' => array('webserver' => array(
		'forkPerRequest' => $forkPerRequest,
		'followSymlinks' => true,
		'warmup' => $base . DS . 'install' . DS . 'warmup.php',
		'scripts' => array('/index.php', '/soap.php', '/dav.php'),
		'freshProcess' => array('scripts' => array('/soap.php', '/dav.php', '/tool.php')),
	)));
	file_put_contents($base . DS . 'config.json', json_encode($config));
	$port = freePort();
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($server)
		. ' --config=' . escapeshellarg($base . DS . 'config.json')
		. ' --root=' . escapeshellarg($base . DS . 'site') . ' --host=127.0.0.1 --port=' . $port . ' --workers=2';
	$proc = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $base . '/log', 'w'),
		2 => array('file', $base . '/log', 'a')), $pipes);
	$up = false;
	for ($i = 0; $i < 60; ++$i) {
		$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1);
		if ($s) { fclose($s); $up = true; break; }
		usleep(500000);
	}
	if (!$up) {
		check("$mode: server listened", false, true);
		fwrite(STDERR, (string) @file_get_contents($base . '/log'));
	} else {
		list($st, , $front) = request($port, 'GET', '/');
		check("$mode: the front controller runs in the warm worker", array($st, (bool) preg_match('/^front \d+ warm$/', $front)), array(200, true));
		$frontPid = (int) (explode(' ', $front)[1] ?? 0);

		$xml = '<?xml version="1.0"?><Envelope><Body><fetchList/></Body></Envelope>';
		for ($i = 1; $i <= 3; ++$i) {
			list($st, $hs, $b) = request($port, 'POST', '/soap.php', $xml,
				array('Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => '"urn:x"', 'Authorization' => 'Basic ' . base64_encode('ann:pw')));
			check("$mode: SOAP POST #$i answered by the script", $st, 200);
			check("$mode: SOAP POST #$i read its body from php://input", strpos($b, htmlspecialchars($xml)) !== false, true);
			check("$mode: SOAP POST #$i has the CGI variables", strpos($b, 'method="POST"') !== false
				and strpos($b, 'script="/soap.php"') !== false and strpos($b, 'user="ann"') !== false, true);
			check("$mode: SOAP POST #$i Content-Type kept", $hs['content-type'][0] ?? null, 'text/xml; charset=utf-8');
			preg_match('/pid="(\d+)"/', $b, $pm);
			check("$mode: SOAP POST #$i not in the worker", isset($pm[1]) and (int) $pm[1] !== $frontPid, true);
		}

		$body = str_repeat('0123456789abcdef', 20000);   // 320 KB, more than a pipe holds
		$methods = array(
			'PROPFIND' => array(207, '<propfind/>', array('Depth' => '1', 'Content-Type' => 'text/xml')),
			'PROPPATCH' => array(200, '<propertyupdate/>', array('Content-Type' => 'text/xml')),
			'MKCOL' => array(201, '', array()),
			'PUT' => array(201, $body, array('Content-Type' => 'application/octet-stream')),
			'COPY' => array(200, '', array('Destination' => 'http://site.test/dav.php/site/b')),
			'MOVE' => array(200, '', array('Destination' => 'http://site.test/dav.php/site/c')),
			'LOCK' => array(200, '<lockinfo/>', array('Content-Type' => 'text/xml', 'Timeout' => 'Second-60')),
			'UNLOCK' => array(200, '', array('Lock-Token' => '<opaquelocktoken:x>')),
			'OPTIONS' => array(200, '', array()),
			'DELETE' => array(204, '', array()),
			'GET' => array(200, '', array()),
		);
		foreach ($methods as $m => $spec) {
			list($want, $in, $hdrs) = $spec;
			list($st, $hs, $b) = request($port, $m, '/dav.php/site/Folder', $in, $hdrs);
			check("$mode: $m answered with its status", $st, $want);
			check("$mode: $m DAV header", $hs['dav'][0] ?? null, '1, 2');
			check("$mode: $m each cookie its own line", $hs['set-cookie'] ?? null, array('one=1', 'two=2'));
			if ($m === 'DELETE') continue;
			$parts = explode('|', $b);
			check("$mode: $m method and PATH_INFO", array($parts[0] ?? null, $parts[1] ?? null), array($m, '/site/Folder'));
			check("$mode: $m body whole", array((int) ($parts[2] ?? -1), $parts[3] ?? null), array(strlen($in), md5($in)));
			check("$mode: $m not in the worker", (int) ($parts[4] ?? 0) !== $frontPid and (int) ($parts[4] ?? 0) > 0, true);
			if (isset($hdrs['Depth'])) check("$mode: $m Depth reached the script", $hs['x-depth'][0] ?? null, '1');
			if (isset($hdrs['Destination'])) check("$mode: $m Destination reached the script", $hs['x-destination'][0] ?? null, $hdrs['Destination']);
		}

		list($st, , $b) = request($port, 'GET', '/tool.php');
		check("$mode: a script freshProcess lists but scripts does not is not run", $b !== 'tool', true);

		list($st, , $front) = request($port, 'GET', '/');
		check("$mode: the front controller still runs in a warm worker afterwards", (bool) preg_match('/^front \d+ warm$/', $front), true);
	}

	$stat = @proc_get_status($proc);
	if ($stat and !empty($stat['running'])) {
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
	if ($fail and getenv('KEEP_TMP')) { echo "  kept $base\n"; continue; }
	foreach (array('index.php', 'soap.php', 'dav.php', 'tool.php') as $f) @unlink($base . DS . 'site' . DS . $f);
	foreach (array_keys($files) as $f) @unlink($base . DS . $f);
	@unlink($base . DS . 'config.json');
	@unlink($base . DS . 'log');
	@rmdir($base . DS . 'site');
	@rmdir($base . DS . 'install');
	@rmdir($base);
}

printf("%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
