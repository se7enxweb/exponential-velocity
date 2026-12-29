<?php
/**
 * Scripts run through php-cgi (Q.webserver.cgi.patterns), over HTTP/1.1 and
 * HTTP/2:
 *   A. Answers without a body: HEAD, 204 and 304, also when the script states a
 *      length of its own. Whole, with the script's status, and no body.
 *   B. A visitor who leaves (the connection closed, the HTTP/2 stream reset):
 *      the script ends at its next output, one after ignore_user_abort(true)
 *      and the input of one are not cut short, a request that waited never runs.
 *   C. A request that waits longer than Q.webserver.waitTimeout is answered 503.
 *
 *   php tests/unit-cgi-visitor-left.php
 */
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
$cgi = '';
foreach (array(dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))) as $b) {
	if ($b !== '' and is_executable($b)) { $cgi = $b; break; }
}
if ($cgi === '') { printf("  skip  needs php-cgi\n"); exit(0); }
foreach (array('Hpack', 'Frame') as $c) require_once __DIR__ . "/../src/Q/WebServer/Http2/$c.php";
list($base, $root) = rh_setup('cgi-left');

file_put_contents("$root/cgi-bare.php", '<?php
http_response_code((int) $_GET["s"]); header("X-Kept: yes"); header("Content-Type: text/plain");
if (isset($_GET["l"])) header("content-length: " . $_GET["l"]);
echo str_repeat("x", (int) $_GET["n"]);');
// Prints now and then; says how far it came.
file_put_contents("$root/cgi-talk.php", '<?php
$f = "' . $base . '/" . $_GET["id"]; if (isset($_GET["keep"])) ignore_user_abort(true);
file_put_contents("$f.start", getmypid());
register_shutdown_function(function () use ($f) { touch("$f.over"); });
for ($i = 0; $i < 30; ++$i) { usleep(100000); echo str_repeat("y", 100); flush(); }
file_put_contents("$f.end", strlen(file_get_contents("php://input")));');

$tls = 0;
if (extension_loaded('openssl')) {
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => 'localhost'), $key), null, $key, 2);
	openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
	file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
	$tls = rh_free_port();
	$GLOBALS['rh_extra_args'] = array("--https-port=$tls");
}
$c = array('Q' => array('webserver' => array('cgi' => array('patterns' => array('^/cgi-'), 'binary' => $cgi, 'timeout' => 8, 'processes' => 2)),
	'web' => array('http2' => array('enabled' => true), 'https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem"))));
if (!$tls) unset($c['Q']['web']);
$port = rh_start('left', $c, 2);
$parent = rh_server_pid('left');

/** A connection with HTTP/2 agreed on, or null. */
$h2 = function () use ($tls) {
	$ctx = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false, 'alpn_protocols' => 'h2')));
	$s = $tls ? @stream_socket_client("ssl://127.0.0.1:$tls", $en, $es, 5, STREAM_CLIENT_CONNECT, $ctx) : false;
	if (!$s) return null;
	fwrite($s, "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" . Q_WebServer_Http2_Frame::build(Q_WebServer_Http2_Frame::SETTINGS, 0, 0, ''));
	return $s;
};
$F = 'Q_WebServer_Http2_Frame';
$request = function ($hpack, $stream, $method, $path) use ($F) {
	return $F::build($F::HEADERS, $F::FLAG_END_HEADERS | $F::FLAG_END_STREAM, $stream, $hpack->encode(array(
		array(':method', $method), array(':scheme', 'https'), array(':authority', '127.0.0.1'), array(':path', $path))));
};
/** One answer: [status, content-length, x-kept, bytes of the body, ended]. */
$answer = function ($s, $stream) use ($F) {
	$hpack = new Q_WebServer_Http2_Hpack();
	$got = array(null, null, null, 0, false);
	stream_set_timeout($s, 10);
	while (!$got[4] and strlen($h = (string) stream_get_contents($s, 9)) === 9) {
		$n = unpack('N', "\0" . substr($h, 0, 3))[1];
		$body = $n ? (string) stream_get_contents($s, $n) : '';
		$type = ord($h[3]); $flags = ord($h[4]); $id = unpack('N', substr($h, 5))[1];
		if ($type === $F::HEADERS) {
			foreach ($hpack->decode($body) as $f) {
				if ($id !== $stream) continue;
				$i = array_search($f[0], array(':status', 'content-length', 'x-kept'), true);
				if ($i !== false) $got[$i] = $f[1];
			}
		} elseif ($type === $F::DATA and $id === $stream) $got[3] += $n;
		if ($id === $stream and ($type === $F::HEADERS or $type === $F::DATA) and ($flags & $F::FLAG_END_STREAM)) $got[4] = true;
	}
	return $got;
};

