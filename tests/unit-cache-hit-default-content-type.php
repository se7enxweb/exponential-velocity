<?php

/**
 * A cached page whose script never called header() is answered from the
 * cache with the same Content-Type the first visitor got: PHP's
 * default_mimetype with default_charset ("text/html; charset=UTF-8").
 *
 * The worker's send path added that default, but the entry was filed before
 * it, and a HIT went out as a bare "text/html" (api.exponential.earth's
 * index.php, 2026-11-30: Apache and the first answer said charset=UTF-8,
 * every cached one did not). An explicit Content-Type is kept as it is.
 *
 *   php tests/unit-cache-hit-default-content-type.php
 */

require __DIR__ . '/fixtures/race-harness.php';

list($base, $root) = rh_setup('cache-ctype');
file_put_contents($root . DS . 'plain.php', '<?php
	header("Cache-Control: public, max-age=300");
	echo "<p>no header() call</p>";');
file_put_contents($root . DS . 'json.php', '<?php
	header("Cache-Control: public, max-age=300");
	header("Content-Type: application/json");
	echo "{}";');

$port = rh_start('ctype', array('Q' => array('web' => array('cache' => array(
	'enabled' => true, 'dir' => $base . DS . 'cache')))), 1);

/** Raw GET; returns the response headers, names lower-cased. */
function head_of($port, $path)
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	fwrite($s, "GET $path HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
	stream_set_timeout($s, 5);
	$raw = '';
	while (!feof($s)) { $c = fread($s, 65536); if ($c === '' or $c === false) { if (stream_get_meta_data($s)['timed_out']) break; continue; } $raw .= $c; }
	fclose($s);
	$h = array();
	foreach (array_slice(explode("\r\n", explode("\r\n\r\n", $raw, 2)[0]), 1) as $line) {
		$kv = explode(':', $line, 2);
		if (count($kv) === 2) $h[strtolower(trim($kv[0]))] = trim($kv[1]);
	}
	return $h;
}

$miss = head_of($port, '/plain.php');
$hit = head_of($port, '/plain.php');
check('the second GET is a hit', $hit['x-cache'] ?? '', 'HIT');
check('the first answer carries a charset', stripos($miss['content-type'] ?? '', 'charset=') !== false, true);
check('the hit carries the first answer\'s Content-Type', strtolower($hit['content-type'] ?? 'missing'), strtolower($miss['content-type'] ?? ''));

head_of($port, '/json.php');
$jhit = head_of($port, '/json.php');
check('an explicit Content-Type: hit', $jhit['x-cache'] ?? '', 'HIT');
check('...kept as the script set it', $jhit['content-type'] ?? '', 'application/json');

rh_finish();
