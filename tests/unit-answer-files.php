<?php

/**
 * Large answers of a worker (Q_WebServer_AnswerFile), asked of a real server:
 *
 *   A. what a script prints arrives whole, whatever its size and however it
 *      prints it, over HTTP/1.1 and HTTP/2, and the server does not grow;
 *   B. ob_clean() takes back what was printed, and only that; HEAD, headers,
 *      cookies and compression are as for a small answer;
 *   C. a client that reads slowly holds up neither the others nor a worker;
 *      one that takes nothing is let go of;
 *   D. no file is left: not after an answer, a client that goes away, a
 *      worker that dies, or a server that was killed;
 *   E. a name that is not one of these files is refused.
 *
 *   F. the same for php-cgi and a script in a process of its own, over HTTP/1.1
 *      and HTTP/2: whole, with its status, headers and every cookie.
 *
 *   php tests/unit-answer-files.php
 */

ini_set('memory_limit', '1G');   // this process, not the server
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('answer-files');
$MB = 1048576;
$dir = $base . DS . 'bodies';
mkdir($dir);
$piece = '';
for ($i = 0; strlen($piece) < 65536; ++$i) $piece .= hash('sha512', "a $i", true);
$f = fopen("$base/big", 'wb');
for ($i = 0; $i < 1600; ++$i) fwrite($f, $piece);
fclose($f);
$sum = md5_file("$base/big");
file_put_contents("$root/get.php", '<?php
header("Content-Type: application/octet-stream"); header("X-Mine: yes"); setcookie("c", "1");
$n = (int) $_GET["n"]; $f = fopen("' . $base . '/big", "rb");
switch ($_GET["how"]) {
case "readfile": while (ob_get_level() > 1) ob_end_clean(); readfile("' . $base . '/big"); break;
case "echo": echo fread($f, $n); break;
case "flush": for (; $n > 0; $n -= 65536) { echo fread($f, min($n, 65536)); @ob_flush(); flush(); } break;
case "buffer": ob_start(); for (; $n > 0; $n -= 65536) echo fread($f, min($n, 65536)); break;
default: for (; $n > 0; $n -= 65536) echo fread($f, min($n, 65536));
}');
file_put_contents("$root/clean.php", '<?php header("Content-Type: application/octet-stream");
for ($i = 0; $i < 160; ++$i) echo str_repeat("x", 65536);
ob_clean(); echo "only this";');
file_put_contents("$root/part.php", '<?php header("Content-Type: application/octet-stream");
for ($i = 0; $i < 96; ++$i) echo str_repeat("k", 65536);
ob_flush();
for ($i = 0; $i < 96; ++$i) echo str_repeat("x", 65536);
ob_clean(); echo "end";');
file_put_contents("$root/text.php", '<?php for ($i = 0; $i < 96; ++$i) echo str_repeat("text ", 13107), "\n";');
file_put_contents("$root/die.php", '<?php for ($i = 0; $i < 160; ++$i) echo str_repeat("x", 65536); posix_kill(getmypid(), SIGKILL);');
file_put_contents("$root/ok.php", '<?php echo getmypid();');
$cgi = '';
foreach (array(dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))) as $b) {
	if ($b !== '' and is_executable($b)) { $cgi = $b; break; }
}
file_put_contents("$root/cgi-get.php", $program = '<?php
header("Content-Type: application/octet-stream"); header("X-Sapi: " . PHP_SAPI); http_response_code(203);
setcookie("one", "1"); setcookie("two", "2");
$n = (int) $_GET["n"]; $f = fopen("' . $base . '/big", "rb");
for (; $n > 0; $n -= 65536) echo fread($f, min($n, 65536));');
file_put_contents("$root/fresh.php", $program);
file_put_contents("$root/cgi-hang.php", '<?php echo "part"; flush(); sleep(30);');
file_put_contents("$root/none.php", '<?php http_response_code((int) $_GET["s"]); for ($i = 0; $i < 160; ++$i) echo str_repeat("x", 65536);');
$tls = rh_free_port();
$GLOBALS['rh_extra_args'] = array('--https-port=' . $tls);
$config = array('Q' => array('webserver' => array(
	'body' => array('dir' => $dir, 'keepFree' => '16M'), 'timeout' => array('send' => 6),
	'cgi' => array('patterns' => array('cgi-*'), 'binary' => $cgi, 'timeout' => 3),
	'freshProcess' => array('scripts' => array('/fresh.php'), 'binary' => $cgi),
), 'web' => array('http2' => array('enabled' => true))));
$port = rh_start('answer-files', $config, 3);
$server = rh_server_pid('answer-files');

function files()
{
	global $dir;
	for ($i = 0; $i < 40 and ($n = count(glob($dir . DS . 'qbix-answer-*'))); ++$i) usleep(50000);
	return $n;
}
function ask($port, $path, $method = 'GET', $more = '')
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 30);
	fwrite($s, "$method $path HTTP/1.1\r\nHost: t\r\nConnection: close\r\n$more\r\n");
	return $s;
}
function get($port, $path, $method = 'GET', $more = '')
{
	$p = explode("\r\n\r\n", (string) stream_get_contents(ask($port, $path, $method, $more)), 2);
	return array($p[0], $p[1] ?? '');
}
function peak()
{
	global $server;
	return preg_match('/VmHWM:\s*(\d+)/', (string) @file_get_contents("/proc/$server/status"), $m) ? $m[1] / 1024 : 0;
}
$limit = 4194304;

