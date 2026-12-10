<?php

/**
 * The node module (Q_WebServer_Node): which requests go to a host's
 * server-side-rendering service, which answers count as a declined page, and
 * enabling the module from the file the engine ships.
 *
 * Asserted, without a server:
 *   - nothing goes to the service while the module is off, or for a host
 *     without a "node" block;
 *   - GET and HEAD under the prefix go, other methods, other paths, static
 *     file extensions and "X-Exp-SSR: off" stay here;
 *   - the host's timeout wins over the module's;
 *   - a 5xx, "X-Exp-SSR: pass" and an X-Accel-Redirect decline the page, a
 *     200, 404 or redirect does not;
 *   - enabling the module in a tree without mods-available/node.conf installs
 *     the engine's own file and links it; a file already there is kept.
 *
 *   php tests/unit-node-module.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer/Upstream.php';
require_once __DIR__ . '/../src/Q/WebServer/Node.php';
require_once __DIR__ . '/../src/Q/WebServer/Ctl.php';
$pass = 0; $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}
function req($method, $path, array $headers = array())
{
	return array('method' => $method, 'path' => $path, 'headers' => $headers + array('host' => 'site.test'));
}

Q_Config::set('Q', 'webserver', 'hosts', 'site.test', 'node', array('upstream' => '127.0.0.1:7390', 'prefix' => '/react/'));
check('module off: nothing goes to the service', Q_WebServer_Node::target(req('GET', '/react/a')), null);
Q_Config::set('Q', 'webserver', 'node', array('enabled' => true, 'timeout' => 5));
check('GET under the prefix goes to the service', Q_WebServer_Node::target(req('GET', '/react/a/b')),
	array('address' => 'tcp://127.0.0.1:7390', 'timeout' => 5.0, 'host' => 'site.test'));
check('...the Host compared without its port and case', Q_WebServer_Node::target(req('HEAD', '/react/', array('host' => 'Site.Test:8080')))['host'] ?? null, 'site.test');
check('POST stays here', Q_WebServer_Node::target(req('POST', '/react/a')), null);
check('OPTIONS stays here', Q_WebServer_Node::target(req('OPTIONS', '/react/a')), null);
check('the prefix without its slash stays here', Q_WebServer_Node::target(req('GET', '/react')), null);
check('another path stays here', Q_WebServer_Node::target(req('GET', '/reactor/a')), null);
check('a static file extension stays here', Q_WebServer_Node::target(req('GET', '/react/app.CSS')), null);
check('the service\'s own assets under the prefix\'s _ssr/ go, whatever they end in', Q_WebServer_Node::target(req('GET', '/react/_ssr/assets/app.js'))['host'] ?? null, 'site.test');
check('"X-Exp-SSR: off" stays here', Q_WebServer_Node::target(req('GET', '/react/a', array('x-exp-ssr' => 'Off'))), null);
check('a host without a node block stays here', Q_WebServer_Node::target(req('GET', '/react/a', array('host' => 'other.test'))), null);
Q_Config::set('Q', 'webserver', 'hosts', 'site.test', 'node', array('upstream' => 'unix:/run/ssr.sock', 'prefix' => 'react', 'timeout' => 2));
check('the host\'s timeout wins, a prefix without slashes is read as /react/, a Unix socket is an address',
	Q_WebServer_Node::target(req('GET', '/react/x')), array('address' => 'unix:///run/ssr.sock', 'timeout' => 2.0, 'host' => 'site.test'));
Q_Config::set('Q', 'webserver', 'hosts', 'site.test', 'node', array('upstream' => '127.0.0.1:7390', 'prefix' => '/'));
check('a prefix of / is refused (the whole site is not a prefix)', Q_WebServer_Node::target(req('GET', '/a')), null);

Q_Config::set('Q', 'webserver', 'hosts', 'site.test', 'node', array('upstream' => '127.0.0.1:7390', 'prefix' => '/react/'));
check('a GET with a body stays here', Q_WebServer_Node::target(req('GET', '/react/a', array('content-length' => '3'))), null);
check('a GET with a chunked body stays here', Q_WebServer_Node::target(req('GET', '/react/a', array('transfer-encoding' => 'chunked'))), null);
check('Content-Length: 0 still goes', Q_WebServer_Node::target(req('GET', '/react/a', array('content-length' => '0')))['host'] ?? null, 'site.test');
foreach (array('/react/../admin', '/react/a/./b', '/react/%2e%2e/x', '/react/.%2E/x', '/react/a%2f..%2fb', '/react/a\\b', '/react/a%5cb', '/react/a%00b', '/react/x/..') as $p) {
	check("a path with a dot segment, backslash or NUL stays here: $p", Q_WebServer_Node::target(req('GET', $p)), null);
}
check('a dotted name is not a dot segment', Q_WebServer_Node::target(req('GET', '/react/.well/a..b'))['host'] ?? null, 'site.test');
check('credentials are not forwarded unless the host says so', array_intersect_key(Q_WebServer_Node::target(req('GET', '/react/a')), array('forwardCookies' => 1, 'forwardAuthorization' => 1)), array());

// What the service is sent.
function sent($headers, $direct = '203.0.113.9', $t = array())
{
	$raw = array();
	foreach ($headers as $k => $v) $raw[] = "$k: $v";
	$parsed = array('method' => 'GET', 'uri' => '/react/a?x=1', 'path' => '/react/a?x=1', 'rawHeaders' => $raw,
		'headers' => array_change_key_case($headers, CASE_LOWER));
	return Q_WebServer_Node::requestText($parsed, $direct, 'https', $t + array('host' => 'site.test'));
}
function has($text, $line) { return (bool) preg_match('/^' . preg_quote($line, '/') . '\r$/mi', $text); }
function hasName($text, $name) { return (bool) preg_match('/^' . preg_quote($name, '/') . ':/mi', $text); }
$h = array('Host' => 'site.test', 'Cookie' => 'sid=secret', 'Authorization' => 'Basic eDp5', 'Accept' => 'text/html',
	'Connection' => 'keep-alive, X-Secret-Hop', 'X-Secret-Hop' => '1', 'Keep-Alive' => '5', 'TE' => 'trailers',
	'Proxy-Authorization' => 'Basic eDp5', 'X-Forwarded-For' => '6.6.6.6', 'X-Forwarded-Host' => 'evil.test',
	'X-Forwarded-Proto' => 'http', 'X-Real-IP' => '6.6.6.6', 'Forwarded' => 'for=6.6.6.6', 'X-Request-Id' => "abc\x01");
$s = sent($h);
check('request line', strtok($s, "\r\n"), 'GET /react/a?x=1 HTTP/1.1');
check('Host and Accept are passed on', array(has($s, 'Host: site.test'), has($s, 'Accept: text/html')), array(true, true));
check('Cookie and Authorization are not passed on by default', array(hasName($s, 'Cookie'), hasName($s, 'Authorization')), array(false, false));
check('hop-by-hop headers and those Connection names are not passed on',
	array(hasName($s, 'Keep-Alive'), hasName($s, 'TE'), hasName($s, 'X-Secret-Hop'), hasName($s, 'Proxy-Authorization'), has($s, 'Connection: close')),
	array(false, false, false, false, true));
check('X-Real-IP and Forwarded are not passed on', array(hasName($s, 'X-Real-IP'), hasName($s, 'Forwarded')), array(false, false));
check('from an untrusted peer the X-Forwarded-For chain starts at the peer', has($s, 'X-Forwarded-For: 203.0.113.9'), true);
check('X-Forwarded-Host is the Host, once', array(has($s, 'X-Forwarded-Host: site.test'), substr_count(strtolower($s), 'x-forwarded-host:')), array(true, 1));
check('X-Forwarded-Proto is the server\'s, once', array(has($s, 'X-Forwarded-Proto: https'), substr_count(strtolower($s), 'x-forwarded-proto:')), array(true, 1));
check('a request id that is not a plain token is replaced', (bool) preg_match('/^X-Request-Id: [0-9a-f]{32}\r$/m', $s), true);
check('one request id', substr_count(strtolower($s), 'x-request-id:'), 1);
$s = sent(array('Host' => 'site.test', 'X-Forwarded-For' => '198.51.100.7', 'X-Request-Id' => 'req-12345678'), '127.0.0.1');
check('from a trusted proxy the chain is kept and the peer appended', has($s, 'X-Forwarded-For: 198.51.100.7, 127.0.0.1'), true);
check('a plain-token request id is kept', has($s, 'X-Request-Id: req-12345678'), true);
$s = sent($h, '203.0.113.9', array('forwardCookies' => true, 'forwardAuthorization' => true));
check('forwardCookies and forwardAuthorization pass them on', array(has($s, 'Cookie: sid=secret'), has($s, 'Authorization: Basic eDp5')), array(true, true));
check('...Proxy-Authorization never', hasName($s, 'Proxy-Authorization'), false);

check('200 is an answer', Q_WebServer_Node::declines("HTTP/1.1 200 OK\r\nX-Exp-Render: react-ssr"), false);
check('404 is an answer', Q_WebServer_Node::declines("HTTP/1.1 404 Not Found"), false);
check('302 is an answer', Q_WebServer_Node::declines("HTTP/1.1 302 Found\r\nLocation: /x"), false);
check('500 declines', Q_WebServer_Node::declines("HTTP/1.1 500 Internal Server Error"), true);
check('501 declines', Q_WebServer_Node::declines("HTTP/1.1 501 Not Implemented\r\nX-Exp-SSR: pass"), true);
check('X-Exp-SSR: pass with 200 declines', Q_WebServer_Node::declines("HTTP/1.1 200 OK\r\nx-exp-ssr: pass"), true);
check('X-Accel-Redirect declines', Q_WebServer_Node::declines("HTTP/1.1 200 OK\r\nX-Accel-Redirect: @exp_ssr_php"), true);
check('no status line declines', Q_WebServer_Node::declines("garbage"), true);

$dir = sys_get_temp_dir() . '/qbix-node-module-' . getmypid();
mkdir("$dir/mods-available", 0755, true);
[$ok, $msg] = Q_WebServer_Ctl::toggle($dir, 'mod', 'node', true);
check('enable node in a tree without the file: installed from the engine and linked', array($ok, is_file("$dir/mods-available/node.conf"),
	is_link("$dir/mods-enabled/node.conf")), array(true, true, true));
$shipped = json_decode((string) file_get_contents(__DIR__ . '/../packaging/etc/qbix/mods-available/node.conf'), true);
check('the shipped module switches the module on with a 5 s timeout', $shipped['Q']['webserver']['node'] ?? null, array('enabled' => true, 'timeout' => 5));
[$ok] = Q_WebServer_Ctl::toggle($dir, 'mod', 'node', false);
file_put_contents("$dir/mods-available/node.conf", '{"Q":{"webserver":{"node":{"enabled":true,"timeout":9}}}}');
Q_WebServer_Ctl::toggle($dir, 'mod', 'node', true);
check('a node.conf already in mods-available is kept as it is', json_decode((string) file_get_contents("$dir/mods-available/node.conf"), true)['Q']['webserver']['node']['timeout'], 9);
[$ok, $msg] = Q_WebServer_Ctl::toggle($dir, 'mod', 'nosuch', true);
check('a module neither the tree nor the engine has: refused', $ok, false);
foreach (array("$dir/mods-enabled/node.conf", "$dir/mods-available/node.conf") as $f) @unlink($f);
@rmdir("$dir/mods-enabled"); @rmdir("$dir/mods-available"); @rmdir($dir);

if ($fail) { printf("\n  FAIL - %d of %d case(s)\n", $fail, $pass + $fail); exit(1); }
printf("  PASS - %d case(s)\n", $pass);
