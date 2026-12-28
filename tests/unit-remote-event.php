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
	fwrite($s, "POST /Q/event HTTP/1.1\r\nHost: a.test\r\nConnection: close\r\nContent-Type: application/json\r\n{$h}Content-Length: "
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
		$b = json_encode(array('event' => $event, 'params' => $params));
		$r = ev_post($port, $b, $away);
		check("$kind: $event from outside, not signed", $r[0], $secret ? 401 : 403);
		check("$kind: $event from outside, nothing of the settings", strpos($r[1], $marker), false);
		$r = ev_post($port, $b);
		check("$kind: $event from this machine, not signed", $r[0], 401);
	}
	$b = json_encode(array('event' => 'call/user/func', 'params' => array('Q_Config', 'getAll')));
	if ($secret) {
		$r = ev_post($port, $b, $away + array('X-Q-HMAC' => hash_hmac('sha1', $b, $secret)));
		check("$kind: signed, from outside, a function of PHP", $r, array(200, 'null'));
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
$b = json_encode(array('event' => 'greet/visitor', 'params' => array('name' => 'Ann')));
check('a handler of the application, signed', ev_post($port, $b, array('X-Q-HMAC' => hash_hmac('sha1', $b, 's1'))), array(200, '{"hello":"Ann"}'));

rh_finish();