// ── A ───────────────────────────────────────────────────────────
get($port, '/ok.php');
$before = peak();
$all = file_get_contents("$base/big");
foreach (array(1000, $limit, $limit + 1, 30 * $MB) as $n) {
	foreach (array('echo', 'loop', 'flush', 'buffer') as $how) {
		$r = get($port, "/get.php?n=$n&how=$how");
		check("A. $n bytes, $how", array(strtok($r[0], "\r"), strlen($r[1]), md5($r[1])), array('HTTP/1.1 200 OK', $n, md5(substr($all, 0, $n))));
	}
}
unset($all);
$r = get($port, '/get.php?n=0&how=readfile');
check('A. 100 MB', array(strlen($r[1]), md5($r[1])), array(100 * $MB, $sum));
check('A. its length and headers', array((bool) strpos($r[0], 'Content-Length: ' . 100 * $MB), (bool) strpos($r[0], 'X-Mine: yes'),
	(bool) strpos($r[0], 'Set-Cookie: c=1')), array(true, true, true));
unset($r);
$h2 = strpos((string) shell_exec('curl --version 2>/dev/null'), 'HTTP2') !== false;
if ($h2) {
	$curl = 'curl -sk --http2 --max-time 60 ';
	$url = escapeshellarg("https://127.0.0.1:$tls/get.php?n=0&how=readfile");
	check('A. 100 MB over HTTP/2', trim((string) shell_exec("$curl $url | md5sum | cut -c1-32")), $sum);
	// Three at once on one connection, and a page asked for beside them.
	$small = escapeshellarg("https://127.0.0.1:$tls/get.php?n=1000&how=echo");
	$one = array();
	for ($i = 0; $i < 3; ++$i) $one[] = "-o $base/got$i $url";
	shell_exec("$curl --parallel --parallel-immediate " . implode(' ', $one) . " -o $base/small $small -w '%{time_total} %{size_download}\\n' > $base/times");
	$sums = array();
	for ($i = 0; $i < 3; ++$i) $sums[] = @md5_file("$base/got$i");
	check('A. three at once over HTTP/2', $sums, array($sum, $sum, $sum));
	$times = array();
	foreach (file("$base/times") as $l) { list($t, $n) = explode(' ', trim($l)); $times[$n > 1000 ? 'large' : 'small'][] = (float) $t; }
	check('A. the page is there before they are', count($times['small'] ?? array()) === 1 and $times['small'][0] < min($times['large']), true);
	$head = (string) shell_exec("$curl -I $url");
	check('A. HEAD over HTTP/2', array((bool) stripos($head, 'content-length: ' . 100 * $MB), (bool) stripos($head, 'x-mine: yes')), array(true, true));
	// Slower than the server: 5 MB of 100 MB read, then gone.
	shell_exec("curl -sk --http2 --limit-rate 5M --max-time 2 -o /dev/null $url");
} else rh_note('no curl with HTTP/2 here');
$grew = peak() - $before;
rh_note(sprintf('peak of the server process: %.0f MB before, %.0f MB more after', $before, $grew));
check('A. the server process grew by less than 32 MB', $grew < 32, true);
check('D. no file is left', files(), 0);

