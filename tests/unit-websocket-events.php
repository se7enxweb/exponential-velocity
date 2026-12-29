<?php
/**
 * Which handlers the messages of a WebSocket client run (docs/websocket.md).
 *   A. With Q.webserver.sockets.events: those listed there.
 *   B. Without: the one of the event's name, unless it is there for something
 *      else -- a page, a hook, a scheduled task, a room, a namespace, Q/.
 *   C. In a room: its events, but init, join, leave, tick and destroy only
 *      from the server. The answer to a call only from the client asked.
 *   D. Namespaces: connect.php lets a client in or not, and nothing outside
 *      handlers/ is looked up.
 *
 *   php tests/unit-websocket-events.php
 */
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
if (!function_exists('pcntl_fork')) rh_skip('needs pcntl');
list($base, $root) = rh_setup('websocket-events');
$ran = "$base/ran";
file_put_contents($ran, '');
chmod($ran, 0666);
$put = function ($n, $code = '') use ($base, $ran) {
	if (!is_dir($d = dirname("$base/handlers/$n"))) mkdir($d, 0777, true);
	file_put_contents("$base/handlers/$n.php", "<?php\nfunction " . str_replace(array('/', '-'), '_', $n) . "(&\$p, &\$r) {"
		. " file_put_contents('$ran', '$n' . (empty(\$p['data']) ? '' : json_encode(\$p['data'])) . ' ', FILE_APPEND); $code }\n");
};
foreach (array('chat/message', 'chat/read-all', 'counter', 'Q/internal', 'jobs/clean', 'jobs/plain', 'hooks/before', 'hooks/after', 'app/lost', 'app/lost/note', 'fixed/one', 'remote/pay',
	'page/open/get', 'page/closed/post', 'page/closed/helper', 'page/deleted/delete', 'news/show', 'news/show/response', 'admin/delete', 'admin/deep/er', 'open/say', 'bye', 'hello',
	'c/room/init', 'c/room/leave', 'c/room/tick', 'c/room/destroy', 'c/room/message', 'c/room/delete', 'c/room/deep/er') as $n) $put($n);
$put('page/closed/validate', 'http_response_code(403); exit;');
$put('admin/connect', 'return isset($p["data"]["token"]);');
$put('c/join', '$p["socket"]->join("c/one", array("userId" => 7));');
$put('c/room/join', '$p["room"]->reply(array("event" => "in"));');
$put('ask', '$r = $p["socket"]->where(array()); file_put_contents("' . $ran . '", "answer:" . json_encode($r) . " ", FILE_APPEND);');
mkdir("$base/outside");
file_put_contents("$base/outside/connect.php", "<?php file_put_contents('$ran', 'OUTSIDE ', FILE_APPEND);");

$open = function ($path = '/') use (&$port) {
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 3);
	fwrite($s, "GET $path HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\n\r\n");
	$head = '';
	while (substr($head, -4) !== "\r\n\r\n" and ($c = fread($s, 1)) !== false and $c !== '') $head .= $c;
	return $s;
};
$raw = function ($s, $m) {
	$l = strlen($m);
	fwrite($s, chr(0x81) . ($l < 126 ? chr(0x80 | $l) : chr(0x80 | 126) . pack('n', $l)) . "\0\0\0\0" . $m);   // masked with zeroes
};
$say = function ($s, $event, $more = array()) use ($raw) { $raw($s, json_encode(array('event' => $event, 'data' => array('x' => 1)) + $more)); };
/** The next message from the server, '' after $wait seconds without one. */
$hear = function ($s, $wait = 3) {
	$r = array($s); $w = $e = null;
	if (!stream_select($r, $w, $e, (int) $wait, (int) (($wait - (int) $wait) * 1e6))) return '';
	$h = (string) fread($s, 2);
	if (strlen($h) < 2) return '';
	$l = ord($h[1]);
	if ($l === 126) $l = unpack('n', fread($s, 2))[1];
	return $l ? (string) stream_get_contents($s, $l) : '';
};
/** What has run by the time that nothing more does. */
$since = function ($expect = 0) use ($ran) {
	for ($i = 0, $last = null; $i < 60; ++$i) {
		usleep(100000);
		$r = trim((string) file_get_contents($ran));
		if ($r === $last and $i > 4 and ($expect === 0 or count(explode(' ', $r)) >= $expect)) break;
		$last = $r;
	}
	file_put_contents($ran, '');
	return $r;
};
$settings = array('routes' => array('fixed/$x' => array('module' => 'fixed', 'action' => 'one'), '$module/$action' => new stdClass),
	'scheduler' => array('clean' => array('handler' => 'jobs/clean', 'times' => array('03:33'), 'monthdays' => array(31))),
	'handlersBeforeEvent' => array('chat/message' => array('hooks/before')), 'handlersAfterEvent' => array('chat/message' => 'hooks/after'),
	'handlersUsingRemote' => array('remote/pay' => array('baseUrl' => 'http://127.0.0.1:9')));
