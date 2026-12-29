<?php

/**
 * Nobody waits for a client that reads slowly.
 *
 * One process serves every connection. What a client's socket does not take
 * at once has to wait there while everybody else is served, whatever kind of
 * answer it is. How much a socket takes depends on the system and on how fast
 * the client reads, so the slow clients here have a receive window of a few
 * kilobytes: their answers never fit.
 *
 *   php tests/unit-slow-readers.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
if (!function_exists('socket_export_stream')) {
	echo "  skip  needs the sockets extension\n";
	exit(0);
}
list($base, $root) = rh_setup('slow-readers');

file_put_contents($root . DS . 'index.php', '<?php
if (isset($_GET["n"])) { header("Content-Type: application/octet-stream"); mt_srand(7);
	for ($i = 0; $i < (int) $_GET["n"]; ++$i) echo str_repeat(md5((string) mt_rand()), 32); return; }
if (isset($_GET["file"])) { header("X-Accel-Redirect: /files/big.jpg"); header("Content-Type: application/octet-stream"); return; }
echo "OK";
');
$rh_extra_args = array();
$small = random_bytes(900 * 1024);
$big = random_bytes(5 * 1024 * 1024);
file_put_contents($root . DS . 'small.jpg', $small);
mkdir($base . DS . 'files');
file_put_contents($base . DS . 'files' . DS . 'big.jpg', $big);
file_put_contents($root . DS . 'big.jpg', $big);

function answer($kb)
{
	mt_srand(7);
	$s = '';
	for ($i = 0; $i < $kb; ++$i) $s .= str_repeat(md5((string) mt_rand()), 32);
	return $s;
}

/** A client with a small receive window, set before it connects. */
function slowClient($port)
{
	$s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
	socket_set_option($s, SOL_SOCKET, SO_RCVBUF, 4096);
	socket_connect($s, '127.0.0.1', $port);
	$c = socket_export_stream($s);
	if ($port === $GLOBALS['httpsPort']) {
		foreach (array('verify_peer' => false, 'verify_peer_name' => false) as $k => $v) {
			stream_context_set_option($c, 'ssl', $k, $v);
		}
		stream_set_blocking($c, true);
		if (!@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) check('TLS', 'no handshake', 'one');
	}
	return $c;
}

/** Memory of the server process in MB, 0 where it cannot be read. */
function memory($name)
{
	return preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents('/proc/' . rh_server_pid($name) . '/status'), $m)
		? (int) ($m[1] / 1024) : 0;
}

/**
 * Wait until the workers have made $n answers to $path, however long that takes
 * on this machine: before, others would wait for a worker and not for a reader.
 */
function made($name, $path, $n)
{
	$until = microtime(true) + 120;
	while (($have = substr_count(rh_log($name), "GET $path ")) < $n and microtime(true) < $until) usleep(50000);
	check("$n answers to $path are made", $have, $n);
}

/** Files without a name the server process has open: answers that wait there. */
function files($name)
{
	return count(preg_grep('#/(php\w+|qbix-answer-[\w-]+) \(deleted\)$#',
		array_map(function ($fd) { return (string) @readlink($fd); },
			(array) glob('/proc/' . rh_server_pid($name) . '/fd/*'))));
}

function request($path, $connection = 'close')
{
	return "GET $path HTTP/1.1\r\nHost: x\r\nConnection: $connection\r\n\r\n";
}

/** The longest any of ten small requests takes, in ms; -1 when one fails. */
function others($port)
{
	$max = 0;
	for ($i = 0; $i < 10; ++$i) {
		$t = microtime(true);
		$c = stream_socket_client("tcp://127.0.0.1:$port", $e, $s, 3);
		if (!$c) return -1;
		stream_set_timeout($c, 3);
		fwrite($c, request('/index.php'));
		$r = stream_get_contents($c);
		fclose($c);
		if (substr((string) $r, -2) !== 'OK') return -1;
		$max = max($max, (microtime(true) - $t) * 1000);
	}
	return $max;
}