// ── F ───────────────────────────────────────────────────────────
if ($cgi !== '') {
	$before = peak();
	foreach (array('cgi-get', 'fresh') as $script) {
		foreach (array(0, 1000, 2 * $MB, 100 * $MB) as $n) {
			$want = array(203, $n, $n === 100 * $MB ? $sum : md5((string) file_get_contents("$base/big", false, null, 0, $n)), true, 2);
			$r = get($port, "/$script.php?n=$n");
			check("F. $script, $n bytes", array((int) substr($r[0], 9, 3), strlen($r[1]), md5($r[1]),
				strpos($r[0], 'X-Sapi: cgi-fcgi') !== false, substr_count(strtolower($r[0]), 'set-cookie: ')), $want);
			unset($r);
			if (!$h2) continue;
			$u = escapeshellarg("https://127.0.0.1:$tls/$script.php?n=$n");
			file_put_contents("$base/body", '');
			shell_exec("$curl -D $base/head -o $base/body $u");
			clearstatcache();
			$head = (string) @file_get_contents("$base/head");
			check("F. $script, $n bytes, HTTP/2", array((int) substr($head, 7, 3), (int) filesize("$base/body"), md5_file("$base/body"),
				strpos($head, 'x-sapi: cgi-fcgi') !== false, substr_count($head, 'set-cookie: ')), $want);
		}
	}
	if ($h2) {
		$t = microtime(true);
		check('F. HTTP/2: one past its time limit', trim((string) shell_exec("$curl -o /dev/null -w '%{http_code}' " . escapeshellarg("https://127.0.0.1:$tls/cgi-hang.php"))), '504');
		check('F. at the limit', microtime(true) - $t < 6, true);
		// Several on one connection, each with its own answer.
		$one = array();
		foreach (array(1, 2, 3, 4) as $i) $one[] = "-o $base/m$i " . escapeshellarg("https://127.0.0.1:$tls/cgi-get.php?n=" . $i * 1000);
		shell_exec("$curl --parallel --parallel-immediate " . implode(' ', $one));
		check('F. four at once on one connection', array_map(function ($i) use ($base) { return (int) @filesize("$base/m$i"); }, array(1, 2, 3, 4)), array(1000, 2000, 3000, 4000));
	}
	rh_note(sprintf('peak of the server process: %.0f MB more with php-cgi and fresh processes', $grew = peak() - $before));
	check('F. the server process grew by less than 16 MB', $grew < 16, true);
	check('F. no file is left', files(), 0);
} else rh_note('no php-cgi here');

// ── B ───────────────────────────────────────────────────────────
check('B. ob_clean() takes back 10 MB', get($port, '/clean.php')[1], 'only this');
$r = get($port, '/part.php');
check('B. but not what was flushed', array(strlen($r[1]), substr($r[1], -4)), array(6 * $MB + 3, 'kend'));
$r = get($port, '/get.php?n=0&how=readfile', 'HEAD');
check('B. HEAD', array((bool) strpos($r[0], 'Content-Length: ' . 100 * $MB), $r[1]), array(true, ''));
$r = get($port, '/text.php', 'GET', "Accept-Encoding: gzip\r\n");
check('B. text is compressed', array((bool) stripos($r[0], 'Content-Encoding: gzip'), strlen((string) @gzdecode($r[1]))), array(true, 96 * 65536));
check('B. or not, as the client asks', strlen(get($port, '/text.php')[1]), 96 * 65536);
foreach (array(204, 304) as $status) {
	$r = get($port, "/none.php?s=$status");
	check("B. $status has no body", array((int) substr($r[0], 9, 3), $r[1]), array($status, ''));
}
check('B. no file is left', files(), 0);