$start = function ($name, $sockets) use (&$port, $settings) {
	$port = rh_start($name, array('Q' => $settings + array('webserver' => array('sockets' => $sockets + array('rooms' => array('c/$room' => array('handler' => 'c/room'))),
		'fallback' => array('handler' => 'app/lost')))), 2);
};
$x = '{"x":1}';

// ── B: no list ──
$start('nolist', array('events' => array('_connect' => 'hello', '_disconnect' => 'bye')));
check('no list: recommended at the start', rh_says('nolist', 'no list of events'), true);
$s = $open();
$say($s, 'counter');
check('no list: an event by its name', $since(2), "hello counter$x");
$say($s, 'chat/message');
check('no list: with its hooks', $since(3), "hooks/before$x chat/message$x hooks/after$x");
foreach (array('chat/read-all', 'jobs/plain', 'open/say') as $e) $say($s, $e);
check('no list: others', $since(3), "chat/read-all$x jobs/plain$x open/say$x");
$no = array('Q/internal', 'q/internal', 'jobs/clean', 'hooks/before', 'hooks/after', 'app/lost', 'app/lost/note', 'fixed/one', 'remote/pay', 'page/open/get', 'page/closed/post', 'page/closed/validate',
	'page/closed/helper', 'page/deleted/delete', 'news/show/response', 'c/room/message', 'c/room/join', 'admin/connect', 'admin/delete', 'admin/deep/er', 'hello', 'bye', '_connect', '_disconnect',
	'../outside/connect', 'chat/../admin/delete', '/counter', 'counter/', 'chat//message', "counter\n", "counter\0", 'chat\\message', '', str_repeat('a', 129));
foreach ($no as $e) $say($s, $e);
$raw($s, '{"event":["counter"]}'); $raw($s, '{"event":{"a":1}}'); $raw($s, '{"event":5}'); $raw($s, '"counter"'); $raw($s, '7'); $raw($s, '{"ack":[1]}'); $raw($s, '{"ack":{"a":1},"data":1}');
$raw($s, '{"event":"counter","data":' . str_repeat('[', 70) . str_repeat(']', 70) . '}');
$say($s, 'counter');
check('no list: none of the others, and the connection goes on', $since(1), "counter$x");
rh_says('nolist', 'event page/closed/post not run');
$log = rh_log('nolist');
$say($s, 'hooks/before'); $say($s, 'counter'); $since(1);
check('no list: named in the log', array(substr_count(rh_log('nolist'), 'event hooks/before not run'), strpos($log, 'event page/closed/post not run') !== false), array(1, true));
check('no list: no error of PHP', preg_match('/TypeError|uncaught|Fatal/i', $log), 0);
fclose($s);
$since();
rh_stop($GLOBALS['rh']['servers']['nolist']);

// ── A: a list ──
$start('list', array('events' => array('_connect' => 'hello', 'say' => 'open/say', 'jobs/clean' => 'jobs/clean', 'a:b' => 'counter', 'admin/delete' => 'admin/delete', 'off' => false, 'c/join' => 'c/join', 'ask' => 'ask')));
$s = $open();
$say($s, 'say'); $say($s, 'jobs/clean'); $say($s, 'a:b');
check('a list: what is in it', $since(4), "hello open/say$x jobs/clean$x counter$x");
foreach (array('counter', 'open/say', 'chat/message', 'off', 'page/open/get', 'admin/delete') as $e) $say($s, $e);
check('a list: nothing else', $since(), '');
check('a list: no recommendation', strpos(rh_log('list'), 'no list of events'), false);