/** Read to the end. */
function rest($c)
{
	stream_set_blocking($c, true);
	stream_set_timeout($c, 10);
	$r = '';
	while (!feof($c)) {
		$x = fread($c, 65536);
		$m = stream_get_meta_data($c);
		if ($x === false or $m['timed_out']) break;
		$r .= $x;
	}
	return $r;
}

function body($raw)
{
	return (string) substr($raw, (int) strpos($raw, "\r\n\r\n") + 4);
}

$httpsPort = rh_free_port();
$rh_extra_args = array('--https-port=' . $httpsPort);
$port = rh_start('slow', array('Q' => array('webserver' => array('accel' => array(
	'mappings' => array('/files/' => $base . DS . 'files'))))), 4);

// ── Every kind of answer the server process sends itself ────────

// A slow client's answer does not depend on how it is asked for, so both ways.
foreach (array('' => $port, ' (HTTPS)' => $httpsPort) as $how => $to) foreach (array(
	"a script's answer of 700 KB" => array('/index.php?n=700', answer(700)),
	"a script's answer of 3 MB" => array('/index.php?n=3072', answer(3072)),
	"a script's answer of 12 MB" => array('/index.php?n=12288', answer(12288)),
	'a static file of 900 KB' => array('/small.jpg', $small),
	'the same file from memory' => array('/small.jpg', $small),
	'a file of 5 MB a script names (X-Accel-Redirect)' => array('/index.php?file=1', $big),
	'a static file of 5 MB' => array('/big.jpg', $big),
) as $what => $case) {
	$what .= $how;
	$c = slowClient($to);
	fwrite($c, request($case[0]));
	usleep(300000);
	$ms = others($port);
	check(sprintf('%s: nobody waits for its reader (%.0f ms)', $what, $ms), $ms >= 0 and $ms < 1000, true);
	check("$what: it arrives whole", md5(body(rest($c))), md5($case[1]));
	fclose($c);
}

// ── More than all of them may take in memory, each one below its own bound ──
// TLS wants to see the very bytes again it could not send, also after the rest
// of the answer has moved from memory to a file.
$want = md5(answer(3584));
$readers = array();
for ($i = 0; $i < 24; ++$i) {
	$readers[$i] = slowClient($httpsPort);
	fwrite($readers[$i], request('/index.php?n=3584'));
	if ($i % 4 === 3) usleep(150000);
}
made('slow', '/index.php?n=3584', 24);
check('84 MB for 24 slow readers (HTTPS): some of it waits in files', files('slow') > 0, true);
$ms = others($port);
check(sprintf('...nobody waits for them (%.0f ms)', $ms), $ms >= 0 and $ms < 1000, true);
$whole = 0;
foreach ($readers as $c) {
	if (md5(body(rest($c))) === $want) ++$whole;
	fclose($c);
}
check('...and every answer arrives whole', $whole, 24);

// ── Many at once ────────────────────────────────────────────────

$want = md5(answer(10240));
$before = memory('slow');
$many = array();
for ($i = 0; $i < 30; ++$i) {
	$many[$i] = slowClient($port);
	fwrite($many[$i], request('/index.php?n=10240'));
}
made('slow', '/index.php?n=10240', 30);
$ms = others($port);
$during = memory('slow');
check(sprintf('30 slow readers of 10 MB: nobody waits for them (%.0f ms)', $ms), $ms >= 0 and $ms < 1000, true);
$bad = 0;
if ($before) {
	$n = files('slow');
	check("30 slow readers: their answers wait in files ($n)", $n >= 25, true);
}
foreach ($many as $c) {
	if (md5(body(rest($c))) !== $want) ++$bad;
	fclose($c);
}
unset($many, $c);
check('30 slow readers: every answer arrives whole', $bad, 0);
if ($before) {
	usleep(300000);
	$after = memory('slow');
	check("30 slow readers: 300 MB do not wait in the server's memory (MB: $before before, $during during, $after after)",
		$during - $before < 100, true);
	check('30 slow readers: no file is left open', files('slow'), 0);
}

// ── One connection, one request after the other ─────────────────