// ── C ───────────────────────────────────────────────────────────
$slow = array();
$ended = function () { return substr_count(rh_log('answer-files'), 'GET /get.php?n=0&how=readfile ('); };
$were = $ended();
for ($i = 0; $i < 6; ++$i) $slow[$i] = ask($port, '/get.php?n=0&how=readfile');
// Until all six scripts have ended: while they write, two for each worker,
// a page waits for them on any disk. What must not hold up a page is the
// clients that do not read.
for ($i = 0; $i < 100 and $ended() - $were < 6; ++$i) usleep(50000);
$t = microtime(true);
$r = get($port, '/ok.php');
check('C. six that read nothing yet, three workers: a page is answered', array(ctype_digit($r[1]), microtime(true) - $t < 1), array(true, true));
$h = hash_init('md5');
$raw = '';
$n = 0;
while (!feof($slow[0])) {
	$x = (string) fread($slow[0], 1048576);
	if ($n === 0) { $raw .= $x; $at = strpos($raw, "\r\n\r\n"); if ($at === false) continue; $x = substr($raw, $at + 4); }
	$n += strlen($x);
	hash_update($h, $x);
	if ($n < 20 * $MB) usleep(20000);
}
check('C. one of them reads after all, slowly', array($n, hash_final($h)), array(100 * $MB, $sum));
// Over TLS a write taken in part goes on with the same bytes, at another place
// in memory. How often that happens depends on the system's socket buffers: to
// see it on every piece, run this with net.ipv4.tcp_wmem at "4096 16384 65536".
$ctx = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false)));
$c = stream_socket_client("ssl://127.0.0.1:$tls", $en, $es, 5, STREAM_CLIENT_CONNECT, $ctx);
fwrite($c, "GET /get.php?n=" . 30 * $MB . "&how=loop HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n");
$raw = '';
for ($i = 0; !feof($c); ++$i) { $raw .= (string) fread($c, 8192); if ($i % 40 === 0) usleep(2000); }
fclose($c);
check('C. slowly over TLS, HTTP/1.1', md5((string) substr($raw, strpos($raw, "\r\n\r\n") + 4)), md5((string) file_get_contents("$base/big", false, null, 0, 30 * $MB)));
unset($raw);
sleep(9);
$cut = 0;
for ($i = 1; $i < 6; ++$i) { $n = strlen((string) stream_get_contents($slow[$i])); if ($n < 100 * $MB) ++$cut; fclose($slow[$i]); }
check('C. those that took nothing for six seconds were let go of', $cut, 5);

// ── D ───────────────────────────────────────────────────────────
$s = ask($port, '/get.php?n=0&how=readfile');
fread($s, 8192);
fclose($s);
check('D. a client that goes away', files(), 0);
check('D. a worker that dies: 502', substr(get($port, '/die.php')[0], 9, 3), '502');
check('D. and its file is gone', files(), 0);
file_put_contents($mine = $dir . DS . 'qbix-answer-notes.txt', 'x');
$gone = proc_open(array(PHP_BINARY, '-r', 'exit(0);'), array(), $np);
$pid = proc_get_status($gone)['pid'];
proc_close($gone);
file_put_contents($left = $dir . DS . "qbix-answer-$pid-5-" . str_repeat('a', 24), 'x');
$second = rh_start('answer-files-2', array('Q' => array('webserver' => array('body' => array('dir' => $dir)))), 1);
get($second, '/ok.php');
check('D. one left behind goes at the next start, and nothing else', array(is_file($left), is_file($mine)), array(false, true));

// ── E ───────────────────────────────────────────────────────────
eval('class Q_Config { static function get() { $a = func_get_args(); return array_slice($a, 0, 4) === array("Q", "webserver", "body", "dir") ? $GLOBALS["dir"] : end($a); } }');
require_once __DIR__ . '/../src/Q/WebServer/Body.php';
require_once __DIR__ . '/../src/Q/WebServer/AnswerFile.php';
$A = 'Q_WebServer_AnswerFile';
check('E. the limit here is the one there', $A::LIMIT, $limit);
$name = function ($c) { return 'qbix-answer-1-2-' . str_repeat($c, 24); };
file_put_contents("$base/secret", 'secret');
symlink("$base/secret", $dir . DS . $name('a'));
file_put_contents($dir . DS . $name('b'), 'mine!!');
check('E. another name', array($A::take('../secret', 6), $A::take("$base/secret", 6), $A::take('qbix-answer-notes.txt', 1), $A::take($name('a') . "\n", 6)), array(null, null, null, null));
check('E. another user\'s file', $A::take($name('b'), 6, posix_geteuid() + 1), null);
check('E. another size', $A::take($name('b'), 7, posix_geteuid()), null);
posix_mkfifo($dir . DS . $name('c'), 0600);
$t = microtime(true);
check('E. a pipe, at once', array($A::take($name('c'), 0, posix_geteuid()), microtime(true) - $t < 1), array(null, true));
check('E. what was refused is still there', array(is_file("$base/secret"), is_file($dir . DS . $name('b'))), array(true, true));
$h = $A::take($name('b'), 6, posix_geteuid());
check('E. the right one, whose name is gone', array($h ? fread($h, 10) : null, is_file($dir . DS . $name('b'))), array('mine!!', false));

rh_finish();
