<?php

/**
 * 304 for static files, the same over HTTP/1.1 and HTTP/2.
 *
 *   A. The comparison (Q_WebServer_Headers::isUnchanged()): lists, "*", weak
 *      tags, If-None-Match before If-Modified-Since, what is not a date.
 *   B. Both protocols against a real server: a small file, one that is
 *      compressed and a large one read in pieces; GET and HEAD; the headers a
 *      304 repeats, among them the Cache-Control of a service worker, which is
 *      not that of the other files; a changed file is sent.
 *
 *   php tests/unit-static-not-modified.php
 */
require __DIR__ . '/fixtures/race-harness.php';
foreach (array('Http2/Hpack', 'Http2/Frame', 'Headers') as $c) require_once __DIR__ . "/../src/Q/WebServer/$c.php";

// ── A ──
$at = gmmktime(12, 0, 0, 5, 4, 2026);
$date = function ($t) { return gmdate('D, d M Y H:i:s', $t) . ' GMT'; };
$is = function ($h, $etag = '"a-1"') use ($at) { return Q_WebServer_Headers::isUnchanged($h, $etag, $at); };
foreach (array('"a-1"' => true, 'W/"a-1"' => true, 'w/"a-1"' => true, '"x", "a-1"' => true, '"x",W/"a-1" , "y"' => true, '*' => true, ' * ' => true,
	'"a-2"' => false, '"x", "y"' => false, '"a-1' => true, 'a-1' => true, '"*"' => false, '"x, a-1"' => false, ',' => false) as $tags => $want) {
	check("If-None-Match: $tags", $is(array('if-none-match' => $tags)), $want);
}
check('a weak tag of ours', $is(array('if-none-match' => '"a-1"'), 'W/"a-1"'), true);
check('a comma in a tag', $is(array('if-none-match' => '"x", "a,1"'), '"a,1"'), true);
check('no tag of ours', $is(array('if-none-match' => '"a-1"'), null), false);
check('no tag of ours, but a "*"', $is(array('if-none-match' => '*'), null), true);
check('the tag decides, not the date', array($is(array('if-none-match' => '"x"', 'if-modified-since' => $date($at))),
	$is(array('if-none-match' => '"a-1"', 'if-modified-since' => $date($at - 9)))), array(false, true));
foreach (array($date($at) => true, $date($at + 5) => true, $date($at - 1) => false, 'tomorrow' => false, 'nonsense' => false, '' => false,
	gmdate('l, d-M-y H:i:s', $at) . ' GMT' => true, gmdate('D M j H:i:s Y', $at) . ' GMT' => true) as $since => $want) {
	check("If-Modified-Since: $since", $is(array('if-modified-since' => $since)), $want);
}
check('neither', $is(array()), false);
check('no date of ours', Q_WebServer_Headers::isUnchanged(array('if-modified-since' => $date($at)), '"a"', null), false);

