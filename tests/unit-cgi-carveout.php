<?php

/**
 * Scripts run through php-cgi (Q.webserver.cgi.patterns), asked of a real
 * server over HTTP:
 *
 *   - a script past Q.webserver.cgi.timeout is answered 504 at the limit, and
 *     it and the programs it started are ended, SIGTERM first, SIGKILL shortly
 *     after; no zombie stays;
 *   - other requests are answered while a script runs, scripts run beside each
 *     other, and never more than Q.webserver.cgi.processes at once;
 *   - a script that writes much before it reads its input, and one that never
 *     reads it, are both answered;
 *   - the request's headers arrive as RFC 3875 names them: no HTTP_PROXY,
 *     CONTENT_TYPE and CONTENT_LENGTH without an HTTP_ twin, and a name with
 *     an underscore never in the place of the one with a dash;
 *   - the same for HTTP_PROXY and the underscore in the pool's workers and in
 *     a process forked per request;
 *   - the access log has the script's own status.
 *
 *   php tests/unit-cgi-carveout.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
$cgi = '';
foreach (array(dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))) as $b) {
	if ($b !== '' and is_executable($b)) { $cgi = $b; break; }
}
if ($cgi === '') { printf("  skip  needs php-cgi\n"); exit(0); }
if (!is_dir('/proc/self')) { printf("  skip  needs /proc\n"); exit(0); }

list($base, $root) = rh_setup('cgi-carveout');
// The script and a program it starts both ignore SIGTERM; both say who they are.
file_put_contents("$root/cgi-stubborn.php", '<?php
if (function_exists("pcntl_signal")) pcntl_signal(SIGTERM, SIG_IGN);
$p = proc_open(array("/bin/sh", "-c", "trap \"\" TERM; echo \$\$ > ' . $base . '/child.pid; while :; do sleep 0.2; done"), array(), $x);
file_put_contents("' . $base . '/script.pid", getmypid());
echo "partial"; flush();
while (true) usleep(100000);');
// One whose program uses the SIGTERM it gets to tidy up.
file_put_contents("$root/cgi-tidy.php", '<?php
$p = proc_open(array("/bin/sh", "-c", "trap \"echo yes > ' . $base . '/tidied; exit\" TERM; while :; do sleep 0.1; done"), array(), $x);
while (true) usleep(50000);');
file_put_contents("$root/cgi-sleep.php", '<?php
$f = "' . $base . '/run-" . getmypid(); touch($f);
usleep((int) ($_GET["ms"] ?? 1000) * 1000);
$n = count(glob("' . $base . '/run-*")); unlink($f); header("X-Beside: $n"); echo "slept";');
file_put_contents("$root/cgi-big.php", '<?php
for ($i = 0; $i < 64; ++$i) echo str_repeat("x", 65536);
flush();
if (empty($_GET["noread"])) echo "|", strlen(file_get_contents("php://input"));');
file_put_contents("$root/cgi-env.php", '<?php http_response_code(203); header("Content-Type: application/json"); echo json_encode($_SERVER + array("env" => getenv()));');
file_put_contents("$root/plain.php", '<?php echo json_encode($_SERVER);');
file_put_contents("$root/file.txt", "a file\n");

$alive = function ($pid) {
	$s = @file_get_contents("/proc/$pid/stat");
	return $s !== false and substr(ltrim(substr($s, strrpos($s, ')') + 1)), 0, 1) !== 'Z';
};
$config = function ($more = array(), $cgiMore = array()) use ($cgi) {
	return array('Q' => array('webserver' => $more + array(
		'cgi' => $cgiMore + array('patterns' => array('^/cgi-'), 'binary' => $cgi, 'timeout' => 2))));
};
// A server for each part: one that a script holds up fails its own part only.

// ── The limit ──
$port = rh_start('limit', $config(), 2);
$parent = rh_server_pid('limit');
$r = rh_get($port, '/cgi-stubborn.php', 12);
check('a script past the limit is answered 504', $r['status'], 504);
check('...at the limit, not later', $r['ms'] >= 1900 && $r['ms'] < 3500 ? 'in time' : $r['ms'], 'in time');
$pids = array((int) @file_get_contents("$base/script.pid"), (int) @file_get_contents("$base/child.pid"));
check('the script and its program had started', $pids[0] > 0 && $pids[1] > 0, true);
foreach (array('the script', 'the program it started') as $i => $who) {
	check("$who has ended", eventually(function () use ($alive, $pids, $i) { return $alive($pids[$i]); }, false), false);
}
foreach ($pids as $p) if ($p > 0 and $alive($p)) posix_kill($p, 9);
$r = rh_get($port, '/cgi-tidy.php', 12);
check('SIGTERM comes first, so a script can tidy up', $r['status'] . eventually(function () use ($base) { return @file_get_contents("$base/tidied"); }, "yes\n"), "504yes\n");
check('no zombie stays', eventually(function () use ($parent) { return in_array('Z', rh_children($parent), true); }, false), false);
$left = function () use ($base, $parent) {
	$n = 0;
	foreach (glob('/proc/[0-9]*/cmdline') as $f) {
		if ((int) substr($f, 6) !== $parent and strpos((string) @file_get_contents($f), "$base/limit.json") !== false
			and posix_getpgid((int) substr($f, 6)) === (int) substr($f, 6)) ++$n;
	}
	return $n;
};
check('nor a process forked for a request', eventually($left, 0), 0);

