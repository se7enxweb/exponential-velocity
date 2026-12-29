<?php
/**
 * The pages of Q.routes and fallback.handler (docs/routing.md): validate, the
 * handler for the method, and response run in this order. The same however
 * they are run: loaded beforehand (Q.handlers.preload) or not, without the
 * source transform, without fork, with --app.
 *   A. The order, and pages that lack one of the three.
 *   B. A validate that refuses: nothing else runs, whatever the method.
 *   C. ...nor by another spelling of the address, or over HTTP/2.
 * For WebSocket messages see unit-websocket-events.php.
 *
 *   php tests/unit-handler-pages.php
 *   QBIX_PLATFORM_DIR=/path/to/Platform/platform php tests/unit-handler-pages.php    with the Platform too
 */
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
foreach (array('Hpack', 'Frame') as $c) require_once __DIR__ . "/../src/Q/WebServer/Http2/$c.php";
list($base, $root) = rh_setup('handler-pages');
$ran = "$base/ran";
$put = function ($page, $code, $name = null) use ($base, $ran) {
	if (!is_dir(dirname("$base/handlers/$page"))) mkdir(dirname("$base/handlers/$page"), 0777, true);
	$name = $name ?: str_replace(array('/', '-'), '_', $page);
	if (basename($page) !== 'validate') $code = "file_put_contents('$ran', '$page ', FILE_APPEND); $code";
	file_put_contents("$base/handlers/$page.php", "<?php\nfunction $name(&\$params, &\$result) { $code }\n");
};
$put('t/all/validate', 'if (empty($_SERVER["HTTP_AUTHORIZATION"])) { http_response_code(401); Q_Response::header("X-Why: no"); echo "sign in"; exit; } echo "1";');
$put('t/all/get', 'echo "2";');
$put('t/all/post', 'http_response_code(201); echo "p";');
$put('t/all/response', 'echo "3";');
$put('t/last/response', 'echo "only response";');
$put('t/exit/get', 'ob_start(); echo "before"; if (1) exit; echo "after";');
$put('t/exit/response', 'echo "never";');
$put('t/say/get', 'exit("said");');
$put('t/form/post', 'echo "posted";');
$put('t/wrong/get', 'echo "x";', 'some_other_name');
$put('t/fail/get', 'throw new Exception("internal detail");');
$put('t/lost/response', 'http_response_code(404); echo "lost";');
$put('t/open/get', 'echo "open";');
// Answers the response cache may keep, one of them behind a validate.
$put('t/kept/validate', 'if (empty($_SERVER["HTTP_X_KEY"])) { http_response_code(403); exit; }');
foreach (array('kept', 'plain') as $p) $put("t/$p/get", 'Q_Response::header("Cache-Control: public, max-age=60"); echo "for you";');
$put('t/bakes/get', 'Q_Response::header("Set-Cookie: sid=1; Path=/"); Q_Response::setCookie("a", "2"); setcookie("b", "3"); echo "baked";');
// The check as a hook of the page's event.
$put('t/hooked/get', 'Q_Response::header("Cache-Control: public, max-age=60"); echo "for you";');
file_put_contents("$base/handlers/t/check.php", '<?php function t_check(&$p, &$r) { if (empty($_SERVER["HTTP_X_KEY"])) { http_response_code(403); exit; } }');
// For HEAD: one with a handler of its own, and streams that never end by themselves.
$put('t/own/get', 'echo "of get";');
$put('t/own/head', 'Q_Response::header("X-Own: yes"); echo "of head";');
$beat = "$base/beat";   // written before the flush(), which is where a page in the server's own process ends
$put('t/events/get', 'Q_Response::header("Content-Type: text/event-stream"); while (true) { echo "data: 1\n\n"; file_put_contents("' . $beat . '", microtime(true)); @ob_flush(); flush(); usleep(50000); }');
$put('t/closes/get', 'Q_Response::header("Content-Type: text/event-stream"); while (@ob_end_clean()); while (true) { echo "data: 1\n\n"; file_put_contents("' . $beat . '", microtime(true)); flush(); usleep(50000); }');
$put('t/sleeps/get', 'Q_Response::header("Content-Type: text/event-stream"); while (true) { try { echo "data: 1\n\n"; file_put_contents("' . $beat . '", microtime(true)); sleep(30); } catch (\\Throwable $e) {} }');
$put('t/slow/get', 'Q_Response::header("X-Slow: yes"); echo "s"; usleep(1500000); echo "low";');
// Those that refuse, each in its way.
$refuse = array('exits' => array('http_response_code(403); echo "no"; exit;', 403),
	'throws' => array('throw new Exception("not you");', 500), 'sets' => array('http_response_code(403); echo "no";', 403),
	'goes' => array('header("Location: /login"); return;', 302), 'leads' => array('Q_Response::header("Location: /login"); return;', 302),
	'other' => array('header("Location: /login", true, 303); return;', 303), 'line' => array('header("HTTP/1.1 403 Forbidden"); return;', 403),
	'moves' => array('http_response_code(302); Q_Response::header("Location: /elsewhere");', 302),
	'says' => array('return false;', 403), 'broken' => array('', 500), 'user-list' => array('http_response_code(403); exit;', 403));
