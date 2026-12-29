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
 *   E. While large bodies hold all there is for them, a small one is taken.
 *   F. A sender that falls silent, or sends a byte now and then, is answered
 *      408 and gives its share back.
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
	'body' => array('totalDisk' => 0, 'totalMemory' => '24M', 'minRate' => '1M'),
	'timeout' => array('read' => 2, 'body' => 5, 'linger' => 1),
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
eventually(function () use (&$r, $port, $bodies) { $r = together($port, array($bodies[0], $bodies[1])); return array($r[0][0], $r[1][0]); }, array(200, 200), 5);
check('D. after six cut connections there is room', array($r[0][0], $r[1][0]), array(200, 200));

// ── E, F ────────────────────────────────────────────────────────
/** Connections that have each sent $sent bytes of a body of $size. */
function hold($port, $many, $size, $sent)
{
	$held = array();
	for ($i = 0; $i < $many; ++$i) {
		$c = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
		fwrite($c, "POST /index.php HTTP/1.1\r\nHost: t\r\nContent-Length: $size\r\n\r\n" . str_repeat('h', $sent));
		$held[] = $c;
	}
	usleep(200000);
	return $held;
}
/** Send a byte on each every 0.1 s until all have an answer; returns the statuses and the seconds. */
function wait($held, $trickle, $max)
{
	$t = microtime(true);
	$got = array();
	while (count($got) < count($held) and microtime(true) - $t < $max) {
		foreach ($held as $i => $c) {
			if (isset($got[$i])) continue;
			if ($trickle) @fwrite($c, 'h');
			stream_set_blocking($c, false);
			$a = (string) @fread($c, 8192);
			if ($a !== '') $got[$i] = (int) substr($a, 9, 3);
			elseif (feof($c)) $got[$i] = 'closed';
			stream_set_blocking($c, true);
		}
		usleep(100000);
	}
	ksort($got);
	return array(array_values($got), microtime(true) - $t);
}
// 18 MB is the large bodies' part of 24 MB.
$most = 18 * $MB - 100000;
for ($round = 1; $round <= 3; ++$round) {
	$held = hold($port, 3, 6 * $MB, 6 * $MB - 20000);
	$since = microtime(true);
	$r = together($port, array(str_repeat('n', 300000)));
	check("E. $round. the large ones hold their part: another one waits", $r[0][0], 503);
	$form = 'login=me&password=' . str_repeat('p', 2000);
	$r = together($port, array($form, $form, $form));
	check("E. $round. three forms of 2 KB are taken", array($r[0][0], $r[1][0], $r[2][0], $r[0][1]), array(200, 200, 200, sum($form)));
	list($got, $took) = wait($held, false, 10);
	check("F. $round. silent senders are told", $got, array(408, 408, 408));
	$took = microtime(true) - $since;
	check("F. $round. after about two seconds", $took > 1 and $took < 5, true);
	$r = together($port, array(str_repeat('z', $most)));
	check("F. $round. their share is back, all of it", $r[0][0], 200);
}
$held = hold($port, 3, 6 * $MB, 5 * $MB);
list($got, $took) = wait($held, true, 25);
check('F. a byte now and then does not keep a body for ever', $got, array(408, 408, 408));
check('F. but for the time it was given (5 s and 5 for 5 MB)', $took > 7 and $took < 13, true);
$r = together($port, array(str_repeat('z', $most)));
check('F. the share is back, all of it', $r[0][0], 200);
foreach (hold($port, 3, 6 * $MB, 5 * $MB) as $c) fclose($c);
unset($c);
eventually(function () use (&$r, $port, $most) { $r = together($port, array(str_repeat('z', $most))); return $r[0][0]; }, 200, 5);   // the bodies would have had 10 s
check('F. and after clients that went away', $r[0][0], 200);
// Slow but steady is fine: 3 MB in about 4 s.
$c = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
fwrite($c, "POST /index.php HTTP/1.1\r\nHost: t\r\nConnection: close\r\nContent-Length: " . (3 * $MB) . "\r\n\r\n");
for ($i = 0; $i < 12; ++$i) { usleep(330000); fwrite($c, str_repeat('s', $MB / 4)); }
$a = (string) stream_get_contents($c);
check('F. a slow, steady sender is answered', strpos($a, sum(str_repeat('s', 3 * $MB))) !== false, true);

check('the server is the process it was', rh_server_pid('large') === $pid and proc_get_status($GLOBALS['rh']['servers']['large'])['running'], true);
check('and says nothing of a fatal error', stripos(rh_log('large'), 'fatal') === false, true);
rh_finish();
