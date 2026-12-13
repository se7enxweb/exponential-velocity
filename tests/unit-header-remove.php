<?php
/**
 * header_remove(), headers_list() and header($h, false) as PHP's own.
 *
 * header_remove('Last-Modified') went to header('Last-Modified:'), which keeps
 * the header and sends it with no value: the response carried
 * "last-modified:" (2026-12-12). And header_remove() with no name reset the
 * whole response, the status code too. Asserted on the shims the source
 * transform calls, through the code a transformed script runs:
 *   - header_remove($name) removes every value of that name, whatever its
 *     case, from Q_WebServer_State and from the server's own copy;
 *   - header_remove('Set-Cookie') removes the header() cookies and the
 *     setcookie() ones;
 *   - header_remove() removes all headers and cookies and keeps the status;
 *   - headers_list() gives one entry per header still in force, two for a
 *     header sent twice with header($h, false), and the cookies;
 *   - header($h, false) reaches the response as both values;
 *   - header('X:') (not a removal) still sends the header empty, as PHP-FPM.
 *
 *   php tests/unit-header-remove.php
 */
if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer/State.php';
require_once __DIR__ . '/../src/Q/WebServer/Compat.php';
require_once __DIR__ . '/../src/Q/WebServer.php';

$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}

/** Run a fragment the way a worker runs a script: transformed first. */
function run($source)
{
	$code = Q_WebServer_Compat::transformSource("<?php\n" . $source, '');
	$file = tempnam(sys_get_temp_dir(), 'qbixhr') . '.php';
	file_put_contents($file, $code);
	try { return include $file; } finally { @unlink($file); }
}

function reset_all()
{
	Q_WebServer_State::clear();
	Q_WebServer_State::clearHeaders();
	Q_WebServer::clearResponseState();
}

/** A header's value in the response the server builds; null if absent. */
function sent($name)
{
	foreach (Q_WebServer::getResponseHeaders() as $k => $v) {
		if (strcasecmp($k, $name) === 0) return $v;
	}
	return null;
}

check('the transform sends header_remove() to the shim',
	strpos(Q_WebServer_Compat::transformSource("<?php header_remove('X');", ''),
		'Q_WebServer_Compat::_header_remove') !== false, true);

// ── header_remove($name) ────────────────────────────────────────────────
reset_all();
run("header('Last-Modified: Sat, 12 Dec 2026 00:00:00 GMT'); header('X-Keep: 1');
	header_remove('Last-Modified');");
check('header_remove(name): gone from the state', Q_WebServer_State::getHeader('Last-Modified'), null);
check('header_remove(name): gone from the response', sent('Last-Modified'), null);
check('header_remove(name): not sent empty either',
	array_key_exists('Last-Modified', Q_WebServer::getResponseHeaders()), false);
check('header_remove(name): others stay', sent('X-Keep'), '1');

reset_all();
run("header('last-modified: a'); header_remove('LAST-MODIFIED');");
check('header_remove(name): any letter case', sent('Last-Modified'), null);

reset_all();
run("header('X-Multi: a', false); header('X-Multi: b', false); header_remove('x-multi');");
check('header_remove(name): every value of the name', sent('X-Multi'), null);
check('header_remove(name): none left in headers_list()', run("return headers_list();"), array());

reset_all();
Q_Response::setHeader('X-Direct', 'v');
run("header_remove('X-Direct');");
check('header_remove(name): a header set with Q_Response::setHeader() too', sent('X-Direct'), null);

reset_all();
run("header('Set-Cookie: a=1', false); setcookie('b', '2'); header('X-Keep: 1');
	header_remove('Set-Cookie');");
check('header_remove(Set-Cookie): the header() cookies', Q_WebServer_State::rawCookies(), array());
check('header_remove(Set-Cookie): the setcookie() cookies', Q_WebServer_State::cookieHeaders(), array());
check('header_remove(Set-Cookie): others stay', sent('X-Keep'), '1');

// ── header_remove() ─────────────────────────────────────────────────────
reset_all();
run("http_response_code(404); header('X-A: 1'); header('Set-Cookie: a=1'); setcookie('b', '2');
	header_remove();");
check('header_remove(): no headers', Q_WebServer_State::getHeaders(), array());
check('header_remove(): no response headers', Q_WebServer::getResponseHeaders(), array());
check('header_remove(): no cookies', Q_WebServer_State::cookieHeaders(), array());
check('header_remove(): the status stays', Q_WebServer_State::getStatusCode(), 404);
check('header_remove(): headers_list() is empty', run("return headers_list();"), array());

// ── headers_list() and header($h, false) ────────────────────────────────
reset_all();
$list = run("header('Content-Type: text/plain'); header('Vary: Accept', false);
	header('vary: Cookie', false); header('X-A: 1'); header('X-A: 2');
	header('Set-Cookie: c=1', false); setcookie('d', '2');
	return headers_list();");
check('headers_list(): one entry per header() call in force, cookies last', $list, array(
	'Content-Type: text/plain',
	'Vary: Accept',
	'vary: Cookie',
	'X-A: 2',
	'Set-Cookie: c=1',
	'Set-Cookie: d=2; Path=/',
));
check('header(h, false): both values reach the response', sent('Vary'), 'Accept, Cookie');
check('header(h, true): the last value only', sent('X-A'), '2');

reset_all();
Q_Response::setHeader('X-Twice', 'a');
Q_Response::setHeader('X-Twice', 'b', false);
check('setHeader(h, false): both values reach the response', sent('X-Twice'), 'a, b');

reset_all();
run("header('X-Empty:');");
check('header("X:") is not a removal: sent empty, as PHP-FPM does', sent('X-Empty'), '');

reset_all();
printf("%s  header-remove: %d passed, %d failed\n", $fail ? 'FAIL' : '  ok', $pass, $fail);
exit($fail ? 1 : 0);