$verbs = array('get', 'head', 'post', 'options', 'frob', 'response');
foreach ($refuse as $name => $r) {
	$put("t/$name/validate", $r[0], $name === 'broken' ? 'yet_another_name' : null);
	foreach ($verbs as $v) $put("t/$name/$v", 'echo "secret";');
}
$ask = function ($path, $method = 'GET', $headers = '') use (&$port) {
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 10);
	fwrite($s, "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n$headers\r\n");
	$r = explode("\r\n\r\n", (string) stream_get_contents($s), 2) + array('', '');
	return array((int) substr($r[0], 9, 3), $r[1], $r[0]);
};
/** What has run since it was last asked. */
$since = function () use ($ran) { clearstatcache(); $r = (string) @file_get_contents($ran); @file_put_contents($ran, ''); @chmod($ran, 0666); return trim($r); };
$tls = rh_free_port();
$secure = array();
if (extension_loaded('openssl')) {
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => 'localhost'), $key), null, $key, 2);
	openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
	file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
	$secure = array('http2' => array('enabled' => true), 'https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem"));
}
/** A request over HTTP/2: how much came back, or null. */
$h2 = function ($path) use ($tls) {
	$F = 'Q_WebServer_Http2_Frame';
	$ctx = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false, 'alpn_protocols' => 'h2')));
	$s = @stream_socket_client("ssl://127.0.0.1:$tls", $en, $es, 5, STREAM_CLIENT_CONNECT, $ctx);
	if (!$s) return null;
	$hpack = new Q_WebServer_Http2_Hpack();
	fwrite($s, "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" . $F::build($F::SETTINGS, 0, 0, '') . $F::build($F::HEADERS, $F::FLAG_END_HEADERS | $F::FLAG_END_STREAM, 1,
		$hpack->encode(array(array(':method', 'GET'), array(':scheme', 'https'), array(':authority', '127.0.0.1'), array(':path', $path)))));
	stream_set_timeout($s, 5);
	while (strlen($h = (string) stream_get_contents($s, 9)) === 9) {
		$n = unpack('N', "\0" . substr($h, 0, 3))[1];
		$body = $n ? (string) stream_get_contents($s, $n) : '';
		if (ord($h[3]) !== $F::HEADERS) continue;
		foreach ($hpack->decode($body) as $f) if ($f[0] === ':status') return (int) $f[1];
	}
	return null;
};
$ini = "$base/ini";
mkdir($ini);
file_put_contents("$ini/nofork.ini", "disable_functions=pcntl_fork\n");
// Without workers either, as there is no way to start one.
@mkdir("$ini/none");
file_put_contents("$ini/none/none.ini", "disable_functions=pcntl_fork,proc_open\n");
$ways = array('as is' => array(), 'preload' => array('handlers' => array('preload' => true)),
	'no transform' => array('compat' => array('skipSourceCodeTransform' => true)), 'no fork' => array(), 'no fork, no transform' => array('compat' => array('skipSourceCodeTransform' => true)), 'no fork, preload' => array('handlers' => array('preload' => true)),
	'no fork, no pool' => array(), 'no fork, no pool, preload' => array('handlers' => array('preload' => true), 'compat' => array('skipSourceCodeTransform' => true)),
	'--app' => array());
