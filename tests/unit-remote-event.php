<?php

/**
 * POST /Q/event: an event sent by another server.
 *
 * It is dispatched when it is signed with Q.internal.secret, or, where none
 * is set, when it comes from this machine and is signed with the machine's
 * own secret (Q_Utils::generateLocalSecret()). An event names a handler of the
 * application, never a function of PHP itself.
 *
 *   php tests/unit-remote-event.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('event');
file_put_contents("$root/index.html", 'ok');

function ev_post($port, $body, $headers = array())
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $e, $m, 5);
	stream_set_timeout($s, 8);
	$h = '';
	foreach ($headers as $k => $v) $h .= "$k: $v\r\n";
	if (!isset($headers['Host'])) $h = "Host: a.test\r\n$h";
	fwrite($s, "POST /Q/event HTTP/1.1\r\nConnection: close\r\nContent-Type: application/json\r\n{$h}Content-Length: "
		. strlen($body) . "\r\n\r\n$body");
	$r = (string) stream_get_contents($s);
	fclose($s);
	$p = explode("\r\n\r\n", $r, 2);
	return array((int) substr($r, 9, 3), trim($p[1] ?? ''));
}

$marker = 'invented-value';
$names = array('call/user/func' => array('Q_Config', 'getAll'), 'array/sum' => array(1, 2), 'nothing/here' => array());
foreach (array('with a secret' => 'invented-secret', 'without a secret' => null, 'with an empty secret' => '') as $kind => $secret) {
	$q = array('marker' => $marker);
	if ($secret !== null) $q['internal'] = array('secret' => $secret);
	$port = rh_start(preg_replace('/\W/', '', $kind), array('Q' => $q), 1);
	$away = array('X-Forwarded-For' => '203.0.113.9');
	foreach ($names as $event => $params) {
		$b = json_encode(array('event' => $event, 'params' => $params, '_timestamp' => time()));
		$r = ev_post($port, $b, $away);
		check("$kind: $event from outside, not signed", $r[0], $secret ? 401 : 403);
		check("$kind: $event from outside, nothing of the settings", strpos($r[1], $marker), false);
		$r = ev_post($port, $b, array('Host' => 'localhost'));
		check("$kind: $event from this machine, not signed", $r[0], 401);
	}
	$b = json_encode(array('event' => 'call/user/func', 'params' => array('Q_Config', 'getAll'), '_timestamp' => time()));
	if ($secret) {
		$r = ev_post($port, $b, $away + array('X-Q-HMAC' => hash_hmac('sha1', $b, $secret)));
		check("$kind: signed, from outside, a function of PHP", $r, array(404, '{"error":"Unknown event"}'));
		$r = ev_post($port, $b, $away + array('X-Q-HMAC' => hash_hmac('sha1', $b, 'other')));
		check("$kind: signed with another secret", $r[0], 401);
	}
	check("$kind: a signature of another type", ev_post($port, '{"event":"a/b","Q.sig":["x"]}', $away)[0], $secret ? 401 : 403);
	check("$kind: an event of another type", ev_post($port, '{"event":["a"]}', $away)[0], 400);
	check("$kind: a message id of another type", ev_post($port, '{"event":"a/b","_msgId":["a"]}', $away)[0], 400);
	check("$kind: still serving", rh_get($port, '/')['status'], 200);
}

// ── A handler of the application still runs, signed as Q::handleUsingRemote() signs ──
mkdir("$base/handlers/greet", 0700, true);
file_put_contents("$base/handlers/greet/visitor.php",
	'<?php function greet_visitor(&$params, &$result) { return array("hello" => $params["name"]); }');
$port = rh_start('handler', array('Q' => array('internal' => array('secret' => 's1'))), 1);
$send = function ($more, $headers = array(), $secret = 's1', $event = 'greet/visitor') use ($port) {
	$b = json_encode(array('event' => $event, 'params' => array('name' => 'Ann')) + $more);
	return ev_post($port, $b, $headers + array('X-Q-HMAC' => hash_hmac('sha1', $b, $secret)));
};
$away = array('X-Forwarded-For' => '203.0.113.9');
$now = array('_timestamp' => time(), '_msgId' => 'm1');
check('a handler of the application, signed', $send($now, $away), array(200, '{"hello":"Ann"}'));
check('the same message again', $send($now, $away), array(200, '{"_duplicate":true,"_msgId":"m1"}'));
$plain = array('_timestamp' => time());
check('a message without an id', $send($plain, $away)[1], '{"hello":"Ann"}');
check('the same one again', strpos($send($plain, $away)[1], '"_duplicate":true') !== false, true);
check('a message of an hour ago', $send(array('_timestamp' => time() - 3600), $away)[0], 401);
check('a message of an hour ahead', $send(array('_timestamp' => time() + 3600), $away)[0], 401);
check('a message without its time', $send(array(), $away)[0], 401);
check('an event without a handler', $send(array('_timestamp' => time()), $away, 's1', 'none/such')[0], 404);
check('a name with a path in it', $send(array('_timestamp' => time()), $away, 's1', '../web/index')[0], 404);

// ── Taken once, whichever server on the port answers, and across a reload ──
$count = function ($port, $n, $b) {
	$ran = 0;
	for ($i = 0; $i < $n; ++$i) if (strpos(ev_post($port, $b, array('X-Q-HMAC' => hash_hmac('sha1', $b, 's1')))[1], 'hello') !== false) ++$ran;
	return $ran;
};
$message = function ($id) { return json_encode(array('event' => 'greet/visitor', 'params' => array('name' => 'Ann'), '_timestamp' => time(), '_msgId' => $id)); };
$port = rh_start('several', array('Q' => array('internal' => array('secret' => 's1'), 'webserver' => array('instances' => 4))), 1);
check('four servers were started', eventually(function () use ($base) { return count(glob("$base/several*.pid")); }, 4), 4);
sleep(3); // all four listen
check('one message, sent 24 times to four servers, runs once', $count($port, 24, $message('several')), 1);
foreach (array(1, 2, 3) as $i) if ($pid = (int) @file_get_contents("$base/several.$i.pid")) posix_kill($pid, SIGTERM);

$port = rh_start('reload', array('Q' => array('internal' => array('secret' => 's1'))), 1);
$b = $message('reload');
check('before a reload', $count($port, 1, $b), 1);
posix_kill(rh_server_pid('reload'), SIGHUP);
check('it starts again', rh_says('reload', '[HTTP] Listening', 2), true);
for ($i = 0; $i < 40 and !($s = @stream_socket_client("tcp://127.0.0.1:$port", $e, $m, 1)); ++$i) usleep(250000);
if ($s) fclose($s);
check('the same message after a reload', $count($port, 1, $b), 0);
check('another one after a reload', $count($port, 1, $message('reload2')), 1);

// ── Where the ids cannot be kept ──
file_put_contents("$base/file", '');
$port = rh_start('nodir', array('Q' => array('internal' => array('secret' => 's1', 'seenDir' => "$base/file"))), 1);
check('one server: it remembers by itself', $count($port, 3, $message('nodir')), 1);
$port = rh_start('nodir2', array('Q' => array('internal' => array('secret' => 's1', 'seenDir' => "$base/file"), 'webserver' => array('reusePort' => true))), 1);
$b = $message('nodir2');
check('several: refused, not run twice', ev_post($port, $b, array('X-Q-HMAC' => hash_hmac('sha1', $b, 's1')))[0], 503);

// ── Without a secret, only from this machine itself, signed with its own ──
require_once dirname(__DIR__) . '/src/Q.php';
define('APP_DIR', $base);
$port = rh_start('own', array('Q' => array('x' => 1)), 1);
$send = function ($headers) use ($port) {
	$b = json_encode(array('event' => 'greet/visitor', 'params' => array('name' => 'Ann'), '_timestamp' => time(), '_msgId' => uniqid()));
	return ev_post($port, $b, $headers + array('X-Q-HMAC' => hash_hmac('sha1', $b, Q_Utils::generateLocalSecret())));
};
check('no secret, this machine, signed with its own', $send(array('Host' => 'localhost')), array(200, '{"hello":"Ann"}'));
check('no secret, behind a proxy that names no visitor', $send(array())[0], 403);
check('no secret, from outside', $send(array('Host' => 'localhost') + $away)[0], 403);

rh_finish();
