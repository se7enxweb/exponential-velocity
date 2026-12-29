<?php
/**
 * The pages of Q.routes and fallback.handler (docs/routing.md): validate, the
 * handler for the method, and response run in this order, whether loaded
 * beforehand (Q.handlers.preload) or not, and with the source transform or
 * without.
 *
 *   php tests/unit-handler-pages.php
 */
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('handler-pages');
$put = function ($page, $code, $name = null) use ($base) {
	if (!is_dir(dirname("$base/handlers/$page"))) mkdir(dirname("$base/handlers/$page"), 0777, true);
	$name = $name ?: str_replace('/', '_', $page);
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
$put('t/shut/validate', 'echo "x";', 'yet_another_name');
$put('t/shut/get', 'echo "secret";');
$put('t/fail/get', 'throw new Exception("internal detail");');
$put('t/moved/validate', 'http_response_code(302); Q_Response::header("Location: /elsewhere");');
$put('t/lost/response', 'http_response_code(404); echo "lost";');
$auth = array('Authorization' => 'Bearer x');
foreach (array('as is' => array(), 'preload' => array('Q' => array('handlers' => array('preload' => true))),
	'compat off' => array('Q' => array('compat' => array('skipSourceCodeTransform' => true)))) as $how => $c) {
	$c['Q']['routes'] = array('$module/$action' => new stdClass);
	$c['Q']['webserver']['fallback'] = array('handler' => 't/lost');
	$n = 'pages' . strlen($how);
	$port = rh_start($n, $c, 2);
	$ask = function ($path, $method = 'GET', $headers = array()) use ($port) {
		$r = rh_get($port, $path, 10, $method, $method === 'POST' ? 'a=1' : '', $headers);
		return array($r['status'], $r['body']);
	};
	check("$how: validate, get, response", $ask('/t/all', 'GET', $auth), array(200, '123'));
	check("$how: validate, post, response", $ask('/t/all', 'POST', $auth), array(201, '1p3'));
	check("$how: validate refuses", $ask('/t/all'), array(401, 'sign in'));
	check("$how: ...another method too", $ask('/t/all', 'POST'), array(401, 'sign in'));
	check("$how: ...with its header", rh_get($port, '/t/all')['headers']['x-why'] ?? null, 'no');
	check("$how: only response", $ask('/t/last'), array(200, 'only response'));
	check("$how: exit ends the page", $ask('/t/exit'), array(200, 'before'));
	check("$how: exit with a text", $ask('/t/say'), array(200, 'said'));
	check("$how: a page for another method", $ask('/t/form'), array(405, 'Method Not Allowed'));
	check("$how: a method it does not have", $ask('/t/last', 'POST'), array(405, 'Method Not Allowed'));
	check("$how: no such page", $ask('/t/none')[0], 404);
	check("$how: ...nor for POST", $ask('/t/none', 'POST')[0], 404);
	check("$how: ...nor a strange name", $ask('/t/a.b')[0], 404);
	check("$how: a file without its function", $ask('/t/wrong')[0], 500);
	check("$how: ...named in the log", strpos(rh_log($n), 'handlers/t/wrong/get.php does not define the function t_wrong_get()') !== false, true);
	list($status, $body) = $ask('/t/shut');
	check("$how: ...a validate like that lets nobody in", array($status, strpos($body, 'secret')), array(500, false));
	list($status, $body) = $ask('/t/fail');
	check("$how: an exception", array($status, strpos($body, 'internal detail')), array(500, false));
	check("$how: ...is in the log", strpos(rh_log($n), 'internal detail') !== false, true);
	check("$how: validate alone, elsewhere", $ask('/t/moved'), array(302, ''));
	check("$how: the fallback's handler", $ask('/one/two/three'), array(404, 'lost'));
	rh_stop($GLOBALS['rh']['servers'][$n]);
}
rh_finish();