$n = 0;
foreach ($ways as $how => $c) {
	$c += array('handlersBeforeEvent' => array('t/hooked/get' => array('t/check')), 'routes' => array('$module/$action' => new stdClass), 'webserver' => array('fallback' => array('handler' => 't/lost')));
	$c['web'] = $secure + array('cache' => array('enabled' => true, 'dir' => "$base/cache$n"));
	$GLOBALS['rh_extra_args'] = $secure ? array("--https-port=$tls") : array();
	if ($how === '--app') $GLOBALS['rh_extra_args'][] = "--app=$base";
	$fork = strpos($how, 'no fork') !== 0;
	if (!$fork) putenv('PHP_INI_SCAN_DIR=' . PHP_CONFIG_FILE_SCAN_DIR . ":$ini" . (strpos($how, 'no pool') ? '/none' : ''));
	$port = rh_start($name = 'pages' . ++$n, array('Q' => $c), strpos($how, 'no pool') ? 0 : 2);
	putenv('PHP_INI_SCAN_DIR');
	$since();
	// ── A ──
	$auth = "Authorization: Bearer x\r\n";
	check("$how: validate, get, response", array_slice($ask('/t/all', 'GET', $auth), 0, 2), array(200, '123'));
	check("$how: validate, post, response", array_slice($ask('/t/all', 'POST', $auth . "Content-Length: 0\r\n"), 0, 2), array(201, '1p3'));
	$since();
	list($status, $body, $head) = $ask('/t/all');
	check("$how: the check of docs/routing.md", array($status, $body, stripos($head, "\r\nx-why: no") !== false, $since()), array(401, 'sign in', true, ''));
	check("$how: only response", array_slice($ask('/t/last'), 0, 2), array(200, 'only response'));
	check("$how: exit ends the page", array_slice($ask('/t/exit'), 0, 2), array(200, 'before'));
	check("$how: exit with a text", array_slice($ask('/t/say'), 0, 2), array(200, 'said'));
	check("$how: a page for another method", array_slice($ask('/t/form'), 0, 2), array(405, 'Method Not Allowed'));
	check("$how: a method it does not have", array_slice($ask('/t/last', 'POST', "Content-Length: 0\r\n"), 0, 2), array(405, 'Method Not Allowed'));
	check("$how: no such page", array($ask('/t/none')[0], $ask('/t/none', 'POST', "Content-Length: 0\r\n")[0], $ask('/t/a.b')[0]), array(404, 404, 404));
	check("$how: a file without its function", $ask('/t/wrong')[0], 500);
	check("$how: ...named in the log", strpos(rh_log($name), 'handlers/t/wrong/get.php does not define the function t_wrong_get()') !== false, true);
	// ── HEAD: the GET without its body ──
	$length = function ($head) { return preg_match('/^content-length: (\d+)/mi', $head, $m) ? (int) $m[1] : null; };
	$since();
	foreach (array('all' => array(3, 't/all/get t/all/response'), 'last' => array(13, 't/last/response'), 'exit' => array(6, 't/exit/get'), 'slow' => array(4, 't/slow/get')) as $page => $want) {
		$get = $ask("/t/$page", 'GET', $auth);
		$since();
		$got = $ask("/t/$page", 'HEAD', $auth);
		check("$how: HEAD of $page", array($got[0], $got[1], $length($got[2]), $since()), array(200, '', $want[0], $want[1]));
		$names = function ($head) { preg_match_all('/^([\w-]+):/m', strtolower($head), $m); sort($m[1]); return $m[1]; };
		check("$how: HEAD of $page: the headers of the GET", $names($got[2]), $names($get[2]));
	}
	$got = $ask('/t/own', 'HEAD');
	check("$how: HEAD with a head.php", array($got[0], $got[1], stripos($got[2], "\r\nx-own: yes") !== false, $since()), array(200, '', true, 't/own/head'));
	check("$how: HEAD without a get.php", array($ask('/t/form', 'HEAD')[0], $ask('/t/none', 'HEAD')[0], $since()), array(405, 404, ''));
	// A page that runs in a worker ends with its flush(), one in a process of its own in any case.
	foreach ($fork ? array('events', 'closes', 'sleeps') : array('events', 'closes') as $page) {
		$t = microtime(true);
		$got = $ask("/t/$page", 'HEAD');
		check("$how: HEAD of the stream $page", array($got[0], $got[1], stripos($got[2], 'text/event-stream') !== false, microtime(true) - $t < 6), array(200, '', true, true));
		usleep(400000);
		$last = (string) @file_get_contents($beat);
		usleep(1300000);
		check("$how: ...which has ended", array($last !== '', (string) @file_get_contents($beat) === $last), array(true, true));
		@unlink($beat);
	}
	check("$how: the next page is answered", $ask('/t/open')[1], 'open');
	list($status, $body) = $ask('/t/fail');
	check("$how: an exception, in the log only", array($status, strpos($body, 'internal detail'), strpos(rh_log($name), 'internal detail') !== false), array(500, false, true));
	check("$how: the fallback's handler", array_slice($ask('/one/two/three'), 0, 2), array(404, 'lost'));
	$since();

	// ── B ──
	foreach ($refuse as $page => $r) {
		foreach (array('GET', 'HEAD', 'POST', 'OPTIONS', 'FROB', 'get', 'RESPONSE', 'VALIDATE') as $method) {
			list($status, $body) = $ask("/t/$page", $method, "Content-Length: 0\r\n");
			// One the server does not take at all is refused before.
			$ok = $status === $r[1] || ($status >= 400 and !in_array($method, array('GET', 'HEAD', 'POST', 'OPTIONS'), true));
			check("$how: $method, validate " . ($page === 'user-list' ? 'of user-list' : $page), array($ok ?: $status, strpos($body, 'secret'), $since()), array(true, false, ''));
		}
	}
	// ── C ──
	foreach (array('/t/../t/sets', '/x/../t/sets', '/t/%2e%2e/t/sets', '/t%2Fsets', '/t/%2Fsets', '/T/sets', '/t/SETS', '/T/Broken', '/t/sets/', '//t//sets', '/t/set%73',
		'/t/sets/get', '/t/sets%2Fget', '/t/user_list', '/t_user/list', '/t/user-list/', '/t_broken/', '/t/broken%00', '/t_/broken', '/t\\sets', '/t/./sets') as $path) {
		list($status, $body) = $ask($path);
		// The last page of all is the fallback's.
		check("$how: $path", array($status !== 200 ?: $status, strpos($body, 'secret'), str_replace('t/lost/response', '', $since())), array(true, false, ''));
	}
	if ($secure) {
		$status = $h2('/t/sets');
		check("$how: HTTP/2 does not have these pages", array($status, $since()), array(404, ''));
	}
	// The cache is asked before the page. (Where there is fork, it keeps none of these.)
	foreach (array('kept' => 'a validate', 'hooked' => 'a hook') as $p => $what) {
		$got = array($ask("/t/$p", 'GET', "X-Key: a\r\n")[1], $ask("/t/$p", 'GET', "X-Key: a\r\n")[1], $ask("/t/$p")[0]);
		check("$how: an answer behind $what is not kept", $got, array('for you', 'for you', 403));
	}
	$ask('/t/leads');
	// PHP's own setcookie() needs the source transform.
	preg_match_all('/^set-cookie: (\w+=\w+)/mi', $ask('/t/bakes')[2], $own);
	check("$how: the cookies of a page, each once", $own[1], array_merge(array('sid=1', 'a=2'), $how === 'no transform' ? array() : array('b=3')));
	check("$how: no header of the answers before", preg_match('/^(?:location|x-why|set-cookie):/mi', $ask('/t/open')[2]), 0);
	if (!$fork) {
		$since();
		check("$how: one without is", array($ask('/t/plain')[1], $ask('/t/plain')[1], $since()), array('for you', 'for you', 't/plain/get'));
	}
	rh_stop($GLOBALS['rh']['servers'][$name]);
}

