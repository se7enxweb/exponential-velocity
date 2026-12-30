#!/usr/bin/env php
<?php
/**
 * What the server says when it cannot open its listening socket.
 *
 * If the system refuses the socket itself, PHP reports error 0 with the text
 * "Success". The message must name the likely reason instead, and must leave
 * every error that already says something as it is.
 *
 *   php tests/unit-listen-error.php
 */
define('Q_DIR', dirname(__DIR__));
require Q_DIR . '/src/Q/WebServer.php';

$failed = 0;
function check($name, $ok)
{
	global $failed;
	echo ($ok ? '  ok    ' : '  FAIL  ') . $name . "\n";
	$ok or ++$failed;
}

foreach (array('Success', 'success', '', 'No error', 'Undefined error: 0') as $text) {
	$said = Q_WebServer::listenError($text);
	check("error 0, \"$text\": the reason is named",
		strpos($said, 'refused to create a socket') !== false
		&& strpos($said, 'seccomp') !== false
		&& stripos($said, 'success') === false);
	check("error 0, \"$text\": socketcall only where it applies",
		(strpos($said, 'socketcall') !== false) === (PHP_INT_SIZE === 4));
}
$dns = 'php_network_getaddresses: getaddrinfo failed: Name or service not known';
check('a name that does not resolve keeps its own text',
	Q_WebServer::listenError($dns) === $dns);
check('a port in use keeps its own text',
	Q_WebServer::listenError('Address already in use') === 'Address already in use');

// A real failure, to hold on to what PHP hands over.
$errno = $errstr = 0;
$first = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($first) {
	$errno = $errstr = 0;
	$second = @stream_socket_server('tcp://' . stream_socket_get_name($first, false), $errno, $errstr);
	check('a real port in use is reported with its own text',
		!$second && Q_WebServer::listenError($errstr) === trim($errstr)
		&& stripos($errstr, 'in use') !== false);
} else {
	check('a socket that is refused here is explained',
		strpos(Q_WebServer::listenError($errstr), 'refused to create a socket') !== false);
}
exit($failed ? 1 : 0);
