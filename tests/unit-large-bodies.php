<?php

/**
 * Large request bodies: each gets an answer, what arrives is what was sent,
 * and the server process goes on whatever is sent to it.
 *
 *   A. Bytes that JSON escapes (a control character takes six there) arrive
 *      whole and cost the server little more than their own size.
 *   B. More at once than the server holds together
 *      (Q.webserver.body.totalMemory): every one is answered, with 200 or
 *      with 503 and Retry-After, and afterwards there is room again.
 *   C. A body larger than all bodies together may be: 413.
 *   D. A connection cut in the middle of its body gives its share back.
 *
 *   php tests/unit-large-bodies.php
 */

ini_set('memory_limit', '1G');   // this process, not the server
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('large-bodies');

file_put_contents($root . DS . 'index.php', '<?php
$h = hash_init("md5"); $n = 0; $f = fopen("php://input", "r");
while (!feof($f)) { $x = fread($f, 65536); $n += strlen($x); hash_update($h, $x); }
echo $n, " ", hash_final($h);
');
$MB = 1048576;
$port = rh_start('large', array('Q' => array('webserver' => array(
	'postMaxSize' => '300M',
	'body' => array('totalMemory' => '24M'),
))), 3);
$pid = rh_server_pid('large');

/** Peak resident memory of a process, in MB. */
function peak($pid)
{
	return preg_match('/VmHWM:\s+(\d+)/', (string) @file_get_contents("/proc/$pid/status"), $m) ? $m[1] / 1024 : 0;
}

/** Send $bodies at once: all but the last byte of each, then the last bytes. Returns [status, body, head] each. */
function together($port, $bodies)
{
	$s = $out = array();
	foreach ($bodies as $i => $b) {
		$c = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
		fwrite($c, "POST /index.php HTTP/1.1\r\nHost: t\r\nConnection: close\r\nContent-Type: application/octet-stream\r\n"
			. 'Content-Length: ' . strlen($b) . "\r\n\r\n");
		stream_set_blocking($c, false);
		$s[$i] = $c;
		$at[$i] = 0;
		$out[$i] = '';
	}
	$until = microtime(true) + 60;
	$open = $s;
	while ($open and microtime(true) < $until) {
		$held = array_filter(array_keys($open), function ($i) use ($at, $bodies) { return $at[$i] < strlen($bodies[$i]) - 1; });
		$r = $open; $w = $x = null;
		$w = array();
		foreach ($open as $i => $c) if ($held ? in_array($i, $held, true) : $at[$i] < strlen($bodies[$i])) $w[$i] = $c;
		$w = $w ?: null;
		if (!@stream_select($r, $w, $x, 1)) continue;
		foreach ((array) $w as $i => $c) {
			$n = @fwrite($c, substr($bodies[$i], $at[$i], min(262144, strlen($bodies[$i]) - $at[$i] - ($held ? 1 : 0))));
			if ($n === false) $at[$i] = strlen($bodies[$i]); else $at[$i] += $n;
		}
		foreach ($r as $i => $c) {
			$out[$i] .= $z = (string) @fread($c, 65536);
			if ($z === '' and feof($c)) { fclose($c); unset($open[$i]); }
		}
	}
	return array_map(function ($a) {
		$e = strpos($a, "\r\n\r\n");
		return preg_match('#^HTTP/1\.1 (\d+)#', $a, $m) ? array((int) $m[1], substr($a, $e + 4), substr($a, 0, $e)) : array('no answer', '', '');
	}, $out);
}

function sum($b) { return strlen($b) . ' ' . md5($b); }

// ── A ───────────────────────────────────────────────────────────
$before = peak($pid);
foreach (array('control characters' => str_repeat("\x01", 15 * $MB), 'binary' => random_bytes(15 * $MB),
	'text' => str_repeat("line of text \xc3\xa9\n", $MB)) as $what => $b) {
	$r = together($port, array($b));
	check("A. 15 MB of $what: answered", $r[0][0], 200);
	check("A. 15 MB of $what: arrived whole", $r[0][1], sum($b));
}
if ($before) check('A. the server grew by less than 64 MB', peak($pid) - $before < 64, true);

// ── B ───────────────────────────────────────────────────────────
$bodies = array();
for ($i = 0; $i < 8; ++$i) $bodies[] = str_repeat(chr(65 + $i), 7 * $MB);
$ok = $busy = $wrong = 0;
foreach (together($port, $bodies) as $i => $r) {
	if ($r[0] === 200 and $r[1] === sum($bodies[$i])) ++$ok;
	elseif ($r[0] === 503 and stripos($r[2], 'retry-after:')) ++$busy;
	else ++$wrong;
}
check('B. 8 x 7 MB at once, 24 MB in all: each answered, with 200 or 503', array($ok > 0, $wrong), array(true, 0));
check('B. some were refused', $busy > 0, true);
$r = together($port, array($bodies[0], $bodies[1]));
check('B. afterwards there is room again', array($r[0][0], $r[1][0]), array(200, 200));

// ── C ───────────────────────────────────────────────────────────
$r = together($port, array(str_repeat('x', 100 * $MB)));
check('C. 100 MB, more than all together may take', $r[0][0], 413);

// ── D ───────────────────────────────────────────────────────────
for ($i = 0; $i < 6; ++$i) {
	$c = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	fwrite($c, "POST /index.php HTTP/1.1\r\nHost: t\r\nContent-Length: " . (12 * $MB) . "\r\n\r\n");
	for ($n = 0; $n < 10; ++$n) fwrite($c, str_repeat('y', $MB));
	fclose($c);
}
usleep(300000);
$r = together($port, array($bodies[0], $bodies[1]));
check('D. after six cut connections there is room', array($r[0][0], $r[1][0]), array(200, 200));

check('the server is the process it was', rh_server_pid('large') === $pid and proc_get_status($GLOBALS['rh']['servers']['large'])['running'], true);
check('and says nothing of a fatal error', stripos(rh_log('large'), 'fatal') === false, true);
rh_finish();
