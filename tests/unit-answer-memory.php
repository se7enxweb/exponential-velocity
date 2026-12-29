<?php
/**
 * How much memory a worker needs for a large answer.
 *
 * PHP's output buffers hold what a script prints three times over at the worst
 * moment: the script's own string or buffer, the buffer it is printed into,
 * and the piece handed to that buffer's handler. The server adds nothing of
 * that size. One copy more and a script near memory_limit, which used to be
 * answered, ends in a 502.
 *
 * So the size is not a fixed one: the page sets its own memory_limit and
 * prints as much as leaves room for these three and not for a fourth.
 *
 * And the server's own memory: it holds every connection, so an answer larger
 * than its memory_limit, or several large ones at once, must not end it.
 *
 *   php tests/unit-answer-memory.php
 */
ini_set('memory_limit', '1G');   // this process, not the server
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('answer-memory');
$MB = 1048576;
file_put_contents("$root/get.php", '<?php
header("Content-Type: application/octet-stream");
ini_set("memory_limit", (string) $limit = (int) $_GET["limit"]);
$free = $limit - memory_get_usage(true);
$n = (int) ($free / 3.4 / 65536) * 65536;   // three fit, with some room; four do not
header("X-Size: $n");
$line = str_repeat("0123456789abcde\n", 4096);
if ($_GET["how"] === "buffer") { ob_start(); for ($i = 0; $i < $n; $i += 65536) echo $line; }
else echo str_repeat($line, (int) ($n / 65536));
');
foreach (array(64, 128) as $limit) {
	foreach (array('echo' => 'in one piece', 'buffer' => 'from a buffer of its own') as $how => $what) {
		// A server of its own each: a worker keeps a buffer that has grown.
		$port = rh_start("m$limit$how", array(), 1);
		$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
		stream_set_timeout($s, 60);
		fwrite($s, 'GET /get.php?limit=' . $limit * $MB . "&how=$how HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n");
		$r = explode("\r\n\r\n", (string) stream_get_contents($s), 2);
		$size = preg_match('/^X-Size: (\d+)/mi', $r[0], $m) ? (int) $m[1] : -1;
		check("memory_limit {$limit}M, printed $what: answered", strtok($r[0], "\r"), 'HTTP/1.1 200 OK');
		check('... whole', array(strlen($r[1] ?? ''), md5($r[1] ?? '')), array($size, md5(str_repeat("0123456789abcde\n", (int) max(0, $size / 16)))));
		check('... and it was a large one', $size > $limit * $MB / 5, true);
		unset($r);
	}
}

// ── The server's own memory ──
mkdir("$base/ini");
file_put_contents("$base/ini/memory.ini", "memory_limit=64M\n");
putenv('PHP_INI_SCAN_DIR=' . PHP_CONFIG_FILE_SCAN_DIR . ":$base/ini");
$port = rh_start('server', array(), 4);
putenv('PHP_INI_SCAN_DIR');
file_put_contents("$root/big.php", '<?php ini_set("memory_limit", "1G"); echo str_repeat("0123456789abcde\n", (int) $_GET["mb"] << 16);');
file_put_contents("$root/limit.php", '<?php echo ini_get("memory_limit");');
$open = function ($path) use ($port) {
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	if ($s) { stream_set_timeout($s, 60); fwrite($s, "GET $path HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n"); }
	return $s;
};
$size = function ($s) {
	$r = $s ? explode("\r\n\r\n", (string) stream_get_contents($s), 2) : array('');
	return array(substr($r[0], 9, 3), strlen($r[1] ?? ''));
};
check('the server has 64M', $size($open('/limit.php')), array('200', 3));
check('an answer of 100 MB, more than the server may use', $size($open('/big.php?mb=100')), array('200', 100 * $MB));
$at = array();
for ($i = 0; $i < 4; ++$i) $at[] = $open('/big.php?mb=30');
check('four of 30 MB at once', array_map($size, $at), array_fill(0, 4, array('200', 30 * $MB)));
check('the server still answers', $size($open('/limit.php')), array('200', 3));
check('... and has not run out of memory', strpos(rh_log('server'), 'Allowed memory size'), false);
rh_finish();
