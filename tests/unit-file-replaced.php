<?php
/**
 * A static file replaced while the server runs.
 *
 * The server process remembered a file's size and date, with no request's end
 * at which to forget them. After a deploy a visitor got the new file cut to
 * the length of the old one, under the old ETag, for some seconds.
 *
 *   php tests/unit-file-replaced.php
 */
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('file-replaced');
mkdir("$base/files");
file_put_contents("$root/download.php", '<?php header("Content-Type: video/mp4"); header("X-Accel-Redirect: /files/x.mp4");');
$put = function ($to, $n, $c) use ($base) {
	file_put_contents("$base/new", str_repeat($c, $n));
	rename("$base/new", $to);
	return $n;
};
$secure = array();
$tls = 0;
if (extension_loaded('openssl')) {
	$tls = rh_free_port();
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => 'localhost'), $key), null, $key, 2);
	openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
	file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
	$secure = array('https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem"));
	$GLOBALS['rh_extra_args'] = array("--https-port=$tls");
}
$port = rh_start('server', array('Q' => array('web' => $secure, 'webserver' => array('accel' => array('mappings' => array('/files' => "$base/files"))))), 2);
/** Status, length stated, bytes that came, what they are, ETag. */
$ask = function ($path, $over = 'tcp', $headers = '') use ($port, $tls) {
	$c = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false)));
	$s = @stream_socket_client("$over://127.0.0.1:" . ($over === 'ssl' ? $tls : $port), $en, $es, 5, STREAM_CLIENT_CONNECT, $c);
	if (!$s) return array('refused');
	stream_set_timeout($s, 5);
	fwrite($s, "GET $path HTTP/1.1\r\nHost: t\r\nConnection: close\r\n$headers\r\n");
	$r = explode("\r\n\r\n", (string) stream_get_contents($s), 2) + array('', '');
	return array(substr($r[0], 9, 3), preg_match('/^content-length: (\d+)/mi', $r[0], $m) ? (int) $m[1] : -1,
		strlen($r[1]), count_chars($r[1], 3), preg_match('/^etag: (\S+)/mi', $r[0], $m) ? $m[1] : '');
};
$large = 3000000;
foreach (array('tcp' => 'HTTP', 'ssl' => 'HTTPS') as $over => $name) {
	if ($over === 'ssl' and !$tls) continue;
	foreach (array('longer' => 2 * $large, 'shorter' => $large / 2) as $how => $then) {
		$put("$root/$over$how.mp4", $large, 'a');
		$old = $ask("/$over$how.mp4", $over);
		check("$name: a large file", array_slice($old, 0, 4), array('200', $large, $large, 'a'));
		$put("$root/$over$how.mp4", $then, 'b');
		$new = $ask("/$over$how.mp4", $over);
		check("... replaced by one that is $how: the new one, whole, at once", array_slice($new, 0, 4), array('200', $then, $then, 'b'));
		check('... with an ETag of its own', $new[4] !== $old[4], true);
		check('... and the old ETag gets it too', $ask("/$over$how.mp4", $over, "If-None-Match: $old[4]\r\n")[0], '200');
	}
}
// A small one is kept in memory and compared with the disk once a second.
$put("$root/small.txt", 3000, 'a');
check('a small file', array_slice($ask('/small.txt'), 0, 4), array('200', 3000, 3000, 'a'));
$put("$root/small.txt", 6000, 'b');
touch("$root/small.txt", $date = filemtime("$root/small.txt") - 5);
usleep(1200000);
check('... replaced: the new one after a second', array_slice($ask('/small.txt'), 0, 4), array('200', 6000, 6000, 'b'));
touch("$root/small.txt", $date);
$put("$root/small.txt", 7000, 'c');
touch("$root/small.txt", $date);
usleep(1200000);
check('... replaced by one of the same date', array_slice($ask('/small.txt'), 0, 4), array('200', 7000, 7000, 'c'));
// A compressed copy beside the file.
$put("$root/page.css", 4000, 'a'); $put("$root/page.css.gz", 2000, 'c');
check('a compressed copy', array_slice($ask('/page.css', 'tcp', "Accept-Encoding: gzip\r\n"), 0, 4), array('200', 2000, 2000, 'c'));
$put("$root/page.css.gz", 1000, 'd');
check('... replaced', array_slice($ask('/page.css', 'tcp', "Accept-Encoding: gzip\r\n"), 0, 4), array('200', 1000, 1000, 'd'));
// X-Accel-Redirect.
$put("$base/files/x.mp4", $large, 'a');
check('a file a script names', array_slice($ask('/download.php'), 0, 4), array('200', $large, $large, 'a'));
$put("$base/files/x.mp4", 2 * $large, 'b');
check('... replaced', array_slice($ask('/download.php'), 0, 4), array('200', 2 * $large, 2 * $large, 'b'));
rh_finish();