// ── A ──
foreach (array(
	// method, query, status, length stated, bytes of the body
	array('GET', 's=200&n=500', '200', '500', 500),
	array('GET', 's=200&n=500&l=500', '200', '500', 500),
	array('HEAD', 's=200&n=500', '200', null, 0),
	array('HEAD', 's=200&n=500&l=500', '200', '500', 0),
	array('HEAD', 's=404&n=6000000&l=6000000', '404', '6000000', 0),
	array('GET', 's=204&n=0', '204', null, 0),
	array('GET', 's=204&n=0&l=77', '204', null, 0),
	array('GET', 's=304&n=0', '304', null, 0),
	array('GET', 's=304&n=0&l=77', '304', '77', 0),
	array('GET', 's=304&n=6000000', '304', null, 0),
	array('HEAD', 's=304&n=0', '304', null, 0),
) as $t) {
	list($method, $q, $status, $length, $bytes) = $t;
	$s = stream_socket_client("tcp://127.0.0.1:$port");
	stream_set_timeout($s, 10);
	fwrite($s, "$method /cgi-bare.php?$q HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
	list($head, $body) = explode("\r\n\r\n", (string) stream_get_contents($s), 2) + array('', '');
	fclose($s);
	preg_match_all('/^content-length: *(\S*)/mi', $head, $m);
	check("A. $method $q", array(substr($head, 9, 3), $m[1], stripos($head, "\r\nx-kept: yes") !== false, strlen($body)),
		array($status, $length === null ? array() : array($length), true, $bytes));
	if (!($s = $h2())) continue;
	fwrite($s, $request(new Q_WebServer_Http2_Hpack(), 1, $method, "/cgi-bare.php?$q"));
	if ($status === '304') $length = null;   // may be left out, and is over HTTP/2
	check("A. $method $q, HTTP/2", $answer($s, 1), array($status, $length, 'yes', $bytes, true));
	fclose($s);
}

// ── B ──
$is = function ($id, $what, $within = 3.0) use ($base) {
	$until = microtime(true) + $within;
	do { clearstatcache(); if (file_exists("$base/$id.$what")) return true; usleep(20000); } while (microtime(true) < $until);
	return false;
};
$leave = array('HTTP/1.1, closed' => function ($path, $id) use ($port, $is) {
	$s = stream_socket_client("tcp://127.0.0.1:$port");
	$body = $GLOBALS['body'];
	fwrite($s, "POST $path HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
	return function () use ($s) { fclose($s); };
});
if ($s = $h2()) {
	fclose($s);
	foreach (array('HTTP/2, closed' => false, 'HTTP/2, stream reset' => true) as $name => $reset) {
		$leave[$name] = function ($path, $id) use ($h2, $request, $reset, $F) {
			$s = $h2();
			fwrite($s, $request(new Q_WebServer_Http2_Hpack(), 1, 'GET', $path));
			return function () use ($s, $reset, $F) {
				if (!$reset) { fclose($s); return; }
				fwrite($s, $F::build($F::RST_STREAM, 0, 1, $F::uint32(8)));
				$GLOBALS['open'][] = $s;   // the connection itself stays
			};
		};
	}
}
// php-cgi of PHP 8.0 does not look at whether its output was taken.
$notices = !preg_match('/^PHP 8\.0\./', (string) shell_exec(escapeshellarg($cgi) . ' -v 2>/dev/null'));
if (!$notices) rh_note('php-cgi 8.0: a script runs to its end when the visitor left');
$body = '';
$n = 0;
foreach ($leave as $name => $ask) {
	$id = 'a' . ++$n;
	$go = $ask("/cgi-talk.php?id=$id", $id);
	check("B. $name: the script had started", $is($id, 'start'), true);
	$go();
	if ($notices) {
		check('B. ...it ends within a second', $is($id, 'over', 1.0), true);
		check('B. ...before its end', $is($id, 'end', 0.0), false);
	} else check('B. ...it runs to its end', $is($id, 'end', 6.0), true);

	$GLOBALS['body'] = str_repeat('b', 900000);
	$go = $ask("/cgi-talk.php?id={$id}k&keep=1", $id);
	$is("{$id}k", 'start');
	$go();
	check('B. ...after ignore_user_abort(true) it runs to its end', $is("{$id}k", 'end', 6.0), true);
	if ($n === 1) check('B. ...with all of its input', (int) file_get_contents("$base/{$id}k.end"), 900000);
	$GLOBALS['body'] = '';

	// Two run, the third waits and leaves; then the places are free again.
	$both = array($ask("/cgi-talk.php?id={$id}x", 0), $ask("/cgi-talk.php?id={$id}y", 0));
	$is("{$id}x", 'start'); $is("{$id}y", 'start');
	$go = $ask("/cgi-talk.php?id={$id}z", 0);
	usleep(300000);
	$go();
	usleep(200000);
	foreach ($both as $go) $go();
	$is("{$id}x", 'over', 6.0); $is("{$id}y", 'over', 6.0);
	$t = microtime(true);
	check('B. ...the places are free', rh_get($port, '/cgi-bare.php?s=200&n=3', 10)['body'], 'xxx');
	check('B. ...at once', microtime(true) - $t < 1, true);
	check('B. ...one that waited never ran', $is("{$id}z", 'start', 0.5), false);
}
usleep(500000);
$left = 0;
foreach (rh_children($parent) as $pid => $state) if ($state === 'Z') ++$left;
check('B. no zombie stays', $left, 0);

// ── C ── The place is taken for longer than a request may wait.
rh_stop($GLOBALS['rh']['servers']['left']);
$c['Q']['webserver'] = array('waitTimeout' => 1) + $c['Q']['webserver'];
$c['Q']['webserver']['cgi']['processes'] = 1;
$port = rh_start('wait', $c, 2);
$long = stream_socket_client("tcp://127.0.0.1:$port");
fwrite($long, "GET /cgi-talk.php?id=c HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
check('C. a script has the only place', $is('c', 'start'), true);
check('C. waiting for too long: 503', rh_get($port, '/cgi-bare.php?s=200&n=3', 10)['status'], 503);
if ($s = $h2()) {
	fwrite($s, $request(new Q_WebServer_Http2_Hpack(), 1, 'GET', '/cgi-bare.php?s=200&n=3'));
	check('C. ...over HTTP/2 too', $answer($s, 1)[0], '503');
	check('C. ...and the connection goes on', $is('c', 'end', 6.0), true);
	fwrite($s, $request(new Q_WebServer_Http2_Hpack(), 3, 'GET', '/cgi-bare.php?s=200&n=3'));
	check('C. ...with an answer once the place is free', $answer($s, 3), array('200', '3', 'yes', 3, true));
	fclose($s);
}
rh_finish();
