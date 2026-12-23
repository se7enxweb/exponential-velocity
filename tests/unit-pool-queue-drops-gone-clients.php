#!/usr/bin/env php
<?php
/**
 * The queue of requests waiting for a worker drops clients that have gone,
 * and is bounded.
 *
 * Every request in the queue keeps its client's connection open in the
 * server, and the queue was served in order whoever was left in it. Under a
 * crawler asking for slow pages faster than the workers could render them,
 * and giving up on most of them after a few seconds, the queue grew without
 * limit: each worker in turn spent the whole length of a page on a request no
 * one was waiting for, and the descriptors the queue held pushed new ones past
 * FD_SETSIZE, where the built-in event loop failed outright (see
 * unit-event-loop-fd-setsize.php). Asserted on the pool's bookkeeping,
 * without a server:
 *
 *   - a queued request whose client closed is skipped when the next request
 *     is taken from the queue, and its connection is closed;
 *   - one whose client is still there is taken, in order;
 *   - prunePending() drops the gone ones and keeps the rest in order;
 *   - with Q.webserver.maxQueue requests waiting, the next one is answered
 *     503 with Retry-After at once instead of joining the queue;
 *   - room made by a client that left is used before refusing.
 *
 *   php tests/unit-pool-queue-drops-gone-clients.php
 */

require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer/Pool.php';

$pass = 0;
$fail = 0;
function qd_check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

if (!defined('STREAM_PF_UNIX')) { echo "  skip: no Unix sockets here\n"; exit(0); }

/** A pool whose only worker is busy: nothing is forked. */
function qd_pool($maxQueue)
{
	$ref = new ReflectionClass('Q_WebServer_Pool');
	$pool = $ref->newInstanceWithoutConstructor();
	foreach (array('workers' => array(0 => array('busy' => true, 'pid' => 0)),
		'targetSize' => 1, 'maxQueue' => $maxQueue) as $name => $value) {
		$prop = $ref->getProperty($name);
		if (PHP_VERSION_ID < 80100) $prop->setAccessible(true);
		$prop->setValue($pool, $value);
	}
	return $pool;
}

function qd_call($pool, $method)
{
	$m = new ReflectionMethod('Q_WebServer_Pool', $method);
	if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
	return $m->invoke($pool);
}

function qd_pending($pool)
{
	$prop = new ReflectionProperty('Q_WebServer_Pool', 'pending');
	if (PHP_VERSION_ID < 80100) $prop->setAccessible(true);
	return $prop->getValue($pool);
}

/** A client connection: [server's end, visitor's end]. */
function qd_client()
{
	$p = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	stream_set_blocking($p[0], false);
	return $p;
}

function qd_request($uri)
{
	return array('method' => 'GET', 'uri' => $uri, 'path' => $uri, 'query' => '',
		'headers' => array('host' => 'example.test'), 'body' => '', 'cookies' => array());
}

$a = qd_client(); $b = qd_client(); $c = qd_client();
$pool = qd_pool(0);
$pool->dispatch($a[0], qd_request('/a'), '/x/index.php');
$pool->dispatch($b[0], qd_request('/b'), '/x/index.php');
$pool->dispatch($c[0], qd_request('/c'), '/x/index.php');
qd_check('with every worker busy, requests are queued', count(qd_pending($pool)), 3);

fclose($a[1]);   // the first visitor gives up
$next = qd_call($pool, 'takePending');
qd_check('a queued request whose client left is skipped', $next[1]['uri'] ?? null, '/b');
qd_check('...and its connection is closed', is_resource($a[0]), false);
qd_check('...and the queue holds what is left', count(qd_pending($pool)), 1);

$d = qd_client();
$pool->dispatch($d[0], qd_request('/d'), '/x/index.php');
fclose($c[1]);
qd_check('prunePending() drops the gone ones', $pool->prunePending(), 1);
$left = array_map(function ($e) { return $e[1]['uri']; }, qd_pending($pool));
qd_check('...and keeps the rest in order', $left, array('/d'));

// A bounded queue.
$pool = qd_pool(2);
$e = qd_client(); $f = qd_client(); $g = qd_client(); $h = qd_client();
$pool->dispatch($e[0], qd_request('/e'), '/x/index.php');
$pool->dispatch($f[0], qd_request('/f'), '/x/index.php');
$pool->dispatch($g[0], qd_request('/g'), '/x/index.php');
qd_check('past maxQueue a request does not join the queue', count(qd_pending($pool)), 2);
stream_set_blocking($g[1], true);
stream_set_timeout($g[1], 2);
$answer = (string) stream_get_contents($g[1]);
qd_check('...it is answered 503', (bool) preg_match('#^HTTP/1\.1 503 #', $answer), true);
qd_check('...with Retry-After', (bool) preg_match('#\r\nRetry-After: \d+\r\n#i', $answer), true);

fclose($e[1]);   // one queued visitor leaves: room for the next
$pool->dispatch($h[0], qd_request('/h'), '/x/index.php');
$left = array_map(function ($x) { return $x[1]['uri']; }, qd_pending($pool));
qd_check('room left by a client that went is used before refusing', $left, array('/f', '/h'));

echo ($fail ? "FAIL" : "PASS") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
