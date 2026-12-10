<?php

/**
 * Q_WebServer_FreshProcess, without a server: which scripts it takes, the CGI
 * environment it builds, the command line, and how it reads a CGI answer.
 * Also Q_WebServer::scriptRunnable() for a document root of links, where the
 * script a request names resolves outside the root.
 *
 *   php tests/unit-fresh-process.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer.php';
require_once __DIR__ . '/../src/Q/WebServer/FreshProcess.php';

$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

// ── wants() ──
Q_Config::set('Q', 'webserver', 'freshProcess', 'scripts', array('/index_soap.php', 'webdav.php'));
check('a listed script', Q_WebServer_FreshProcess::wants('/index_soap.php'), true);
check('listed without its slash', Q_WebServer_FreshProcess::wants('/webdav.php'), true);
check('the front controller is not', Q_WebServer_FreshProcess::wants('/index.php'), false);
check('a script of the same name below the root is not', Q_WebServer_FreshProcess::wants('/sub/index_soap.php'), false);
Q_Config::set('Q', 'webserver', 'freshProcess', 'scripts', array());
check('an empty list takes nothing', Q_WebServer_FreshProcess::wants('/index_soap.php'), false);

// ── parse() ──
$r = Q_WebServer_FreshProcess::parse("Status: 207 Multi-Status\r\nContent-Type: text/xml\r\nDAV: 1\r\nDAV: 2\r\n"
	. "Set-Cookie: a=1\r\nSet-Cookie: b=2; HttpOnly\r\n\r\n<multistatus/>");
check('Status: gives the status', $r['status'], 207);
check('the body after the blank line', $r['body'], '<multistatus/>');
check('repeated headers joined', $r['headers']['DAV'], '1, 2');
check('each cookie its own line', $r['cookies'], array('a=1', 'b=2; HttpOnly'));
check('no Status header passed on', isset($r['headers']['Status']), false);
$r = Q_WebServer_FreshProcess::parse("Location: /x\n\n");
check('Location without Status is 302', $r['status'], 302);
check('LF-only head read', $r['headers']['Location'], '/x');
$r = Q_WebServer_FreshProcess::parse("Status: 301\r\nLocation: /y\r\n\r\n");
check('Location with Status keeps it', $r['status'], 301);
$r = Q_WebServer_FreshProcess::parse("no head at all");
check('output without a head is the body', array($r['status'], $r['body']), array(200, 'no head at all'));
$r = Q_WebServer_FreshProcess::parse("Bad Header Name: x\r\nX-Ok: y\r\n\r\nb");
check('a header name with spaces is dropped', array_keys($r['headers']), array('X-Ok'));

// ── environment() ──
$req = array(
	'method' => 'PROPFIND', 'uri' => '/index_webdav.php/site/Folder?x=1', 'query' => 'x=1',
	'headers' => array('host' => 'dav.example.com:8443', 'content-type' => 'text/xml', 'depth' => '1',
		'proxy' => 'http://evil', 'authorization' => 'Basic ' . base64_encode('anna:se:cret'),
		'transfer-encoding' => 'chunked', 'x-bad' => "a\r\nInjected: 1"),
	'body' => '<propfind/>', 'scriptFilename' => '/srv/site/index_webdav.php', 'scriptName' => '/index_webdav.php',
	'pathInfo' => '/site/Folder', 'documentRoot' => '/srv/site', 'serverPort' => '8443',
	'remoteAddr' => '203.0.113.7', 'remotePort' => 5555, 'https' => true,
);
$env = Q_WebServer_FreshProcess::environment($req);
check('REQUEST_METHOD as asked', $env['REQUEST_METHOD'], 'PROPFIND');
check('SCRIPT_FILENAME the named script', $env['SCRIPT_FILENAME'], '/srv/site/index_webdav.php');
check('SCRIPT_NAME', $env['SCRIPT_NAME'], '/index_webdav.php');
check('PATH_INFO', $env['PATH_INFO'], '/site/Folder');
check('PHP_SELF is script and path info', $env['PHP_SELF'], '/index_webdav.php/site/Folder');
check('PATH_TRANSLATED', $env['PATH_TRANSLATED'], '/srv/site/site/Folder');
check('REQUEST_URI untouched', $env['REQUEST_URI'], '/index_webdav.php/site/Folder?x=1');
check('SERVER_NAME without the port', $env['SERVER_NAME'], 'dav.example.com');
check('SERVER_PORT', $env['SERVER_PORT'], '8443');
check('HTTPS on', $env['HTTPS'] ?? null, 'on');
check('CONTENT_LENGTH is the body as decoded', $env['CONTENT_LENGTH'], '11');
check('CONTENT_TYPE', $env['CONTENT_TYPE'], 'text/xml');
check('a header is HTTP_*', $env['HTTP_DEPTH'], '1');
check('httpoxy: no HTTP_PROXY', isset($env['HTTP_PROXY']), false);
check('a header with a line break is dropped', isset($env['HTTP_X_BAD']), false);
check('PHP_AUTH_USER', $env['PHP_AUTH_USER'], 'anna');
check('PHP_AUTH_PW keeps its colons', $env['PHP_AUTH_PW'], 'se:cret');
check('REDIRECT_STATUS for cgi.force_redirect', $env['REDIRECT_STATUS'], '200');
check('REMOTE_ADDR', $env['REMOTE_ADDR'], '203.0.113.7');
$env = Q_WebServer_FreshProcess::environment(array('method' => 'GET', 'uri' => '/soap.php', 'headers' => array('host' => 'h'),
	'scriptFilename' => '/srv/site/soap.php', 'scriptName' => '/soap.php', 'documentRoot' => '/srv/site'));
check('no body, no CONTENT_LENGTH', isset($env['CONTENT_LENGTH']), false);
check('no path info, no PATH_INFO', isset($env['PATH_INFO']), false);
check('no TLS, no HTTPS', isset($env['HTTPS']), false);

// ── command() ──
$cmd = Q_WebServer_FreshProcess::command('/usr/bin/php-cgi', 42);
check('the binary first', $cmd[0], '/usr/bin/php-cgi');
check('memory_limit passed on', in_array('memory_limit=' . ini_get('memory_limit'), $cmd, true), true);
check('the time limit', in_array('max_execution_time=42', $cmd, true), true);
check('no opcode cache for one script', in_array('opcache.enable=0', $cmd, true), true);
Q_Config::set('Q', 'webserver', 'freshProcess', 'ini', array('precision'));
check('freshProcess.ini adds a setting', in_array('precision=' . ini_get('precision'), Q_WebServer_FreshProcess::command('x', 1), true), true);

// ── timeout() ──
Q_Config::set('Q', 'webserver', 'requestTimeout', 120);
check('a second less than requestTimeout', Q_WebServer_FreshProcess::timeout(), 119);
Q_Config::set('Q', 'webserver', 'freshProcess', 'timeout', 30);
check('freshProcess.timeout wins', Q_WebServer_FreshProcess::timeout(), 30);

// ── binary() ──
Q_WebServer_FreshProcess::$binary = null;
Q_Config::set('Q', 'webserver', 'freshProcess', 'binary', '/no/such/php-cgi');
check('a configured binary that is not there is none', Q_WebServer_FreshProcess::binary(), false);
Q_WebServer_FreshProcess::$binary = null;
Q_Config::set('Q', 'webserver', 'freshProcess', 'binary', null);
$found = Q_WebServer_FreshProcess::binary();
check('found only beside PHP_BINARY', $found === false or dirname($found) === dirname(PHP_BINARY), true);

// ── scriptRunnable() in a document root of links ──
$base = sys_get_temp_dir() . DS . 'qbix-fresh-unit-' . getmypid();
@mkdir($base . DS . 'install', 0700, true);
@mkdir($base . DS . 'site', 0700, true);
file_put_contents($base . DS . 'install' . DS . 'soap.php', '<?php');
file_put_contents($base . DS . 'install' . DS . 'tool.php', '<?php');
@symlink($base . DS . 'install' . DS . 'soap.php', $base . DS . 'site' . DS . 'soap.php');
@symlink($base . DS . 'install' . DS . 'tool.php', $base . DS . 'site' . DS . 'tool.php');
Q_WebServer::$rootDir = $base . DS . 'site' . DS;
Q_Config::set('Q', 'webserver', 'scripts', array('/index.php', '/soap.php'));
$real = realpath($base . DS . 'site' . DS . 'soap.php');
check('a listed script reached through a link runs', Q_WebServer::scriptRunnable($real, '/soap.php'), true);
check('...judged by its own name', Q_WebServer::scriptRunnable(realpath($base . DS . 'site' . DS . 'tool.php'), '/tool.php'), false);
check('...a listed name that leads to another file does not', Q_WebServer::scriptRunnable(realpath($base . DS . 'site' . DS . 'tool.php'), '/soap.php'), false);
check('...nor a name with dot segments', Q_WebServer::scriptRunnable($real, '/x/../soap.php'), false);
check('without the name it was asked by, not runnable', Q_WebServer::scriptRunnable($real), false);
check('the named path itself, as before', Q_WebServer::scriptRunnable($base . DS . 'site' . DS . 'soap.php'), true);
foreach (array('site' . DS . 'soap.php', 'site' . DS . 'tool.php', 'install' . DS . 'soap.php', 'install' . DS . 'tool.php') as $f) @unlink($base . DS . $f);
@rmdir($base . DS . 'site');
@rmdir($base . DS . 'install');
@rmdir($base);

printf("%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
