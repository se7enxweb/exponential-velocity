<?php

/**
 * A process the server forks for one thing leaves everybody else's connection
 * alone.
 *
 * It inherits every connection that is open. PHP ends a TLS stream it closes
 * with a message to the other side, made from the state of the connection, and
 * a copy of that state is only right for a moment: when the child ended, a
 * visitor whose answer was still on its way got the child's farewell in the
 * middle of it, and the connection broke. So here HTTPS visitors with a
 * receive window of a few kilobytes wait for their answers while every kind of
 * fork happens, and each answer has to arrive whole.
 *
 *   php tests/unit-forks-and-tls.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
if (!function_exists('socket_export_stream') or !extension_loaded('openssl')) {
	echo "  skip  needs the sockets and openssl extensions\n";
	exit(0);
}
list($base, $root) = rh_setup('forks-and-tls');

mkdir("$base/handlers/aside", 0777, true);
file_put_contents("$base/handlers/aside/task.php", '<?php function aside_task($p) { file_put_contents("' . $base . '/task", "t", FILE_APPEND); }');
file_put_contents("$base/handlers/aside/message.php", '<?php function aside_message($p) { file_put_contents("' . $base . '/message", "m", FILE_APPEND); }');
mkdir("$base/handlers/aside/page");
file_put_contents("$base/handlers/aside/page/get.php", '<?php function aside_page_get($p) { echo "page"; }');
file_put_contents("$root/page.php", '<?php echo "page";');
file_put_contents("$root/cgi.php", '<?php echo "cgi";');
$slow = random_bytes(900 * 1024);
$large = random_bytes(3 * 1024 * 1024);
file_put_contents("$root/slow.jpg", $slow);
file_put_contents("$root/large.jpg", $large);
file_put_contents("$root/open.txt", 'open');

/** An HTTPS client with a small receive window. */
function slowTls($port)
{
	$s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
	socket_set_option($s, SOL_SOCKET, SO_RCVBUF, 4096);
	if (!@socket_connect($s, '127.0.0.1', $port)) return null;
	$c = socket_export_stream($s);
	stream_context_set_option($c, 'ssl', 'verify_peer', false);
	stream_context_set_option($c, 'ssl', 'verify_peer_name', false);
	stream_set_blocking($c, true);
	stream_set_timeout($c, 10);
	return @stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) ? $c : null;
}

/** One request; its status and body. */
function ask($port, $path, $c = null, $connection = 'close')
{
	if (!$c) $c = @stream_socket_client("tcp://127.0.0.1:$port", $e, $s, 5);
	if (!$c) return array(0, '');
	stream_set_timeout($c, 10);
	fwrite($c, "GET $path HTTP/1.1\r\nHost: localhost\r\nConnection: $connection\r\n\r\n");
	return answer($c);
}

function answer($c)
{
	$head = '';
	while (($line = @fgets($c)) !== false and rtrim($line) !== '') $head .= $line;
	if (preg_match('/^Content-Length: (\d+)/mi', $head, $m)) {
		$body = '';
		while (strlen($body) < $m[1]) {
			$x = @fread($c, min(65536, $m[1] - strlen($body)));
			if ($x === '' or $x === false) break;
			$body .= $x;
		}
	} else $body = (string) @stream_get_contents($c);
	return array((int) substr($head, 9, 3), $body);
}

/** Slow HTTPS answers on their way, and one connection that is only open, while $what happens. */
function during($what, $tls, $happens)
{
	global $slow;
	$idle = slowTls($tls);
	$ready = $idle ? ask(0, '/open.txt', $idle, 'keep-alive')[0] : 0;
	$readers = array();
	for ($i = 0; $i < 6; ++$i) {
		$readers[$i] = slowTls($tls);
		if ($readers[$i]) fwrite($readers[$i], "GET /slow.jpg HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
	}
	usleep(300000);
	$did = $happens();
	usleep(300000);
	$bad = 0;
	foreach ($readers as $c) {
		if (!$c or answer($c)[1] !== $slow) ++$bad;
		if ($c) @fclose($c);
	}
	check("$what: it happened", $did, true);
	check("$what: HTTPS answers on their way arrive whole", $bad, 0);
	check("$what: an open HTTPS connection goes on", array($ready, $idle ? ask(0, '/open.txt', $idle)[0] : 0), array(200, 200));
}

$settings = array(
	'cgi' => array('patterns' => array('cgi\.php')),
	'fallback' => array('handler' => 'aside/page'),
	'sockets' => array('events' => array('hello' => 'aside/message'),
		'rooms' => array('room/$id' => array('handler' => 'aside/message'))));

foreach (array('workers that stay' => false, 'a worker per request' => true) as $how => $fork) {
	$tls = rh_free_port();
	$rh_extra_args = array('--https-port=' . $tls);
	$name = 'forks' . (int) $fork;
	$port = rh_start($name, array('Q' => array('webserver' => $settings + array('forkPerRequest' => $fork),
		'scheduler' => array('aside' => array('handler' => 'aside/task', 'every' => 1)))), 2);

	during("$how, large files over HTTP", $tls, function () use ($port, $large) {
		for ($i = 0; $i < 5; ++$i) if (ask($port, '/large.jpg') !== array(200, $large)) return "file $i";
		return true;
	});
	during("$how, scripts", $tls, function () use ($port) {
		for ($i = 0; $i < 5; ++$i) if (($r = ask($port, '/page.php')) !== array(200, 'page')) return $r;
		return true;
	});
	if (trim((string) shell_exec('command -v php-cgi 2>/dev/null')) !== '') {
		during("$how, scripts through php-cgi", $tls, function () use ($port) {
			for ($i = 0; $i < 5; ++$i) if (ask($port, '/cgi.php') !== array(200, 'cgi')) return "script $i";
			return true;
		});
	}
	during("$how, a handler", $tls, function () use ($port) {
		for ($i = 0; $i < 5; ++$i) {
			$r = ask($port, '/no/such/page');
			if ($r !== array(200, 'page')) return $r;
		}
		return true;
	});
	during("$how, scheduled tasks", $tls, function () use ($base) {
		$n = @filesize("$base/task");
		return eventually(function () use ($base, $n) { return @filesize("$base/task") > $n + 1; });
	});
	during("$how, WebSocket messages", $tls, function () use ($base, $port) {
		@unlink("$base/message");
		$c = stream_socket_client("tcp://127.0.0.1:$port");
		stream_set_timeout($c, 5);
		fwrite($c, "GET /ws HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
			. "Origin: http://localhost\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");
		$first = (string) fgets($c);
		$m = json_encode(array('event' => 'hello', 'data' => array()));
		$k = random_bytes(4);
		fwrite($c, "\x81" . chr(0x80 | strlen($m)) . $k . ($m ^ str_repeat($k, strlen($m))));
		$ran = eventually(function () use ($base) { return file_exists("$base/message"); });
		fclose($c);   // its process ends with it
		usleep(300000);
		return $ran ?: $first;
	});
	foreach (array('a script' => '/page.php', 'a handler' => '/no/such/page') as $which => $path) {
		$c = slowTls($tls);
		check("$how: $which over HTTPS", $c ? ask(0, $path, $c) : null, array(200, 'page'));
	}
}

rh_finish();
