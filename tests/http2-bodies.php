<?php

/**
 * HTTP/2 request bodies: which request they belong to, and the share of
 * Q_WebServer_Body's total they hold while they arrive.
 *
 *   1. a body belongs to its stream, whatever the method: a GET or DELETE
 *      whose body reads like a request is one request;
 *   2. the share is given back when the request is over, reset by the
 *      client, refused, or the connection closes;
 *   3. a sender that is silent too long, or too slow in all, gets 408 on
 *      that stream, and the others carry on;
 *   4. large bodies over their part of the total get 503, a small one is
 *      still taken.
 *
 *   5. in a run of its own, with files: a large body is in a file from its
 *      first megabyte on, the handler is given that file, and it is gone
 *      afterwards.
 *
 *   php tests/http2-bodies.php
 */

require __DIR__ . '/../src/Q/WebServer/Http2/Hpack.php';
require __DIR__ . '/../src/Q/WebServer/Http2/Frame.php';
require __DIR__ . '/../src/Q/WebServer/Http2/ErrorPage.php';
require __DIR__ . '/../src/Q/WebServer/Http2/Connection.php';
require __DIR__ . '/../src/Q/WebServer/Body.php';

/** The settings this test runs with. */
class Q_Config
{
	static function get()
	{
		$a = func_get_args();
		$default = array_pop($a);
		$set = array('Q/webserver/body/totalMemory' => '4M', 'Q/webserver/body/totalDisk' => $GLOBALS['disk'], 'Q/webserver/body/keepFree' => 0, 'Q/webserver/body/minRate' => '1M',
			'Q/webserver/timeout/read' => 2, 'Q/webserver/timeout/body' => 5);
		return $set[implode('/', $a)] ?? $default;
	}
}

$F = 'Q_WebServer_Http2_Frame';
$pass = $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; printf("  PASS  %s\n", $what); return; }
	++$fail;
	printf("  FAIL  %s\n        got %s, want %s\n", $what, var_export($got, true), var_export($want, true));
}

$disk = in_array('files', $argv, true) ? '10M' : 0;
$handled = array();
$keep = null;     // set: requests are kept as a worker keeps them, unanswered

function connection(&$out)
{
	$out = fopen('php://temp', 'w+b');
	$conn = new Q_WebServer_Http2_Connection($out, function ($request) {
		$GLOBALS['handled'][] = $request['method'] . ' ' . $request['path'] . ' ' . $request['body'];
		if ($GLOBALS['keep'] !== null) { $GLOBALS['keep'][] = $request; return null; }
		return array('status' => 200, 'headers' => array(), 'body' => 'ok');
	});
	$conn->start();
	$conn->feed(Q_WebServer_Http2_Frame::PREFACE . Q_WebServer_Http2_Frame::build(Q_WebServer_Http2_Frame::SETTINGS, 0, 0, ''));
	return $conn;
}
/** Open a stream with a body to come. */
function open($conn, $stream, $method, $length = null)
{
	static $hpack = array();
	$id = spl_object_id($conn);
	if ($stream === 1 or !isset($hpack[$id])) $hpack[$id] = new Q_WebServer_Http2_Hpack();
	$list = array(array(':method', $method), array(':scheme', 'https'), array(':authority', 'example.com'), array(':path', "/s$stream"));
	if ($length !== null) $list[] = array('content-length', (string) $length);
	$F = 'Q_WebServer_Http2_Frame';
	return $conn->feed($F::build($F::HEADERS, $F::FLAG_END_HEADERS, $stream, $hpack[$id]->encode($list)));
}
function data($conn, $stream, $bytes, $end = false)
{
	$F = 'Q_WebServer_Http2_Frame';
	$ok = true;
	$pieces = str_split($bytes, 16384);
	foreach ($pieces as $i => $p) {
		$ok = $conn->feed($F::build($F::DATA, ($end and $i === count($pieces) - 1) ? $F::FLAG_END_STREAM : 0, $stream, $p));
	}
	return $ok;
}
/** The answers written so far, by stream. */
function answers($out)
{
	static $hpack = array();
	$id = (int) $out;
	if (!isset($hpack[$id])) $hpack[$id] = new Q_WebServer_Http2_Hpack();
	rewind($out);
	$buf = stream_get_contents($out);
	ftruncate($out, 0);
	rewind($out);
	$got = array();
	while (($f = Q_WebServer_Http2_Frame::read($buf)) !== null) {
		if ($f['type'] !== Q_WebServer_Http2_Frame::HEADERS) continue;
		foreach ($hpack[$id]->decode($f['payload']) as $h) if ($h[0] === ':status') $got[$f['stream']] = (int) $h[1];
	}
	return $got;
}
$used = function () { return Q_WebServer_Body::$memoryInUse; };
$MB = 1048576;