// ── The limit where there is no fork: the server waits for the script itself ──
@unlink("$base/script.pid");
file_put_contents("$root/cgi-long.php", '<?php file_put_contents("' . $base . '/script.pid", getmypid()); while (true) usleep(100000);');
mkdir("$base/ini");
file_put_contents("$base/ini/no-fork.ini", "disable_functions=pcntl_fork\n");
putenv('PHP_INI_SCAN_DIR=' . PHP_CONFIG_FILE_SCAN_DIR . ":$base/ini");
$port = rh_start('no-fork', $config(), 2);
putenv('PHP_INI_SCAN_DIR');
check('without fork: 504 as well', rh_get($port, '/cgi-long.php', 12)['status'], 504);
$pid = (int) @file_get_contents("$base/script.pid");
check('without fork: the script had started', $pid > 0, true);
check('without fork: it has ended', $pid > 0 && eventually(function () use ($alive, $pid) { return $alive($pid); }, false), false);
if ($pid > 0 and $alive($pid)) posix_kill($pid, 9);

// ── Beside each other ──
// With time enough: under load php-cgi alone may need a second to start.
$port = rh_start('beside', $config(array(), array('timeout' => 20)), 2);
$rs = rh_many($port, array(array('path' => '/cgi-sleep.php?ms=1500'), array('path' => '/file.txt'),
	array('path' => '/plain.php'), array('path' => '/cgi-sleep.php?ms=1500')), 4, 15);
check('all are answered', array_column($rs, 'status'), array(200, 200, 200, 200));
check('a file does not wait for a running script', $rs[1]['ms'] < 1000 ? 'no' : $rs[1]['ms'], 'no');
check('nor does a page', $rs[2]['ms'] < 1000 ? 'no' : $rs[2]['ms'], 'no');
check('nor does a second script', max($rs[0]['ms'], $rs[3]['ms']) < 2700 ? 'no' : max($rs[0]['ms'], $rs[3]['ms']), 'no');

// ── Input and output together ──
// PUT: php-cgi takes a POST's body in before the script starts, a PUT's when the script asks.
$body = str_repeat('b', 3 << 20);
$port = rh_start('input', $config(), 2);
$r = rh_get($port, '/cgi-big.php', 10, 'PUT', $body);
check('much output before the input is read: both arrive whole',
	array($r['status'], strlen($r['body']), substr($r['body'], -8)), array(200, (4 << 20) + 8, '|3145728'));
$port = rh_start('unread', $config(), 2);
$r = rh_get($port, '/cgi-big.php?noread=1', 10, 'PUT', $body);
check('input that is never read', array($r['status'], strlen($r['body'])), array(200, 4 << 20));

// ── The headers ──
$sent = array('Proxy' => 'http://192.0.2.1:3128', 'X_Real_Name' => 'underscore', 'X-Real-Name' => 'dash',
	'Content-Type' => 'text/plain', 'Authorization' => 'Basic ' . base64_encode('anna:se:cret'));
