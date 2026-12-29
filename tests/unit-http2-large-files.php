<?php
/**
 * Large files over HTTP/2: read as the client takes them.
 *
 * The process that sends them holds every connection. It read each file as a
 * whole, so one larger than its memory_limit, or several at once, ended the
 * server. The server here has 48 MB of memory and is asked for far more.
 *
 *   php tests/unit-http2-large-files.php
 */
ini_set('memory_limit', '1G');   // this process, not the server
require __DIR__ . '/fixtures/race-harness.php';
foreach (array('Frame', 'Hpack') as $c) require_once __DIR__ . "/../src/Q/WebServer/Http2/$c.php";
rh_require_pool();
if (!extension_loaded('openssl')) { echo "  skip  needs openssl\n"; exit(0); }
list($base, $root) = rh_setup('http2-large-files');
$MB = 1048576;
$F = 'Q_WebServer_Http2_Frame';
$write = function ($path, $mb, $seed) use ($MB) {
	$h = fopen($path, 'wb');
	for ($i = 0; $i < $mb; ++$i) fwrite($h, str_repeat(md5("$seed$i", true), $MB / 16));
	fclose($h);
};
$write("$root/film.mp4", 80, 'a');
$write("$root/other.mp4", 12, 'b');
file_put_contents("$root/large.js", str_repeat("var a = 'some text that compresses well';\n", 200000));   // 8 MB
file_put_contents("$root/small.js", str_repeat("var a = 'some text that compresses well';\n", 40000));    // 1.6 MB
file_put_contents("$root/ok.php", '<?php echo "ok";');
$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => 'localhost'), $key), null, $key, 2);
openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
mkdir("$base/ini");
file_put_contents("$base/ini/memory.ini", "memory_limit=48M\n");
$tls = rh_free_port();
$GLOBALS['rh_extra_args'] = array("--https-port=$tls");
putenv('PHP_INI_SCAN_DIR=' . PHP_CONFIG_FILE_SCAN_DIR . ":$base/ini");
$port = rh_start('server', array('Q' => array('web' => array('http2' => array('enabled' => true),
	'https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem")))), 2);
putenv('PHP_INI_SCAN_DIR');
$pid = rh_server_pid('server');

/** Open a connection and ask for $path on $streams streams; $window: what the client takes per stream. */
$ask = function ($path, $streams = 1, $window = 65535, $method = 'GET', $more = array()) use ($tls, $F) {
	$c = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false, 'alpn_protocols' => 'h2')));
	$s = @stream_socket_client("ssl://127.0.0.1:$tls", $en, $es, 10, STREAM_CLIENT_CONNECT, $c);
	if (!$s) return null;
	stream_set_timeout($s, 30);
	$hpack = new Q_WebServer_Http2_Hpack();
	$out = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" . $F::build($F::SETTINGS, 0, 0, pack('nN', $F::SETTINGS_INITIAL_WINDOW_SIZE, $window));
	for ($i = 0; $i < $streams; ++$i) $out .= $F::build($F::HEADERS, $F::FLAG_END_HEADERS | $F::FLAG_END_STREAM, 1 + 2 * $i,
		$hpack->encode(array_merge(array(array(':method', $method), array(':scheme', 'https'), array(':authority', 'localhost'), array(':path', $path)), $more)));
	fwrite($s, $out);
	return $s;
};
/** Read the answer on stream 1 to its end: status, length stated, encoding, bytes, md5, how it ended. */
$size = 0;   // mean size of the DATA frames read last, of all streams
$read = function ($s, $meanwhile = null) use ($F, &$size) {
	$frames = $all = 0;
	$r = array('status' => '', 'length' => '', 'encoding' => '', 'bytes' => 0, 'md5' => '', 'end' => 'cut');
	if (!$s) return $r;
	$hpack = new Q_WebServer_Http2_Hpack();
	$sum = hash_init('md5');
	while (strlen($h = (string) stream_get_contents($s, 9)) === 9) {
		$n = unpack('N', "\0" . substr($h, 0, 3))[1];
		$b = $n ? (string) stream_get_contents($s, $n) : '';
		$type = ord($h[3]);
		if ($type === $F::DATA) { ++$frames; $all += $n; $size = $all / $frames; }
		$on = unpack('N', substr($h, 5, 4))[1] & 0x7fffffff;
		if ($on !== 1 and $on !== 0) {   // another stream: its bytes count against the connection only
			if ($type === $F::DATA and $n) fwrite($s, $F::build($F::WINDOW_UPDATE, 0, 0, pack('N', $n)));
			elseif ($type === $F::HEADERS) $hpack->decode($b);
			continue;
		}
		if ($type === $F::HEADERS) foreach ($hpack->decode($b) as $f) {
			if ($f[0] === ':status') $r['status'] = $f[1];
			if ($f[0] === 'content-length') $r['length'] = $f[1];
			if ($f[0] === 'content-encoding') $r['encoding'] = $f[1];
		}
		if ($type === $F::DATA) {
			$r['bytes'] += $n;
			hash_update($sum, $b);
			if ($meanwhile) { $meanwhile($r['bytes']); }
			if ($n) fwrite($s, $F::build($F::WINDOW_UPDATE, 0, 0, pack('N', $n)) . $F::build($F::WINDOW_UPDATE, 0, 1, pack('N', $n)));
		}
		if ($type === $F::RST_STREAM) { $r['end'] = 'reset'; break; }
		if (($type === $F::DATA or $type === $F::HEADERS) and (ord($h[4]) & $F::FLAG_END_STREAM)) { $r['end'] = 'whole'; break; }
	}
	$r['md5'] = hash_final($sum);
	return $r;
};
$page = function () use ($port) {
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	if (!$s) return 'refused';
	stream_set_timeout($s, 20);
	fwrite($s, "GET /ok.php HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n");
	return substr((string) stream_get_contents($s), -2);
};
$plain = md5('');

// ── One file larger than the server's memory ──
$r = $read($ask('/film.mp4', 1, 1 << 20));
check('80 MB from a server with 48 MB: whole', $r, array('status' => '200', 'length' => (string) (80 * $MB), 'encoding' => '',
	'bytes' => 80 * $MB, 'md5' => md5_file("$root/film.mp4"), 'end' => 'whole'));
check('... and it goes on', $page(), 'ok');
$r = $read($ask('/film.mp4', 1, 65535, 'HEAD'));
check('HEAD states the length, and sends nothing', $r, array('status' => '200', 'length' => (string) (80 * $MB), 'encoding' => '', 'bytes' => 0, 'md5' => $plain, 'end' => 'whole'));

// ── Many at once, taken slowly: neither memory nor open files ──
$before = count(glob("/proc/$pid/fd/*") ?: array());
$at = array();
for ($i = 0; $i < 5; ++$i) $at[] = $ask('/other.mp4', 100, 16384);
check('five clients that ask 100 times each for 12 MB: others are served', $page(), 'ok');
usleep(500000);
if (is_dir("/proc/$pid/fd")) check('... and few files are open for it', count(glob("/proc/$pid/fd/*") ?: array()) - $before < 80, true);
$r = $read($at[0]);
check('... each gets its file', array($r['status'], $r['bytes'], $r['end']), array('200', 12 * $MB, 'whole'));
check('... in frames that do not shrink to a few bytes', $size > 500 ? true : $size, true);
foreach ($at as $s) if ($s) fclose($s);
unset($at);

// ── Text ──
$gzip = array(array('accept-encoding', 'gzip'));
$r = $read($ask('/small.js', 1, 1 << 20, 'GET', $gzip));
check('1.6 MB of script are compressed', array($r['status'], $r['encoding'], $r['bytes'] < 200000, $r['end']), array('200', 'gzip', true, 'whole'));
$r = $read($ask('/large.js', 1, 1 << 20, 'GET', $gzip));
check('8 MB go as they are, as over HTTP/1.1', array($r['status'], $r['encoding'], $r['md5'], $r['end']), array('200', '', md5_file("$root/large.js"), 'whole'));

// ── Replaced on the way ──
$done = false;
$old = md5_file("$root/film.mp4");
$r = $read($ask('/film.mp4', 1, 65535), function ($n) use (&$done, $write, $root, $base) {
	if ($done or $n < 1048576) return;
	$done = true;
	$write("$base/new.mp4", 80, 'c');
	rename("$base/new.mp4", "$root/film.mp4");
});
check('a file replaced while it is sent: the old one, whole', array($done, $r['end'], $r['bytes'], $r['md5']), array(true, 'whole', 80 * $MB, $old));
$r = $read($ask('/film.mp4', 1, 1 << 20));
check('... the next one gets the new file', array($r['bytes'], $r['md5']), array(80 * $MB, md5_file("$root/film.mp4")));
check('the server still runs', $page(), 'ok');
check('... and has not run out of memory', strpos(rh_log('server'), 'Allowed memory size'), false);
rh_finish();
