#!/usr/bin/env php
<?php

/**
 * A file that may not go out is answered 403, without a PHP warning, and the
 * error page gets the path the request named.
 *
 * serveStaticFile() gave renderErrorPage() a variable it did not have for a
 * file with an unlisted extension ("Undefined variable $path" in the log),
 * and the file's own place on disk for a link that leads outside the root.
 * An application's errors/403.php received either as its $_path.
 *
 * Asserted, for a request as the server handles it and for the function alone:
 *   - an unlisted extension, and a link out of the root: 403, no PHP message;
 *   - errors/403.php is given the request's path, not the file's;
 *   - a listed file is still sent.
 *
 *   php tests/unit-static-403-request-path.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer.php';

$pass = 0; $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

$messages = array();
set_error_handler(function ($no, $text) use (&$messages) {
	if (error_reporting() & $no) $messages[] = $text;
	return true;
});
error_reporting(E_ALL);

$base = sys_get_temp_dir() . '/vc-static-403-' . getmypid();
mkdir("$base/app/errors", 0755, true);
mkdir("$base/web", 0755);
$base = realpath($base);
file_put_contents("$base/app/errors/403.php", '<?php echo "refused:[", var_export($_path, true), "]";');
file_put_contents("$base/web/notes.unlisted", 'not for visitors');
file_put_contents("$base/web/a.css", 'body{}');
file_put_contents("$base/outside.css", 'outside');

$property = function ($name, $value) {
	$p = new ReflectionProperty('Q_WebServer', $name);
	if (PHP_VERSION_ID < 80100) $p->setAccessible(true);
	$p->setValue(null, $value);
};
$property('rootDir', $base . DS . 'web' . DS);
Q_Config::set('Q', 'web', 'static', 'roots', array());
Q::$paths = array("$base/app");

/** What $call writes to its client. */
function answer($call)
{
	$pair = stream_socket_pair(DIRECTORY_SEPARATOR === '/' ? STREAM_PF_UNIX : STREAM_PF_INET, STREAM_SOCK_STREAM, 0);
	$call($pair[0]);
	if (is_resource($pair[0])) fclose($pair[0]);
	$got = (string) stream_get_contents($pair[1]);
	fclose($pair[1]);
	return $got;
}
function method($name)
{
	$m = new ReflectionMethod('Q_WebServer', $name);
	if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
	return $m;
}
function statusOf($answer) { return (int) substr($answer, 9, 3); }

$hasPage = strpos(Q_WebServer::renderErrorPage(403, '/x'), "refused:['/x']") !== false;
check('the test\'s own errors/403.php is used', $hasPage, true);

$serve = method('serveStaticFile');
$direct = function ($file, $path) use ($serve) {
	return answer(function ($client) use ($serve, $file, $path) {
		$serve->invoke(null, $client, $file, 'GET', array(), false, $path);
	});
};
$messages = array();
$got = $direct("$base/web/notes.unlisted", '/notes.unlisted');
check('unlisted extension: 403', statusOf($got), 403);
check('unlisted extension: the page gets the request\'s path', strpos($got, "refused:['/notes.unlisted']") !== false, true);
check('unlisted extension: no PHP message', $messages, array());

$messages = array();
$got = $direct("$base/outside.css", '/link.css');
check('outside the root: 403', statusOf($got), 403);
check('outside the root: the page gets the request\'s path', strpos($got, "refused:['/link.css']") !== false, true);
check('outside the root: the file\'s place is not in the answer', strpos($got, $base), false);
check('outside the root: no PHP message', $messages, array());

$messages = array();
$got = $direct("$base/web/a.css", '/a.css');
check('a listed file is sent', array(statusOf($got), substr($got, -6)), array(200, 'body{}'));
check('a listed file: no PHP message', $messages, array());

// As a request: the handler hands its path on.
$handle = method('handleRequest');
$messages = array();
$got = answer(function ($client) use ($handle) {
	$handle->invoke(null, $client, array('method' => 'GET', 'uri' => '/notes.unlisted', 'path' => '/notes.unlisted',
		'query' => '', 'headers' => array('host' => 'localhost'), 'body' => '', 'protocol' => 'HTTP/1.1'));
});
check('as a request: 403', statusOf($got), 403);
check('as a request: the page gets the request\'s path', strpos($got, "refused:['/notes.unlisted']") !== false, true);
check('as a request: no PHP message', $messages, array());

foreach (array('app/errors/403.php', 'web/notes.unlisted', 'web/a.css', 'outside.css') as $f) unlink("$base/$f");
foreach (array('app/errors', 'app', 'web', '') as $d) rmdir(rtrim("$base/$d", '/'));

printf("%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
