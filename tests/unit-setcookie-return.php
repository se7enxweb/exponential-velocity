<?php
/**
 * setcookie() and setrawcookie() return what PHP's return.
 *
 * The replacements returned nothing, so a script that checks the result saw
 * false although the cookie went out. Exponential Basic writes
 * setcookie(...) or print("Error: could not set cookie."); behind Velocity
 * every page that started a session showed that error (2026-12-15). Asserted
 * through the code a transformed script runs:
 *   - setcookie() and setrawcookie() return true and the cookie is sent;
 *   - the options-array form returns true as well;
 *   - "setcookie(...) or print(...)" prints nothing;
 *   - once the headers have gone out, both return false and queue nothing,
 *     as PHP's do.
 *
 *   php tests/unit-setcookie-return.php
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
	$file = tempnam(sys_get_temp_dir(), 'qbixsc') . '.php';
	file_put_contents($file, $code);
	try { return include $file; } finally { @unlink($file); }
}

function headers_sent_flag($on)
{
	$p = new ReflectionProperty('Q_WebServer_Compat', 'headersSent');
	$p->setAccessible(true);
	$p->setValue(null, $on);
}

function reset_all()
{
	headers_sent_flag(false);
	Q_WebServer_State::clear();
	Q_WebServer_State::clearHeaders();
	Q_WebServer::clearResponseState();
}

/** Does headers_list() (the shim, which lists the setcookie() cookies) carry this cookie? */
function has_cookie($name)
{
	foreach (run("return headers_list();") as $h) {
		if (stripos($h, 'Set-Cookie: ' . $name . '=') === 0) return true;
	}
	return false;
}

check('the transform sends setcookie() to the shim',
	strpos(Q_WebServer_Compat::transformSource("<?php setcookie('a', '1');", ''),
		'Q_WebServer_Compat::_setcookie') !== false, true);

reset_all();
check('setcookie() returns true', run("return setcookie('a', '1', time() + 60, '/');"), true);
check('setcookie(): the cookie is sent', has_cookie('a'), true);

reset_all();
check('setcookie() with an empty value returns true', run("return setcookie('e', '');"), true);

reset_all();
check('setcookie() options array returns true',
	run("return setcookie('o', '1', array('expires' => time() + 60, 'path' => '/', 'samesite' => 'Lax'));"), true);

reset_all();
check('setrawcookie() returns true', run("return setrawcookie('r', '1');"), true);
check('setrawcookie(): the cookie is sent', has_cookie('r'), true);

reset_all();
check('setcookie(...) or print(...) prints nothing',
	run("ob_start(); setcookie('p', '1', time() + 60, '/') or print('Error: could not set cookie.'); return ob_get_clean();"), '');

reset_all();
headers_sent_flag(true);
check('after the headers went out setcookie() returns false', run("return setcookie('late', '1');"), false);
check('after the headers went out setrawcookie() returns false', run("return setrawcookie('late2', '1');"), false);
headers_sent_flag(false);
check('after the headers went out nothing was queued', has_cookie('late') || has_cookie('late2'), false);

reset_all();
printf("%s  setcookie-return: %d passed, %d failed\n", $fail ? 'FAIL' : '  ok', $pass, $fail);
exit($fail ? 1 : 0);
