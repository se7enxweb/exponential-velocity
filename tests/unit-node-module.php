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
