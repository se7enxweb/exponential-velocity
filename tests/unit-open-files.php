<?php
/**
 * A server whose limit for open files (ulimit -n) is reached: more connections
 * come than it may have files.
 *   A. It rests: no processor time while they are there.
 *   B. The requests of those it accepted are answered, also those that need
 *      files of their own. The others are told, and the log says why.
 *   C. When they have gone, everybody is served again.
 *   D. When nothing at all can be opened, it does not spin either.
 *
 *   php tests/unit-open-files.php
 */
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
if (!function_exists('posix_setrlimit') or !is_dir('/proc/self/fd')) { printf("  skip  needs posix_setrlimit() and /proc\n"); exit(0); }
$had = posix_getrlimit();
$hard = $had['hard openfiles'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $had['hard openfiles'];
if ($hard !== POSIX_RLIMIT_INFINITY and $hard < 1000) { printf("  skip  needs 1000 open files\n"); exit(0); }
list($base, $root) = rh_setup('open-files');
file_put_contents("$root/small.php", '<?php echo "small";');
file_put_contents("$root/large.php", '<?php echo str_repeat("0123456789", 600000);');
file_put_contents("$root/length.php", '<?php echo strlen(file_get_contents("php://input"));');
file_put_contents("$root/file.zip", str_repeat('b', 3000000));
mkdir("$base/handlers/a/page", 0777, true);
file_put_contents("$base/handlers/a/page/get.php", '<?php function a_page_get($p) { echo "page"; }');
$tls = 0;
if (extension_loaded('openssl')) {
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => 'localhost'), $key), null, $key, 2);
	openssl_x509_export($crt, $crtPem); openssl_pkey_export($key, $keyPem);
	file_put_contents("$base/cert.pem", $crtPem); file_put_contents("$base/key.pem", $keyPem);
	$tls = rh_free_port();
	$GLOBALS['rh_extra_args'] = array("--https-port=$tls");
}
$config = array('Q' => array('routes' => array('$module/$action' => new stdClass)));
if ($tls) $config['Q']['web'] = array('https' => array('mode' => 'manual', 'cert' => "$base/cert.pem", 'key' => "$base/key.pem"));
posix_setrlimit(POSIX_RLIMIT_NOFILE, 200, $hard);
$port = rh_start('files', $config, 2);
$pid = rh_server_pid('files');
posix_setrlimit(POSIX_RLIMIT_NOFILE, 1000, $hard);

$ticks = function () use ($pid) {
	$f = explode(' ', substr(strrchr((string) file_get_contents("/proc/$pid/stat"), ')'), 2));
	return $f[11] + $f[12];
};
$open = function () use ($pid) { return count(scandir("/proc/$pid/fd")) - 2; };
$ask = function ($s, $path, $body = '') {
	if (!$s) return array('', 0);
	fwrite($s, ($body === '' ? 'GET' : 'POST') . " $path HTTP/1.1\r\nHost: x\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n");
	for ($i = 0; $i < strlen($body); $i += $n) { $n = @fwrite($s, substr($body, $i, 65536)); if (!$n) break; }
	stream_set_timeout($s, 5);
	$t = (string) stream_get_contents($s);
	return array(substr($t, 9, 3), strlen((string) substr($t, (int) strpos($t, "\r\n\r\n") + 4)));
};
$connect = function ($port) { return @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 2); };

$c = array();
for ($i = 0; $i < 260; ++$i) $c[$i] = $connect($tls && $i % 2 && $i > 20 ? $tls : $port);
usleep(500000);
$before = $ticks();
sleep(2);
$spent = $ticks() - $before;
check('A. more connections than files: the server rests', $spent < 40 ?: $spent, true);
check('A. some files are left', $open() <= 170 ?: $open(), true);

foreach (array(array('/small.php', 5), array('/file.zip', 3000000), array('/large.php', 6000000), array('/a/page', 4),
	array('/length.php', 7, str_repeat('z', 3000000))) as $i => $r) {
	check("B. $r[0] on a connection it has", $ask($c[$i], $r[0], $r[2] ?? ''), array('200', $r[1]));
}
stream_set_timeout($c[258], 3);
check('B. one too many: 503', substr((string) stream_get_contents($c[258]), 9, 3), '503');
if ($tls) { stream_set_timeout($c[259], 3); check('B. over HTTPS: closed', array(stream_get_contents($c[259]), feof($c[259])), array('', true)); }
check('B. the log says why', strpos(rh_log('files'), 'files are open, 200 are allowed') !== false, true);

foreach ($c as $s) if ($s) fclose($s);
$c = array();
usleep(500000);
check('C. they have gone', $open() < 40 ?: $open(), true);
$ok = 0;
for ($i = 0; $i < 20; ++$i) if ($ask($connect($port), '/small.php') === array('200', 5)) ++$ok;
check('C. everybody is served', $ok, 20);

// ── D ── Its limit is taken away while it runs.
if (trim((string) shell_exec('command -v prlimit 2>/dev/null')) !== '') {
	shell_exec("prlimit --pid $pid --nofile=10:$hard 2>/dev/null");
	$c = array($connect($port), $connect($port));
	usleep(300000);
	$before = $ticks();
	sleep(2);
	$spent = $ticks() - $before;
	check('D. nothing can be opened: it does not spin', $spent < 40 ?: $spent, true);
	shell_exec("prlimit --pid $pid --nofile=200:$hard 2>/dev/null");
	check('D. and accepts when it can again', $ask($c[1], '/small.php'), array('200', 5));
} else rh_note('no prlimit: D not run');
rh_finish();