// ── C ──
$say($s, 'ask');
$call = json_decode($hear($s), true);
$t = $open();
$since(1);
$raw($t, json_encode(array('ack' => $call['ack'], 'data' => 'theirs')));
usleep(400000);
$raw($s, json_encode(array('ack' => $call['ack'], 'data' => 'mine')));
check('the answer to a call: from the client asked', $since(1), 'answer:"mine"');
$say($s, 'c/join');
check('room: joined', array($since(3), json_decode($hear($s), true)['event'] ?? null), array("c/join$x c/room/init c/room/join{\"userId\":7}", 'in'));
$say($t, 'c/join');
check('room: another', array($since(3), json_decode($hear($t), true)['event'] ?? null), array("hello c/join$x c/room/join{\"userId\":7}", 'in'));
foreach (array('_join', 'join', 'JOIN', 'c/join', 'c/room/join', 'leave', '_leave', '_init', 'init', 'tick', '_tick', 'destroy', '_destroy', '_shutdown', 'shutdown', '__shutdown', '_message', '_disconnect',
	'c/_join', '../../counter', 'counter', 'admin/delete', '') as $e) $say($t, $e);
$raw($t, '{"event":["message"]}');
$say($s, 'message'); $say($s, 'c/message');  $say($s, 'c/room/message'); $say($s, 'delete'); $say($s, 'deep/er');
check('room: its events, the server\'s own not from a member', $since(5), "c/room/message$x c/room/message$x c/room/message$x c/room/delete$x c/room/deep/er$x");
fclose($t);
check('room: a member leaves', $since(1), 'c/room/leave');
fclose($s);
$since(1);

// ── D: Socket.IO ──
$io = function () use ($open, $hear) { $s = $open('/socket.io/?EIO=4&transport=websocket'); $hear($s); return $s; };
$s = $io();
$raw($s, '40');
check('Socket.IO: the default namespace', substr($hear($s), 0, 9), '40{"sid":');
$raw($s, '42["say",{"x":1}]');
check('Socket.IO: an event', $since(2), "hello open/say$x");
$raw($s, '42/admin,["delete",{"x":1}]'); $raw($s, '42["admin/delete",{"x":1}]');
check('namespace: nothing before it is asked for', $since(), '');
$raw($s, '40/admin,');
check('namespace: refused', array($hear($s), $since(1)), array('44/admin,{"message":"Not allowed"}', 'admin/connect'));
$raw($s, '42/admin,["delete",{"x":1}]'); $raw($s, '42["admin/delete",{"x":1}]');
check('namespace: ...and its events', $since(), '');
$raw($s, '40/admin,{"token":"t"}');
check('namespace: let in', array(substr($hear($s), 0, 16), $since(1)), array('40/admin,{"sid":', 'admin/connect{"token":"t"}'));
$raw($s, '42/admin,["delete",{"x":1}]');
check('namespace: ...and its events run', $since(1), "admin/delete$x");
$raw($s, '40/admin,');
$hear($s); $since(1);
$raw($s, '42/admin,["delete",{"x":1}]');
check('namespace: refused the next time', $since(), '');
foreach (array('/../outside', '/admin/../../outside', '/./admin', '//admin', '/admin/', '/Q', '/q/x', '/_x', "/a\0b", '/' . str_repeat('a', 129), '/admin?token=t') as $ns) $raw($s, "40$ns,{}");
$raw($s, '40/admin'); $raw($s, '42[["say"],1]'); $raw($s, '42{"a":1}'); $raw($s, '43[1]'); $raw($s, '439999999999999999999999[1]');
$raw($s, '40/free,');
check('namespace: only the name of a folder', array(substr($hear($s), 0, 15), $since()), array('40/free,{"sid":', ''));
check('no error of PHP', preg_match('/TypeError|uncaught|Fatal/i', rh_log('list')), 0);
fclose($s);
rh_stop($GLOBALS['rh']['servers']['list']);
rh_finish();
