<?php

/**
 * A static file over 1 MB is sent by a process of its own, which ends the
 * connection. The server must stop counting that connection then: kept for the
 * keep-alive time, a run of downloads filled Q.webserver.maxConnections and
 * every request after them was answered 503.
 *
 *   php tests/unit-large-file-connections.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('large-file-connections');
file_put_contents("$root/large.txt", str_repeat('0123456789abcdef', 81920));   // 1.25 MB
file_put_contents("$root/small.txt", "small\n");
file_put_contents("$root/page.php", '<?php echo "page";');
$port = rh_start('large', array('Q' => array('webserver' => array(
	'maxConnections' => 6, 'keepAlive' => array('timeout' => 60)))), 2);

// HTTP/1.1 without a Connection header: the client would keep the connection.
$ask = function ($path) use ($port) {
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $no, $err, 5);
	if (!$s) return array(0, 0);
	stream_set_timeout($s, 10);
	fwrite($s, "GET $path HTTP/1.1\r\nHost: localhost\r\n\r\n");
	$head = '';
	while (($line = fgets($s)) !== false and rtrim($line) !== '') $head .= $line;
	$length = preg_match('/^Content-Length: (\d+)/mi', $head, $m) ? (int) $m[1] : 0;
	$body = $length ? stream_get_contents($s, $length) : '';
	fclose($s);
	return array((int) substr($head, 9, 3), strlen($body));
};
$got = array();
for ($i = 0; $i < 15; ++$i) $got[] = $ask('/large.txt');
check('15 large files, one after another, with room for 6 connections', $got, array_fill(0, 15, array(200, 1310720)));
check('a small file after them', $ask('/small.txt'), array(200, 6));
check('a page after them', $ask('/page.php')[0], 200);

rh_finish();