// ── B ──
if (!function_exists('openssl_pkey_new')) { rh_note('needs openssl for HTTP/2'); rh_finish(); }
list($base, $root) = rh_setup('not-modified');
file_put_contents("$root/small.png", str_repeat('p', 5000));
file_put_contents("$root/text.css", str_repeat("a { color: red }\n", 400));
file_put_contents("$root/sw.js", "self.x = 1;\n");
foreach (array('robots.txt', 'llms.txt', 'sitemap.xml', 'sitemap-1.xml', 'notes.txt') as $f) file_put_contents("$root/$f", "$f\n");
file_put_contents("$root/sitemap-large.xml", str_repeat('<url/> ', 900000));
file_put_contents("$root/large.png", str_repeat('large ', 400000));
$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => '127.0.0.1'), $key), null, $key, 2);
openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
$tls = rh_free_port();
$GLOBALS['rh_extra_args'] = array("--https-port=$tls");
$port = rh_start('nm', array('Q' => array('web' => array('static' => array('maxAge' => 31536000,
	'revalidate' => array('sw.js', 'robots.txt', 'llms.txt', 'sitemap*.xml')), 'http2' => array('enabled' => true),
	'https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem")))), 1);

$h1 = function ($method, $path, $headers) use ($port) {
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 10);
	$lines = '';
	foreach ($headers as $k => $v) $lines .= "$k: $v\r\n";
	fwrite($s, "$method $path HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n$lines\r\n");
	$r = explode("\r\n\r\n", (string) stream_get_contents($s), 2) + array('', '');
	$h = array();
	foreach (array_slice(explode("\r\n", $r[0]), 1) as $l) { $l = explode(':', $l, 2); $h[strtolower($l[0])] = trim($l[1] ?? ''); }
	return array((int) substr($r[0], 9, 3), $h, strlen($r[1]));
};
$h2 = function ($method, $path, $headers) use ($tls) {
	$F = 'Q_WebServer_Http2_Frame';
	$s = false;
	for ($i = 0; !$s and $i < 20; ++$i) {
		$s = @stream_socket_client("ssl://127.0.0.1:$tls", $en, $es, 5, STREAM_CLIENT_CONNECT, stream_context_create(array('ssl' =>
			array('verify_peer' => false, 'verify_peer_name' => false, 'alpn_protocols' => 'h2'))));
		if (!$s) usleep(200000);
	}
	if (!$s) return array('no connection', array(), 0);
	$hpack = new Q_WebServer_Http2_Hpack();
	$list = array(array(':method', $method), array(':scheme', 'https'), array(':authority', '127.0.0.1'), array(':path', $path));
	foreach ($headers as $k => $v) $list[] = array($k, $v);
	fwrite($s, $F::PREFACE . $F::build($F::SETTINGS, 0, 0, pack('nN', $F::SETTINGS_INITIAL_WINDOW_SIZE, 16777216)) . $F::build($F::WINDOW_UPDATE, 0, 0, pack('N', 16777216))
		. $F::build($F::HEADERS, $F::FLAG_END_HEADERS | $F::FLAG_END_STREAM, 1, $hpack->encode($list)));
	stream_set_timeout($s, 10);
	$status = 0; $h = array(); $size = 0;
	while (strlen($head = (string) stream_get_contents($s, 9)) === 9) {
		$n = unpack('N', "\0" . substr($head, 0, 3))[1];
		$body = $n ? (string) stream_get_contents($s, $n) : '';
		if (ord($head[3]) === $F::HEADERS) foreach ($hpack->decode($body) as $f) { if ($f[0] === ':status') $status = (int) $f[1]; else $h[$f[0]] = $f[1]; }
		elseif (ord($head[3]) === $F::DATA) $size += $n;
		elseif (ord($head[3]) === $F::RST_STREAM or ord($head[3]) === $F::GOAWAY) return array('reset', $h, $size);
		if (in_array(ord($head[3]), array($F::HEADERS, $F::DATA), true) and (ord($head[4]) & $F::FLAG_END_STREAM)) break;
	}
	return array($status, $h, $size);
};
$year = 'public, max-age=31536000';
$again = 'no-cache, must-revalidate';
$rule = array('small.png' => $year, 'text.css' => $year, 'large.png' => $year, 'notes.txt' => $year, 'sw.js' => $again, 'robots.txt' => $again,
	'llms.txt' => $again, 'sitemap.xml' => $again, 'sitemap-1.xml' => $again, 'sitemap-large.xml' => $again);
foreach (array('HTTP/1.1' => $h1, 'HTTP/2' => $h2) as $how => $ask) {
	// The very first request for a file may be a repeated one: nothing is held in memory yet.
	foreach (array('robots', 'other') as $name) {
		$file = $name === 'robots' ? 'sitemap-first-' . strlen($how) . '.xml' : 'first-' . strlen($how) . '.txt';
		file_put_contents("$root/$file", "$file\n");
		clearstatcache();
		$tag = '"' . dechex(filemtime("$root/$file")) . '-' . dechex(filesize("$root/$file")) . '"';
		list($status, $h) = $ask('GET', "/$file", array('if-none-match' => $tag));
		check("$how $file: asked again first of all", array($status, $h['cache-control'] ?? null), array(304, $name === 'robots' ? $again : $year));
	}
	foreach ($rule as $file => $control) {
		$enc = array('accept-encoding' => 'gzip');
		list($status, $first, $size) = $ask('GET', "/$file", $enc);
		check("$how $file: sent", array($status, $size > 0, isset($first['etag'], $first['last-modified']), $first['cache-control'] ?? null), array(200, true, true, $control));
		$tag = $first['etag'] ?? '';
		$when = $first['last-modified'] ?? '';
		foreach (array('GET', 'HEAD') as $method) {
			foreach (array('its tag' => array('if-none-match' => $tag), 'a list' => array('if-none-match' => "\"x\", W/$tag"), 'any' => array('if-none-match' => '*'),
				'its date' => array('if-modified-since' => $when)) as $what => $with) {
				list($status, $h, $n) = $ask($method, "/$file", $enc + $with);
				check("$how $method $file: $what", array($status, $n, $h['etag'] ?? null, $h['last-modified'] ?? null, $h['cache-control'] ?? null),
					array(304, 0, $tag, $when, $control));
			}
			list($status, , $n) = $ask($method, "/$file", $enc + array('if-none-match' => '"other"', 'if-modified-since' => $when));
			check("$how $method $file: another tag, though the date is right", array($status, $n > 0), array(200, $method === 'GET'));
		}
	}
	check("$how: the service worker is not kept", $ask('GET', '/sw.js', array('if-none-match' => '*'))[1]['cache-control'] ?? null, 'no-cache, must-revalidate');
	list(, $old) = $ask('GET', '/text.css', array());
	file_put_contents("$root/text.css", str_repeat("b { color: blue }\n", 400 + strlen($how)));
	sleep(3);
	check("$how: a changed file is sent", $ask('GET', '/text.css', array('if-none-match' => $old['etag'] ?? ''))[0], 200);
}
rh_finish();