// With the Platform its index.php routes; ours are only the pages of fallback.handler.
$platform = getenv('QBIX_PLATFORM_DIR');
if (!$platform) { rh_note('no QBIX_PLATFORM_DIR: --app with the Platform not run'); rh_finish(); }
$app = "$base/app";
shell_exec('bash ' . escapeshellarg(__DIR__ . '/fixtures/make-app.sh') . ' ' . escapeshellarg($platform) . ' ' . escapeshellarg($app) . ' 2>&1');
foreach (array('index', 'action') as $f) unlink("$app/web/$f.php");
rename("$base/handlers", "$base/handlers.away");
rename("$base/handlers.away/t", "$app/handlers/t");
$GLOBALS['rh_extra_args'] = array("--app=$app");
foreach (array('' => array(), ', no transform' => array('compat' => array('skipSourceCodeTransform' => true))) as $how => $c)
foreach (array('open' => 200) + array_map(function ($r) { return $r[1]; }, array_diff_key($refuse, array('says' => 1))   /* the Platform ignores what validate returns */) as $page => $want) {
	$port = rh_start($name = 'app' . ++$n, array('Q' => $c + array('webserver' => array('fallback' => array('handler' => "t/$page")))), 2);
	$since();
	foreach (array('GET', 'HEAD', 'POST') as $method) {
		if ($page === 'open' and $method !== 'GET') continue;
		list($status, $body) = $ask('/not/there', $method, "Content-Length: 0\r\n");
		check("Platform$how: $method, $page", array($status, strpos($body, 'secret'), $since()), array($want, false, $page === 'open' ? 't/open/get' : ''));
	}
	rh_stop($GLOBALS['rh']['servers'][$name]);
}
rh_finish();