$both = function ($what, $s) {
	check("$what: no HTTP_PROXY", $s['HTTP_PROXY'] ?? null, null);
	check("$what: the name with a dash wins", $s['HTTP_X_REAL_NAME'] ?? null, 'dash');
};
$port = rh_start('headers', $config(array('log' => array('dir' => "$base/logs", 'bufferSize' => 0))), 2);
$r = rh_get($port, '/cgi-env.php', 10, 'POST', 'hello', $sent);
$s = json_decode($r['body'], true) ?: array();
check('php-cgi: the script\'s own status', $r['status'], 203);
$both('php-cgi', $s);
check('php-cgi: nor in its environment', $s['env']['HTTP_PROXY'] ?? null, null);
check('php-cgi: CONTENT_LENGTH and CONTENT_TYPE', array($s['CONTENT_LENGTH'] ?? null, $s['CONTENT_TYPE'] ?? null), array('5', 'text/plain'));
check('php-cgi: ...without HTTP_ twins', array($s['HTTP_CONTENT_LENGTH'] ?? null, $s['HTTP_CONTENT_TYPE'] ?? null), array(null, null));
check('php-cgi: only headers the visitor sent', $s['HTTP__KEEPALIVE'] ?? null, null);
check('php-cgi: the sign-in', array($s['PHP_AUTH_USER'] ?? null, $s['PHP_AUTH_PW'] ?? null), array('anna', 'se:cret'));
$swapped = array('X-Real-Name' => 'dash', 'X_Real_Name' => 'underscore', 'X_Alone' => 'kept') + $sent;
$s = json_decode(rh_get($port, '/cgi-env.php', 10, 'GET', '', $swapped)['body'], true) ?: array();
$both('php-cgi, other order', $s);
check('php-cgi: an underscore name on its own stays', $s['HTTP_X_ALONE'] ?? null, 'kept');
check('php-cgi: no body, no CONTENT_LENGTH', $s['CONTENT_LENGTH'] ?? '', '');
foreach (array($sent, $swapped) as $h) {
	$both('a worker', json_decode(rh_get($port, '/plain.php', 10, 'GET', '', $h)['body'], true) ?: array());
}

rh_stop($GLOBALS['rh']['servers']['headers']);
$log = '';
foreach (glob("$base/logs/*") ?: array() as $f) $log .= file_get_contents($f);
check('the access log has the script\'s status', (bool) preg_match('#"POST /cgi-env\.php[^"]*" 203 #', $log), true);

// ── Over TLS (HTTP/1.1) ──
if (function_exists('openssl_pkey_new')) {
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => '127.0.0.1'), $key, array('digest_alg' => 'sha256')), null, $key, 2, array('digest_alg' => 'sha256'));
	openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
	file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
	$tls = rh_free_port();
	$GLOBALS['rh_extra_args'] = array("--https-port=$tls");
	$c = $config(array('hsts' => 300));
	$c['Q']['web'] = array('https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem"));
	rh_start('tls', $c, 2);
	$GLOBALS['rh_extra_args'] = array();
	$ask = function ($path, $body = '') use ($tls) {
		$ctx = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false)));
		$s = @stream_socket_client("tls://127.0.0.1:$tls", $en, $es, 5, STREAM_CLIENT_CONNECT, $ctx);
		if (!$s) return array(0, false, null, false, '');
		stream_set_timeout($s, 10);
		fwrite($s, "PUT $path HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
		$r = rh_parse((string) stream_get_contents($s));
		return array($r['status'], $r['complete'], $r['headers']['strict-transport-security'] ?? null, feof($s), $r['body']);
	};
	$r = $ask('/cgi-env.php');
	$s = json_decode(array_pop($r), true) ?: array();
	check('TLS: answered, with HSTS, and the connection ended', $r, array(203, true, 'max-age=300', true));
	check('TLS: the script is told', $s['HTTPS'] ?? null, 'on');
	$r = $ask('/cgi-big.php', $body);
	check('TLS: a large body each way', strlen($r[4]), (4 << 20) + 8);
	$r = $ask('/cgi-stubborn.php');
	check('TLS: past the limit', array_slice($r, 0, 4), array(504, true, 'max-age=300', true));
}

// ── A bound on how many, and a process per request ──
$port = rh_start('bound', $config(array('forkPerRequest' => true),
	array('timeout' => 10, 'processes' => 2)), 2);
$rs = rh_many($port, array_fill(0, 5, array('path' => '/cgi-sleep.php?ms=400')), 5, 20);
check('five at once with processes 2: all answered', array_column($rs, 'status'), array(200, 200, 200, 200, 200));
check('...never more than two running', max(array_map(function ($r) { return (int) ($r['headers']['x-beside'] ?? 99); }, $rs)) <= 2, true);
foreach (array($sent, $swapped) as $h) {
	$both('a process per request', json_decode(rh_get($port, '/plain.php', 10, 'GET', '', $h)['body'], true) ?: array());
}

// ── A stop waits for a running script ──
$proc = $GLOBALS['rh']['servers']['bound'];
$t = null;
$rs = rh_many($port, array(array('path' => '/cgi-sleep.php?ms=1500')), 1, 15, function () use (&$t, $proc) {
	if ($t === null) $t = microtime(true) + 0.6;
	elseif ($t and microtime(true) > $t) { proc_terminate($proc, 15); $t = 0; }
});
check('a script running when the server is stopped is still answered', $rs[0]['status'] . $rs[0]['body'], '200slept');

rh_finish();
