<?php

/**
 * Where an HTTP/1.1 request ends is decided by its framing -- Content-Length
 * or Transfer-Encoding -- whatever its method is.
 *
 * Each case sends, on one connection, a request whose body reads like a
 * request itself, and then a real second request. The body belongs to the
 * first: the text of /inner.txt must never come back.
 *
 *   A. static file (the connection stays open): exactly two answers
 *   B. a script, and methods a file does not take: the first answer, and
 *      then the second one or a closed connection
 *   C. a Transfer-Encoding that is not "chunked" is refused, never read as
 *      "no body"
 *
 *   php tests/unit-request-framing.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('framing');
file_put_contents($root . DS . 'first.txt', "the first\n");
file_put_contents($root . DS . 'second.txt', "the second\n");
file_put_contents($root . DS . 'inner.txt', "the inner one\n");
file_put_contents($root . DS . 'echo.php', '<?php echo $_SERVER["REQUEST_METHOD"], " ", strlen(file_get_contents("php://input"));');
$port = rh_start('framing', array('Q' => array('webserver' => array(
	'timeout' => array('read' => 2), 'keepAlive' => array('timeout' => 1),
))), 2);

/** Send $data (strings, a float pauses), read until the server closes. */
function talk($port, $data)
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 8);
	foreach ((array) $data as $d) { if (is_float($d)) usleep((int) ($d * 1000000)); else @fwrite($s, $d); }
	$raw = '';
	$until = microtime(true) + 12;
	while (!feof($s) and microtime(true) < $until) $raw .= (string) @fread($s, 65536);
	fclose($s);
	return $raw;
}

/** The statuses of the answers in $raw, bodies skipped by their length. */
function statuses($raw, $head = false)
{
	$out = array();
	while (preg_match('#^HTTP/1\.1 (\d+)#', $raw, $m)) {
		$e = strpos($raw, "\r\n\r\n");
		$len = (!$head and preg_match('/\r\ncontent-length:\s*(\d+)/i', substr($raw, 0, $e), $l)) ? (int) $l[1] : 0;
		$out[] = (int) $m[1];
		$raw = (string) substr($raw, $e + 4 + $len);
		$head = false;
	}
	return $out;
}

function request($method, $path, $framing, $body)
{
	$out = "$method $path HTTP/1.1\r\nHost: t\r\n";
	if ($framing === 'length') return $out . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
	$out .= "Transfer-Encoding: chunked\r\n\r\n";
	foreach (str_split($body, 20) as $c) $out .= dechex(strlen($c)) . "\r\n$c\r\n";
	return $out . "0\r\n\r\n";
}

$inner = "GET /inner.txt HTTP/1.1\r\nHost: t\r\n\r\n";
$second = "GET /second.txt HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n";

foreach (array('length', 'chunked') as $framing) {
	// ── A ───────────────────────────────────────────────────────
	foreach (array('GET', 'HEAD') as $method) {
		$raw = talk($port, request($method, '/first.txt', $framing, $inner) . $second);
		check("A. $method, $framing: two answers", statuses($raw, $method === 'HEAD'), array(200, 200));
		check("A. $method, $framing: the second is the second", strpos($raw, 'the second') !== false, true);
		check("A. $method, $framing: the body was not run", strpos($raw, 'the inner one'), false);
		// The body arriving after its head, and the next request with it.
		$r = request($method, '/first.txt', $framing, $inner);
		$cut = strpos($r, "\r\n\r\n") + 4;
		$raw = talk($port, array(substr($r, 0, $cut), 0.3, substr($r, $cut) . $second));
		check("A. $method, $framing, body later: the body was not run", strpos($raw, 'the inner one'), false);
		check("A. $method, $framing, body later: two answers", statuses($raw, $method === 'HEAD'), array(200, 200));
	}
	// ── B ───────────────────────────────────────────────────────
	foreach (array('DELETE', 'OPTIONS', 'GET', 'POST', 'PUT', 'REPORT') as $method) {
		foreach (array('/first.txt', '/echo.php') as $path) {
			$raw = talk($port, request($method, $path, $framing, $inner) . $second);
			$got = statuses($raw);
			check("B. $method $path, $framing: the body was not run", strpos($raw, 'the inner one'), false);
			check("B. $method $path, $framing: one or two answers", count($got) === 1 or count($got) === 2, true);
			if (count($got) === 2) check("B. $method $path, $framing: the second is the second", strpos($raw, 'the second') !== false, true);
			if ($path === '/echo.php' and ($got[0] ?? 0) === 200) {
				check("B. $method $path, $framing: the script was given it",
					strpos($raw, "$method " . strlen($inner)) !== false, true);
			}
		}
	}
}

// ── C ───────────────────────────────────────────────────────────
foreach (array('gzip', 'gzip, chunked', 'chunked, gzip', 'xchunked', 'chunked, chunked', 'identity', '"chunked"') as $te) {
	foreach (array('GET', 'POST') as $method) {
		$raw = talk($port, "$method /first.txt HTTP/1.1\r\nHost: t\r\nTransfer-Encoding: $te\r\n\r\n"
			. dechex(strlen($inner)) . "\r\n$inner\r\n0\r\n\r\n" . $second);
		check("C. $method, Transfer-Encoding: $te is refused", in_array(statuses($raw)[0] ?? 0, array(400, 501), true), true);
		check("C. $method, Transfer-Encoding: $te: nothing after it is run",
			strpos($raw, 'the inner one') === false and strpos($raw, 'the second') === false, true);
	}
}
foreach (array("Transfer-Encoding: chunked\r\nTransfer-Encoding: gzip", "Transfer-Encoding:\tchunked ", "transfer-encoding: CHUNKED") as $i => $line) {
	$raw = talk($port, "GET /first.txt HTTP/1.1\r\nHost: t\r\n$line\r\n\r\n"
		. dechex(strlen($inner)) . "\r\n$inner\r\n0\r\n\r\n" . $second);
	check('C. ' . str_replace(array("\r\n", "\t"), array(' / ', '\t'), $line), statuses($raw)[0] ?? 0, $i === 0 ? 501 : 200);
	check('C. ... and the body was not run', strpos($raw, 'the inner one'), false);
}
$raw = talk($port, "GET /first.txt HTTP/1.0\r\nHost: t\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n" . $second);
check('C. Transfer-Encoding in HTTP/1.0 is refused', statuses($raw), array(400));

rh_finish();
