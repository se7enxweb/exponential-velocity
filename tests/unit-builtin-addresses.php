<?php

/**
 * Who may ask for the server's own addresses (Q_WebServer_Builtin).
 *
 * Every address is asked for by five kinds of caller, over HTTP/1.1 and, where
 * curl can, over HTTP/2: a visitor whose address a proxy passed on; a visitor
 * behind a proxy that passes on only the host asked for; a program on this
 * machine; a holder of the dashboard token; and a holder of a wrong one.
 *
 * QBIX_BUILTIN_TABLE=1 prints the whole table.
 *
 *   php tests/unit-builtin-addresses.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('builtin');
file_put_contents("$root/index.php", '<?php echo "APPLICATION ", $_SERVER["REQUEST_URI"];');
mkdir("$root/Q/own", 0755, true);
file_put_contents("$root/Q/own/a.css", 'site css');
mkdir("$base/handlers/greet", 0755, true);
file_put_contents("$base/handlers/greet/visitor.php", '<?php function greet_visitor(&$params, &$result) { return "hi"; }');

$tls = rh_free_port();
$GLOBALS['rh_extra_args'] = array('--https-port=' . $tls);
$port = rh_start('b', array('Q' => array(
	'marker' => 'INVENTED-SETTING', 'internal' => array('secret' => 's1'), 'dashboard' => array('token' => 'tok1'),
	'panel' => array('defaultLocalOnly' => false), // as with a password chosen: the page shows its sign-in form
	'web' => array('http2' => array('enabled' => true)))), 1);
$GLOBALS['rh_extra_args'] = array();

function ba_ask($port, $method, $path, $headers, $body = '')
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $e, $m, 5);
	stream_set_timeout($s, 6);
	$h = '';
	foreach ($headers as $k => $v) $h .= "$k: $v\r\n";
	fwrite($s, "$method $path HTTP/1.1\r\n{$h}Connection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
	$r = '';
	while (!feof($s)) { $x = fread($s, 65536); if ($x === '' or $x === false) { if (stream_get_meta_data($s)['timed_out']) break; continue; } $r .= $x; }
	fclose($s);
	$p = explode("\r\n\r\n", $r, 2);
	return array((int) substr($r, 9, 3), $p[1] ?? '');
}

$callers = array(
	'visitor' => array('Host' => 'a.test', 'X-Forwarded-For' => '203.0.113.9'),
	'by proxy' => array('Host' => 'a.test'),
	'wrong token' => array('Host' => 'a.test', 'X-Forwarded-For' => '203.0.113.9', 'Authorization' => 'Bearer nope'),
	'token' => array('Host' => 'a.test', 'X-Forwarded-For' => '203.0.113.9', 'Authorization' => 'Bearer tok1'),
	'machine' => array('Host' => '127.0.0.1'),
);
// address => array(method, what outside callers get)
$rows = array(
	array('GET', '/Q/health', 200), array('GET', '/Q/panel', 200), array('GET', '/Q/panel/(tab)/logs', 200),
	array('GET', '/Q/dashboard', 403), array('GET', '/Q/dashboard/', 403), array('GET', '/Q/stats', 403), array('GET', '/Q/metrics', 403),
	array('GET', '/Q/attestation', 403), array('GET', '/Q/trust', 403), array('GET', '/Q/phpinfo', 403), array('GET', '/Q/cluster/status', 403),
	array('POST', '/Q/cluster/join', 403), array('GET', '/Q/sync/identity', 404), array('POST', '/Q/event', 400), array('GET', '/Q/event', 'x'),
	array('GET', '/Q/docs', 403), array('GET', '/Q/docs/', 403), array('GET', '/Q/docs/index.json', 403), array('GET', '/Q/docs/raw/README.md', 403), array('GET', '/Q/docs/raw/panel.md', 403),
	array('POST', '/Q/api/images/zip', 403), array('POST', '/Q/api/auth/login', 200), array('GET', '/Q/api/system', 401), array('GET', '/Q/api/logs', 401),
	array('POST', '/Q/api/playground/run', 401), array('GET', '/Q/api/none', 401), array('GET', '/Q/ws', 403), array('GET', '/Q/ws/shell', 'x'),
	array('GET', '/Q/shell/shell.js', 200), array('GET', '/Q/socket.js', 200), array('GET', '/Q/logo.svg', 200), array('GET', '/Q/favicon.svg', 200), array('GET', '/Q/manifest.webmanifest', 200),
	array('GET', '/Q/plugins/none.js', 'x'), array('GET', '/Q/own/a.css', 200), array('GET', '/Q/anything/new', 403), array('GET', '/Q/', 403),
	array('GET', '/.well-known/qbix.json', 200), array('GET', '/.well-known/openapi.json', 200), array('GET', '/.well-known/mcp.json', 200), array('GET', '/.well-known/acme-challenge/none-such-token', 'x'),
);
$table = array();
foreach ($rows as $r) {
	list($method, $path, $want) = $r;
	foreach ($callers as $who => $h) {
		$a = ba_ask($port, $method, $path, $h, $method === 'POST' ? '{}' : '');
		$table["$method $path"][$who] = $a[0];
		if ($want !== 'x' and in_array($who, array('visitor', 'by proxy', 'wrong token'), true)) check("$method $path: $who", $a[0], $want);
		if ($who !== 'token' and $who !== 'machine') check("$method $path: $who, no settings in the answer", strpos($a[1], 'INVENTED-SETTING'), false);
	}
	if ($want === 403 and !in_array($path, array('/Q/cluster/join', '/Q/anything/new', '/Q/', '/Q/api/images/zip'), true)) {
		check("$method $path: token", $table["$method $path"]['token'], 200);
		check("$method $path: machine", $table["$method $path"]['machine'], $path === '/Q/phpinfo' ? 403 : 200);
	}
}
check('health tells a visitor nothing else', trim(ba_ask($port, 'GET', '/Q/health', $callers['visitor'])[1]), '{"status":"ok"}');
check('health tells a visitor behind a proxy nothing else', trim(ba_ask($port, 'GET', '/Q/health', $callers['by proxy'])[1]), '{"status":"ok"}');
check('a browser is sent to the sign-in page', ba_ask($port, 'GET', '/Q/metrics', $callers['visitor'] + array('Accept' => 'text/html'))[0], 302);
foreach (array('X-Real-IP', 'Forwarded', 'Via', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'CF-Connecting-IP') as $name)
	check("a request with $name is not this machine's", ba_ask($port, 'GET', '/Q/stats', array('Host' => 'localhost', $name => '127.0.0.1'))[0], 403);
check('an address of this machine in X-Forwarded-For is not this machine', ba_ask($port, 'GET', '/Q/stats', array('Host' => 'localhost', 'X-Forwarded-For' => '127.0.0.1'))[0], 403);

$curl = strpos((string) shell_exec('curl -V 2>/dev/null'), 'HTTP2') !== false;
if ($curl) foreach ($rows as $r) {
	list($method, $path, $want) = $r;
	if ($method !== 'GET' and $path !== '/Q/event' and $path !== '/Q/api/images/zip') continue;
	foreach (array('visitor' => '-H "X-Forwarded-For: 203.0.113.9"', 'by proxy' => '') as $who => $h) {
		$o = explode(' ', trim((string) shell_exec("curl -sk --http2 -m 8 -o /dev/null -w '%{http_version} %{http_code}' -X $method " . ($method === 'POST' ? "-d '{}' " : '')
			. "$h --resolve a.test:$tls:127.0.0.1 " . escapeshellarg("https://a.test:$tls$path"))));
		$table["$method $path"]["h2 $who"] = (int) ($o[1] ?? 0);
		if ($want !== 'x' and ($o[0] ?? '') === '2') check("HTTP/2 $method $path: $who", (int) $o[1], $want);
	}
}

// ── The default key of the panel ──
$b = '{"password":"panel"}';
$plain = rh_start('d', array('Q' => array('x' => 1)), 1);
check('the default key from outside', ba_ask($plain, 'POST', '/Q/api/auth/login', $callers['visitor'], $b)[0] === 200, false);
check('the default key behind a proxy', ba_ask($plain, 'POST', '/Q/api/auth/login', $callers['by proxy'], $b)[0] === 200, false);
check('the default key from this machine', ba_ask($plain, 'POST', '/Q/api/auth/login', $callers['machine'], $b)[0], 200);
$any = rh_start('e', array('Q' => array('panel' => array('defaultLocalOnly' => false), 'dashboard' => array('local' => false),
	'webserver' => array('builtin' => array('visitors' => array('/Q/docs' => true, '/Q/docs/' => true, '/Q/shell/' => false,
		'/.well-known/openapi.json' => false, '/.well-known/mcp.json' => false))))), 1);
check('the default key from outside, where it is allowed', ba_ask($any, 'POST', '/Q/api/auth/login', $callers['visitor'], $b)[0], 200);
check('Q.dashboard.local false: this machine is asked for a credential', ba_ask($any, 'GET', '/Q/stats', $callers['machine'])[0], 403);
check('an address opened by the settings', ba_ask($any, 'GET', '/Q/docs/raw/panel.md', $callers['visitor'])[0], 200);
check('an address closed by the settings', ba_ask($any, 'GET', '/Q/shell/shell.js', $callers['visitor'])[0], 403);
foreach (array('openapi.json', 'openapi', 'mcp.json', 'mcp') as $f) {
	check("$f closed by the settings", ba_ask($any, 'GET', "/.well-known/$f", $callers['visitor'])[0], 403);
	check("$f is public otherwise", ba_ask($plain, 'GET', "/.well-known/$f", $callers['visitor'])[0], 200);
}
check('qbix.json is not affected', ba_ask($any, 'GET', '/.well-known/qbix.json', $callers['visitor'])[0], 200);

// ── A server on a loopback address says once that a proxy may stand before it ──
$said = 'set Q.dashboard.local to false';
rh_says('d', $said);
check('the start says it', substr_count(rh_log('d'), $said), 1);
check('not when the setting is there', substr_count(rh_log('e'), $said), 0);
$GLOBALS['rh_extra_args'] = array('--host=0.0.0.0');
rh_get(rh_start('f', array('Q' => array('x' => 1)), 1), '/');   // answered: the start is over
check('not when it listens on every address', substr_count(rh_log('f'), $said), 0);

if (getenv('QBIX_BUILTIN_TABLE')) foreach ($table as $k => $t) {
	echo "ROW\t$k";
	foreach (array('visitor', 'by proxy', 'wrong token', 'token', 'machine', 'h2 visitor', 'h2 by proxy') as $w) echo "\t", $t[$w] ?? '-';
	echo "\n";
}
rh_finish();
