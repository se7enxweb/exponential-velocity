<?php

/**
 * A large request body, in a file (Q_WebServer_Body), for what the server
 * does not run in a worker itself: php-cgi, a script in a process of its own
 * (freshProcess) and a host passed on to another server (upstreams). Each
 * reads all of it, the server process does not grow, and no file is left --
 * nor when the other side answers without reading it.
 *
 *   php tests/unit-body-files-passed-on.php
 */

ini_set('memory_limit', '1G');   // this process, not the server
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
$cgi = '';
foreach (array(dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))) as $b) {
	if ($b !== '' and is_executable($b)) { $cgi = $b; break; }
}
if ($cgi === '') { printf("  skip  needs php-cgi\n"); exit(0); }
list($base, $root) = rh_setup('body-passed-on');
$MB = 1048576;
// php-cgi has the limits of its own php.ini, 8 MB without one.
file_put_contents("$base/php-cgi", "#!/bin/sh\nexec $cgi -d post_max_size=300M \"\$@\"\n");
chmod("$base/php-cgi", 0755);
$cgi = "$base/php-cgi";
$dir = $base . DS . 'bodies';
mkdir($dir);
$read = '<?php
$h = hash_init("md5"); $n = 0; $f = fopen("php://input", "r");
while (!feof($f)) { $x = fread($f, 65536); $n += strlen($x); hash_update($h, $x); }
echo $n, " ", hash_final($h), " ", $_SERVER["CONTENT_LENGTH"] ?? "none", " ", PHP_SAPI;
';
foreach (array('cgi-read', 'fresh', 'pool') as $n) file_put_contents("$root/$n.php", $read);
file_put_contents("$root/cgi-not.php", '<?php echo "not read";');
file_put_contents("$root/not.php", '<?php echo "not read";');

$limits = array('postMaxSize' => '300M',
	'body' => array('dir' => $dir, 'keepFree' => '16M', 'totalMemory' => '16M'));
// A plain server of PHP's own is the other server; it is given the whole
// body in memory, so it gets a limit that allows for that.
$behind = rh_free_port();
$other = proc_open(array(PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'post_max_size=300M', '-S', "127.0.0.1:$behind", '-t', $root),
	array(0 => array('file', '/dev/null', 'r'), 1 => array('file', "$base/other.log", 'w'), 2 => array('file', "$base/other.log", 'a')), $op);
$GLOBALS['rh']['children'][] = $other;
$limits['cgi'] = array('patterns' => array('cgi-*'), 'binary' => $cgi, 'timeout' => 60);
$tls = rh_free_port();
$GLOBALS['rh_extra_args'] = array('--https-port=' . $tls);
$port = rh_start('body-passed-on', array('Q' => array('webserver' => $limits + array(
	'freshProcess' => array('scripts' => array('/fresh.php'), 'binary' => $cgi, 'timeout' => 60),
	'upstreams' => array('other' => "127.0.0.1:$behind"),
), 'web' => array('http2' => array('enabled' => true)))), 2);
$server = rh_server_pid('body-passed-on');

function files()
{
	global $dir;
	for ($i = 0; $i < 40 and ($n = count(glob($dir . DS . 'qbix-bodies-*' . DS . '*'))); ++$i) usleep(50000);
	return $n;
}
function send($port, $host, $path, $body, $chunk = 0)
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 60);
	fwrite($s, "POST $path HTTP/1.1\r\nHost: $host\r\nConnection: close\r\nContent-Type: application/octet-stream\r\n"
		. ($chunk ? "Transfer-Encoding: chunked\r\n\r\n" : 'Content-Length: ' . strlen($body) . "\r\n\r\n"));
	for ($at = 0, $n = strlen($body), $step = $chunk ?: 1048576; $at < $n; $at += $step) {
		$p = substr($body, $at, $step);
		if (@fwrite($s, $chunk ? dechex(strlen($p)) . "\r\n$p\r\n" : $p) === false) break;
	}
	if ($chunk) @fwrite($s, "0\r\n\r\n");
	$raw = (string) @stream_get_contents($s);
	fclose($s);
	$p = explode("\r\n\r\n", $raw, 2);
	return array((int) substr($raw, 9, 3), $p[1] ?? '');
}
function peak()
{
	global $server;
	return preg_match('/VmHWM:\s*(\d+)/', (string) @file_get_contents("/proc/$server/status"), $m) ? $m[1] / 1024 : 0;
}