// ── 5 ───────────────────────────────────────────────────────────
if ($disk) {
	$keep = array();
	$conn = connection($out);
	open($conn, 1, 'POST');
	$sent = '';
	for ($i = 0; $i < 5; ++$i) { $sent .= $p = str_repeat(chr(65 + $i), $MB); data($conn, 1, $p, $i === 4); }
	check('5. five megabytes, none of them in memory', array($used(), Q_WebServer_Body::$diskInUse), array(0, 5 * $MB));
	$r = $keep[0];
	$path = $r['_body']->path();
	check('5. the handler is given the file', array($r['body'], md5_file($path), $r['_body']->size), array('', md5($sent), 5 * $MB));
	check('5. or the text, if it asks and it fits', array(Q_WebServer_Body::load($r), $r['body']), array(false, ''));
	open($conn, 3, 'POST', 6 * $MB);
	check('5. no room for another', answers($out), array(3 => 503));
	unset($r);
	$keep = array();
	check('5. gone afterwards', array(is_file($path), Q_WebServer_Body::$diskInUse), array(false, 0));
	open($conn, 5, 'POST');
	data($conn, 5, str_repeat('x', 2 * $MB), true);
	$r = $keep[0];
	$path = $r['_body']->path();
	check('5. as text: the file is gone, the memory counted', array(Q_WebServer_Body::load($r), strlen($r['body']), is_file($path), $used()), array(true, 2 * $MB, false, 2 * $MB));
	unset($r);
	$keep = array();
	open($conn, 7, 'POST');
	data($conn, 7, str_repeat('x', 3 * $MB));
	unset($conn);
	check('5. a connection that closes takes its file along', array(Q_WebServer_Body::$diskInUse, $used()), array(0, 0));
	printf("  %d passed, %d failed\n", $pass, $fail);
	exit($fail ? 1 : 0);
}

// ── 1 ───────────────────────────────────────────────────────────
$inner = "GET /inner.txt HTTP/1.1\r\nHost: t\r\n\r\n";
foreach (array('GET', 'DELETE', 'OPTIONS', 'POST') as $method) {
	foreach (array(strlen($inner), null) as $length) {
		$handled = array();
		$conn = connection($out);
		open($conn, 1, $method, $length);
		data($conn, 1, $inner, true);
		open($conn, 3, 'POST');
		data($conn, 3, 'x', true);
		check("1. $method, " . ($length === null ? 'no length' : 'with length') . ': two requests, each with its own body',
			$handled, array("$method /s1 $inner", 'POST /s3 x'));
		check('1. two answers', answers($out), array(1 => 200, 3 => 200));
		unset($conn);
		check('1. nothing is held', $used(), 0);
	}
}

// ── 2 ───────────────────────────────────────────────────────────
$keep = array();
$conn = connection($out);
open($conn, 1, 'POST');
data($conn, 1, str_repeat('a', 500000));
check('2. held while it arrives', $used(), 500000);
data($conn, 1, 'a', true);
check('2. held while the request runs', $used(), 500001);
$keep = array();
check('2. given back when it is over', $used(), 0);
open($conn, 3, 'POST');
data($conn, 3, str_repeat('a', 500000));
$conn->feed($F::build($F::RST_STREAM, 0, 3, $F::uint32(8)));
check('2. given back when the client resets the stream', $used(), 0);
$conn->maxRequestBody = 400000;
open($conn, 5, 'POST');
data($conn, 5, str_repeat('a', 500000));
check('2. given back when it is refused', array($used(), answers($out)[5] ?? 0), array(0, 413));
$conn->maxRequestBody = 0;
open($conn, 7, 'POST');
data($conn, 7, str_repeat('a', 500000));
check('2. held again', $used(), 500000);
unset($conn);
check('2. given back when the connection is gone', $used(), 0);

// ── 3 ───────────────────────────────────────────────────────────
$keep = null;
$conn = connection($out);
open($conn, 1, 'POST');
data($conn, 1, str_repeat('a', 500000));
open($conn, 3, 'POST');
$now = microtime(true);
check('3. in time', $conn->slowBodies($now + 1), 0);
check('3. silent for too long: both', $conn->slowBodies($now + 2.5), 2);
check('3. each told so', answers($out), array(1 => 408, 3 => 408));
check('3. nothing is held', $used(), 0);
check('3. what comes late is dropped, the connection stays', array(data($conn, 1, str_repeat('a', 100000), true), $used()), array(true, 0));
open($conn, 5, 'POST');
data($conn, 5, 'x', true);
check('3. another request is served', answers($out), array(5 => 200));
$b = new Q_WebServer_Body();
$b->append(str_repeat('a', $MB));
$soon = microtime(true);
check('3. in all: 5 s and one for each MB', array($b->timeLeft($soon + 1) > 0, round($b->timeLeft($soon + 1))), array(true, 1.0));
unset($b);

// ── 4 ───────────────────────────────────────────────────────────
$conn = connection($out);
$conn2 = connection($out2);
open($conn, 1, 'POST');
data($conn, 1, str_repeat('a', 3 * $MB));   // the large ones' part of 4 MB
open($conn2, 1, 'POST', 200000);
check('4. another large one', answers($out2), array(1 => 503));
open($conn2, 3, 'POST');
data($conn2, 3, str_repeat('b', 2000), true);
check('4. a small one', answers($out2), array(3 => 200));
open($conn2, 5, 'POST', 5 * $MB);
check('4. one that could never fit', answers($out2), array(5 => 413));
unset($conn, $conn2);
check('4. nothing is held at the end', $used(), 0);

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' files', $rc);
check('5. with files', $rc, 0);
printf("  %d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