$c = slowClient($port);
fwrite($c, request('/small.jpg', 'keep-alive') . request('/small.jpg', 'keep-alive') . request('/index.php'));
usleep(300000);
$ms = others($port);
check('requests sent together: nobody waits for their reader', $ms >= 0 and $ms < 1000, true);
$raw = rest($c);
$heads = substr_count($raw, "HTTP/1.1 200 OK\r\n");
check('requests sent together: each is answered', $heads, 3);
$first = strpos($raw, "\r\n\r\n") + 4;
$second = (int) strpos($raw, "\r\n\r\n", $first + strlen($small)) + 4;
check('requests sent together: whole and in order', array(substr($raw, $first, strlen($small)) === $small,
	substr($raw, $second, strlen($small)) === $small, substr($raw, -2)), array(true, true, 'OK'));
fclose($c);

// A client that says it sends nothing more still gets its answer.
$c = slowClient($port);
fwrite($c, request('/small.jpg'));
usleep(300000);
stream_socket_shutdown($c, STREAM_SHUT_WR);
check('a client that has closed its sending side gets all of it', md5(body(rest($c))), md5($small));
fclose($c);

// ── Clients that leave, or stay and take nothing ────────────────

for ($i = 0; $i < 10; ++$i) {
	$c = slowClient($port);
	fwrite($c, request('/index.php?n=3072'));
	usleep(50000);
	fclose($c);
}
$ms = others($port);
check('clients that leave in the middle hold up nobody', $ms >= 0 and $ms < 1000, true);

$short = rh_start('short', array('Q' => array('webserver' => array(
	'timeout' => array('send' => 2), 'maxConnections' => 3))), 2);
// Three times the limit in all, but never without reading for that long.
$c = slowClient($short);
fwrite($c, request('/index.php?n=1024'));
$raw = '';
stream_set_blocking($c, false);
for ($i = 0; $i < 20; ++$i) {
	usleep(300000);
	for ($k = 0; $k < 20; ++$k) $raw .= fread($c, 4096);
}
$raw .= rest($c);
check('a client that reads slowly, but reads, is not cut off', md5(body($raw)), md5(answer(1024)));
fclose($c);
// More than any system keeps for a socket: Linux may let that grow to many
// megabytes (net.ipv4.tcp_wmem), and what is there has left the server.
$held = array();
for ($i = 0; $i < 3; ++$i) {
	$held[$i] = slowClient($short);
	fwrite($held[$i], request('/index.php?n=40960'));
}
usleep(400000);
$c = stream_socket_client("tcp://127.0.0.1:$short");
stream_set_timeout($c, 3);
check('connections with an answer on its way count as open', substr((string) fgets($c), 0, 12), 'HTTP/1.1 503');
fclose($c);
rh_says('short', 'took nothing for 2s', 3);
$ms = others($short);
check('a client that takes nothing is let go after Q.webserver.timeout.send', $ms >= 0 and $ms < 1000, true);
check('...and does not have its whole answer', strlen(rest($held[0])) < 40960 * 1024, true);
check('...which the server says', (bool) strpos(rh_log('short'), 'took nothing for 2s'), true);

// ── The server is stopped ───────────────────────────────────────

if (function_exists('posix_kill')) {
	$want = md5(answer(3072));
	$stays = slowClient($port);
	fwrite($stays, request('/index.php?n=3072&last'));
	$c = slowClient($port);
	fwrite($c, request('/index.php?n=3072&last'));
	made('slow', '/index.php?n=3072&last', 2);
	posix_kill(rh_server_pid('slow'), 15);
	usleep(300000);
	check('a server that stops still sends what is on its way', md5(body(rest($c))), $want);
	$t = microtime(true);
	while (rh_server_pid('slow') and proc_get_status($rh['servers']['slow'])['running'] and microtime(true) - $t < 40) usleep(100000);
	check(sprintf('...and does not wait for ever for one that takes nothing (%.0f s)', microtime(true) - $t),
		microtime(true) - $t < 38, true);
	check('...which it says', (bool) strpos(rh_log('slow'), 'stopping: 1 connection(s) closed'), true);
}

rh_finish();
