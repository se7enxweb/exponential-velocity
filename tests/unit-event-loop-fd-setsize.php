#!/usr/bin/env php
<?php
/**
 * A descriptor past FD_SETSIZE must not stop the event loop.
 *
 * stream_select() is select(2), which takes descriptors below FD_SETSIZE
 * (1024) only. Handed one at or above it, PHP fails the whole call at once and
 * selects nothing. The built-in loop went straight round to the same call, so
 * a single watched descriptor past 1023 made the server spin at 100% CPU and
 * never read a byte again: the listen queue filled, the workers' answers were
 * never read, only the timers ran. A server holding many queued connections
 * gets there by itself -- each queued request keeps its client's descriptor
 * open -- and a site under a crawler stayed in that state for days.
 * Asserted, with the built-in backend:
 *
 *   - a reader on a socket numbered past 1023 is called when data arrives;
 *   - one below 1023, watched at the same time, still is;
 *   - a reader is not called while its socket has nothing to read, and the
 *     reader of a peer that closed is called (it sees the end);
 *   - a writer past 1023 is offered the chance to write;
 *   - an idle tick waits instead of spinning.
 *
 *   php tests/unit-event-loop-fd-setsize.php
 */
require __DIR__ . '/../src/Q.php';
$pass = 0; $fail = 0;
function check($what, $ok) { global $pass, $fail; if ($ok) { ++$pass; return; } ++$fail; echo "  FAIL  $what\n"; }

if (!defined('STREAM_PF_UNIX')) { echo "  skip: no Unix sockets here\n"; exit(0); }

// A pair numbered low, before the table is filled.
$low = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

// Fill the table past FD_SETSIZE, as queued connections do.
$hold = array();
for ($i = 0; $i < 1100; ++$i) {
	$f = @fopen('/dev/null', 'r');
	if (!$f) break;
	$hold[] = $f;
}
if (count($hold) < 1100) { echo "  skip: cannot open 1100 descriptors (ulimit -n)\n"; exit(0); }
$high = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$gone = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
foreach (array($low, $high, $gone) as $p) { stream_set_blocking($p[0], false); stream_set_blocking($p[1], false); }

// The premise: select() really does refuse these.
$r = array($high[0]); $w = $e = null;
check('premise: stream_select() fails on a descriptor past 1023', @stream_select($r, $w, $e, 0, 0) === false);

$loop = new Q_Evented_StreamSelect();
$got = array('low' => '', 'high' => '', 'gone' => 0, 'writes' => 0);
$loop->onReadable($low[0], function ($s) use (&$got) { $got['low'] .= (string) fread($s, 100); });
$loop->onReadable($high[0], function ($s) use (&$got) { $got['high'] .= (string) fread($s, 100); });
$goneId = $loop->onReadable($gone[0], function ($s) use (&$got, &$loop, &$goneId) {
	$d = fread($s, 100);
	if ($d === '' && feof($s)) { $got['gone']++; $loop->cancel($goneId); }
});
$hw = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$wid = $loop->onWritable($hw[0], function ($s) use (&$got, &$loop, &$wid) {
	$got['writes'] += (int) fwrite($s, 'w');
	$loop->cancel($wid);
});

// Nothing to read yet: a few ticks must neither call the readers nor spin.
$t = microtime(true);
$spurious = 0;
for ($i = 0; $i < 5; ++$i) $loop->tick(0.05);
check('an idle tick waits rather than returning at once', microtime(true) - $t >= 0.04);
check('no reader is called while there is nothing to read', $got['low'] === '' && $got['high'] === '');
check('a writer past 1023 is offered the chance to write', $got['writes'] === 1);

fwrite($low[1], 'abc');
fwrite($high[1], 'xyz');
fclose($gone[1]);
for ($i = 0; $i < 10 && ($got['low'] === '' || $got['high'] === '' || !$got['gone']); ++$i) $loop->tick(0.05);
check('a reader below 1024 is called with its data', $got['low'] === 'abc');
check('a reader past 1023 is called with its data', $got['high'] === 'xyz');
check('the reader of a peer that closed past 1023 sees the end', $got['gone'] === 1);

// And again, after the streams have been classified.
fwrite($high[1], '123');
for ($i = 0; $i < 10 && $got['high'] === 'xyz'; ++$i) $loop->tick(0.05);
check('later data past 1023 is read as well', $got['high'] === 'xyz123');

echo ($fail ? "FAIL" : "PASS") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