$bytes = '';
for ($i = 0; strlen($bytes) < 65536; ++$i) $bytes .= hash('sha512', "p $i", true);
$bytes = str_repeat($bytes, 1600);   // 100 MB
$before = peak();
foreach (array(1000, 2 * $MB + 3, strlen($bytes)) as $n) {
	$b = substr($bytes, 0, $n);
	$sum = md5($b);
	foreach (array(array('php-cgi', 't', '/cgi-read.php', 'cgi-fcgi'), array('a fresh process', 't', '/fresh.php', 'cgi-fcgi'),
		array('another server', 'other', '/pool.php', 'cli-server'), array('a worker', 't', '/pool.php', 'cli')) as $to) {
		foreach (array(0, 700001) as $chunk) {
			$r = send($port, $to[1], $to[2], $b, $chunk);
			check("$n bytes for $to[0], " . ($chunk ? 'chunked' : 'with length'), $r, array(200, "$n $sum $n $to[3]"));
		}
	}
	check("$n bytes: no file is left", files(), 0);
}
// Over HTTP/2. A host passed on is served over HTTP/1.1 only: refused, and
// the body is not kept.
if (strpos((string) shell_exec('curl --version 2>/dev/null'), 'HTTP2') !== false) {
	file_put_contents("$base/big", $bytes);
	$h2 = function ($host, $path) use ($base, $tls) {
		return explode('|', (string) shell_exec('curl -sk --max-time 60 --http2 -w "|%{http_code}|%{http_version}" -H "Content-Type: application/octet-stream" --data-binary @'
			. escapeshellarg("$base/big") . " --resolve $host:$tls:127.0.0.1 " . escapeshellarg("https://$host:$tls$path")));
	};
	$whole = strlen($bytes) . ' ' . md5($bytes) . ' ' . strlen($bytes);
	// cgi.patterns is read on the HTTP/1.1 path only: over HTTP/2 a worker runs the script.
	$r = $h2('t', '/cgi-read.php');
	check('HTTP/2, 100 MB for a script of cgi.patterns', array(preg_replace('/ \S+$/', '', $r[0]), $r[1] ?? ''), array($whole, '200'));
	check('HTTP/2, 100 MB for a fresh process', $h2('t', '/fresh.php'), array("$whole cgi-fcgi", '200', '2'));
	check('HTTP/2, 100 MB for a worker', $h2('t', '/pool.php'), array("$whole cli", '200', '2'));
	$r = $h2('other', '/pool.php');
	check('HTTP/2, 100 MB for another server', array($r[1] ?? '', $r[2] ?? ''), array('502', '2'));
	check('HTTP/2: no file is left', files(), 0);
} else rh_note('no curl with HTTP/2 here');
$r = send($port, 't', '/cgi-not.php', $bytes);
check('php-cgi that does not read it', $r, array(200, 'not read'));
check('no file is left', files(), 0);
$r = send($port, 'other', '/not.php', $bytes);
check('another server that does not use it', $r, array(200, 'not read'));
proc_terminate($other);
usleep(300000);
$r = send($port, 'other', '/pool.php', $bytes);
check('another server that is not there', $r[0], 502);
check('no file is left', files(), 0);
$grew = peak() - $before;
check('the server process grew by less than 16 MB', $grew < 16, true);
rh_note(sprintf('peak of the server process: %.0f MB before, %.0f MB more after', $before, $grew));

rh_finish();
