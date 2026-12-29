<?php

/**
 * SETTINGS_INITIAL_WINDOW_SIZE applies to the streams that are open already
 * (RFC 9113, 6.9.2), and no window grows above 2^31-1 (6.9.1).
 *
 *   - raised: an answer that waits goes on within the same feed(), without a
 *     WINDOW_UPDATE;
 *   - lowered: the window of an open stream may become negative; nothing is
 *     sent on it until WINDOW_UPDATEs have made up for that;
 *   - a value above 2^31-1, or one that takes an open stream above it:
 *     GOAWAY with FLOW_CONTROL_ERROR, and no second answer on a stream whose
 *     answer has begun;
 *   - WINDOW_UPDATEs above it: GOAWAY for the connection, RST_STREAM for one
 *     stream, the others going on.
 *
 *   php tests/unit-http2-initial-window.php
 */
foreach (array('Hpack', 'Frame', 'Connection', 'ErrorPage') as $c) require __DIR__ . "/../src/Q/WebServer/Http2/$c.php";
require __DIR__ . '/../src/Q/WebServer/Headers.php';
$F = 'Q_WebServer_Http2_Frame';
$pass = $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}
class Peer
{
	public $conn, $out, $hpack, $read = 0;
	function __construct($window, $size = 200000)
	{
		$F = 'Q_WebServer_Http2_Frame';
		$this->out = fopen('php://temp', 'w+b');
		$this->hpack = new Q_WebServer_Http2_Hpack();
		$this->conn = new Q_WebServer_Http2_Connection($this->out, function () use ($size) {
			return array('status' => 200, 'headers' => array('content-type' => 'image/png'), 'body' => str_repeat('x', $size));
		});
		$this->conn->start();
		$this->conn->feed($F::PREFACE . $this->window($window));
	}
	function window($size) { $F = 'Q_WebServer_Http2_Frame'; return $F::build($F::SETTINGS, 0, 0, pack('nN', $F::SETTINGS_INITIAL_WINDOW_SIZE, $size)); }
	function update($stream, $by) { $F = 'Q_WebServer_Http2_Frame'; return $F::build($F::WINDOW_UPDATE, 0, $stream, pack('N', $by)); }
	function ask($stream)
	{
		$F = 'Q_WebServer_Http2_Frame';
		return $F::build($F::HEADERS, $F::FLAG_END_HEADERS | $F::FLAG_END_STREAM, $stream, $this->hpack->encode(array(
			array(':method', 'GET'), array(':scheme', 'https'), array(':authority', 'a'), array(':path', '/x.png'))));
	}
	/** Feed, and what came back: DATA bytes and HEADERS per stream, errors. */
	function feed($bytes)
	{
		$F = 'Q_WebServer_Http2_Frame';
		$on = $this->conn->feed($bytes);
		fseek($this->out, $this->read);
		$buf = (string) stream_get_contents($this->out);
		$this->read += strlen($buf);
		$r = array('on' => $on, 'data' => array(), 'heads' => array(), 'goaway' => null, 'reset' => array());
		while (($f = $F::read($buf)) !== null) {
			$id = $f['stream'];
			if ($f['type'] === $F::DATA) $r['data'][$id] = ($r['data'][$id] ?? 0) + strlen($f['payload']);
			if ($f['type'] === $F::HEADERS) $r['heads'][$id] = ($r['heads'][$id] ?? 0) + 1;
			if ($f['type'] === $F::GOAWAY) $r['goaway'] = unpack('N', substr($f['payload'], 4, 4))[1];
			if ($f['type'] === $F::RST_STREAM) $r['reset'][$id] = unpack('N', $f['payload'])[1];
		}
		return $r;
	}
}

// Raised.
$p = new Peer(1000);
check('two answers wait at the first window', $p->feed($p->ask(1) . $p->ask(3))['data'], array(1 => 1000, 3 => 1000));
check('raised by 4000: both go on at once', $p->feed($p->window(5000))['data'], array(1 => 4000, 3 => 4000));
check('the same again changes nothing', $p->feed($p->window(5000))['data'], array());
check('a new stream has the new one', $p->feed($p->ask(5))['data'], array(5 => 5000));

// From nothing.
$p = new Peer(0);
check('a window of 0: the head only', array_slice($p->feed($p->ask(1)), 1, 2), array('data' => array(), 'heads' => array(1 => 1)));
check('raised from 0', $p->feed($p->window(700))['data'], array(1 => 700));

// Lowered.
$p = new Peer(1000);
$p->feed($p->ask(1));
check('lowered by 600: nothing', $p->feed($p->window(400))['data'], array());
check('600 more only make up for it', $p->feed($p->update(1, 600))['data'], array());
check('one byte more is sent', $p->feed($p->update(1, 1))['data'], array(1 => 1));
check('lowered and raised back: nothing gained', $p->feed($p->window(0) . $p->window(400))['data'], array());

// Too large.
$p = new Peer(1000);
$p->feed($p->ask(1));
$r = $p->feed($p->window(0x80000000));
check('2^31: GOAWAY, FLOW_CONTROL_ERROR', array($r['on'], $r['goaway']), array(false, $F::FLOW_CONTROL_ERROR));
check('...without a second answer', $r['heads'], array());
$p = new Peer(1000);
check('2^31-1 is allowed', array_slice($p->feed($p->window(0x7fffffff)), 0, 1), array('on' => true));
$p = new Peer(1000);
$p->feed($p->ask(1));
$p->feed($p->update(1, 2000) . $p->window(0));   // 2000 above the first window
$r = $p->feed($p->window(0x7fffffff));
check('an open stream above it by the difference', array($r['on'], $r['goaway'], $r['heads']), array(true, null, array()));
$p = new Peer(0);
$p->feed($p->ask(1));
$r = $p->feed($p->update(1, 100) . $p->window(0x7fffffff));
check('...in the same feed', array($r['on'], $r['goaway'], $r['heads']), array(false, $F::FLOW_CONTROL_ERROR, array()));

// WINDOW_UPDATE.
$p = new Peer(1000);
$p->feed($p->ask(1) . $p->ask(3));
$r = $p->feed($p->update(1, 0x7fffffff) . $p->update(1, 1) . $p->update(3, 10));
check('a stream above it is reset, the other goes on', array($r['on'], $r['goaway'], $r['reset'], $r['data'][3] ?? 0), array(true, null, array(1 => $F::FLOW_CONTROL_ERROR), 10));
$p = new Peer(1000);
$r = $p->feed($p->update(0, 0x7fffffff));
check('the connection above it', array($r['on'], $r['goaway']), array(false, $F::FLOW_CONTROL_ERROR));

echo $fail ? "  FAIL - $fail of " . ($pass + $fail) . " case(s)\n" : "  PASS - $pass case(s)\n";
exit($fail ? 1 : 0);
