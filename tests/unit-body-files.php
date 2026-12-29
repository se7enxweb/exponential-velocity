<?php

/**
 * Request bodies over Q.webserver.body.inMemory go to a file while they
 * arrive, and the worker reads them there.
 *
 *   A. what arrives is what was sent: php://input, multipart, urlencoded and
 *      JSON, with a length and chunked, with a worker whose memory_limit is
 *      far below the body;
 *   B. the server process does not grow with them;
 *   C. no file is left: after the answer, a connection cut in the middle, a
 *      sender that is too slow, a worker that dies;
 *   D. more than all files together may take is refused, 413 or 503, and
 *      a small body still taken;
 *   E. what a killed server leaves behind, the next one removes, and nothing
 *      else;
 *
 * That Q_WebServer_Multipart makes of a body what parseMultipart() makes of it
 * is in tests/unit-multipart-form-fields.php.
 *
 *   php tests/unit-body-files.php
 */

ini_set('memory_limit', '1G');   // this process, not the server
require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('body-files');
$MB = 1048576;
$dir = $base . DS . 'bodies';
mkdir($dir);
// What must stay: another name, a file, a directory of a server that runs.
mkdir($dir . DS . 'qbix-bodies-1-mine');
file_put_contents($dir . DS . 'keep.txt', 'x');
$stat = (string) @file_get_contents('/proc/self/stat');
$start = $stat ? explode(' ', substr($stat, strrpos($stat, ')') + 2))[19] : 0;
mkdir($live = $dir . DS . 'qbix-bodies-' . getmypid() . "-$start-0123456789ab");
file_put_contents($live . DS . str_repeat('a', 32), 'x');
// What must go: of a process that is not there.
$gone = proc_open(array(PHP_BINARY, '-r', 'exit(0);'), array(), $np);
$pid = proc_get_status($gone)['pid'];
proc_close($gone);
mkdir($dead = $dir . DS . 'qbix-bodies-' . $pid . '-5-0123456789ab');
file_put_contents($dead . DS . str_repeat('b', 32), 'x');
// And one with a file no server of ours named: the file is not touched.
mkdir($odd = $dir . DS . 'qbix-bodies-' . $pid . '-5-ba9876543210');
file_put_contents($odd . DS . 'notes.txt', 'x');
// Of one that is gone too, whose number a process that runs has now.
mkdir($reused = $dir . DS . 'qbix-bodies-' . getmypid() . '-5-0123456789ab');
file_put_contents($reused . DS . str_repeat('c', 32), 'x');

file_put_contents($root . DS . 'index.php', '<?php
$h = hash_init("md5"); $n = 0; $f = fopen("php://input", "r");
while (!feof($f)) { $x = fread($f, 65536); $n += strlen($x); hash_update($h, $x); }
echo $n, " ", hash_final($h);
');
file_put_contents($root . DS . 'form.php', '<?php
$out = array("post" => array_map(function ($v) { return is_string($v) && strlen($v) > 99 ? md5($v) : $v; }, $_POST));
foreach ($_FILES as $k => $f) $out["files"][$k] = array($f["name"], $f["size"], $f["error"],
	$f["tmp_name"] ? md5_file($f["tmp_name"]) : "", $f["tmp_name"] ? is_uploaded_file($f["tmp_name"]) : false);
if (!empty($_FILES["one"]["tmp_name"])) {
	$out["moved"] = move_uploaded_file($_FILES["one"]["tmp_name"], __DIR__ . "/moved.bin");
}
$out["length"] = $_SERVER["CONTENT_LENGTH"] ?? null;
$f = fopen("php://input", "r"); fseek($f, -10, SEEK_END); $out["end"] = fread($f, 100); $out["eof"] = feof($f);
echo json_encode($out);
');
file_put_contents($root . DS . 'die.php', '<?php posix_kill(getmypid(), SIGKILL);');
file_put_contents($root . DS . 'late.php', '<?php usleep(700000); echo md5(file_get_contents("php://input"));');
$port = rh_start('body-files', array('Q' => array('webserver' => array(
	'postMaxSize' => '300M', 'uploadMaxFilesize' => '200M',
	'body' => array('dir' => $dir, 'totalDisk' => '260M', 'keepFree' => '16M', 'totalMemory' => '16M', 'minRate' => '1M'),
	'timeout' => array('read' => 2, 'body' => 5, 'linger' => 1),
))), 3);
$server = rh_server_pid('body-files');

/** Files of bodies there are now, those of the made-up directories left out. */
function files()
{
	global $dir, $live, $odd;
	$n = 0;
	foreach (glob($dir . DS . 'qbix-bodies-*', GLOB_ONLYDIR) as $d) {
		if ($d !== $live and $d !== $odd) $n += count(glob($d . DS . '*'));
	}
	return $n;
}
/** Until there is none, or two seconds. */
function noFiles()
{
	for ($i = 0; $i < 40 and files(); ++$i) usleep(50000);
	return files();
}
function send($port, $path, $body, $headers = array(), $chunk = 0, $method = 'POST')
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($s, 60);
	$head = "$method $path HTTP/1.1\r\nHost: t\r\nConnection: close\r\n";
	foreach ($headers as $h) $head .= "$h\r\n";
	fwrite($s, $head . ($chunk ? "Transfer-Encoding: chunked\r\n\r\n" : 'Content-Length: ' . strlen($body) . "\r\n\r\n"));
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
function bytes($n, $seed)
{
	$out = '';
	for ($i = 0; strlen($out) < 65536; ++$i) $out .= hash('sha512', "$seed $i", true);
	return substr(str_repeat($out, (int) ($n / strlen($out)) + 1), 0, $n);
}
function peak()
{
	global $server;
	return preg_match('/VmHWM:\s*(\d+)/', (string) @file_get_contents("/proc/$server/status"), $m) ? $m[1] / 1024 : null;
}

// ── E ───────────────────────────────────────────────────────────
// It listens before it has tidied up, and answers after.
send($port, '/index.php', 'x');
check('E. the directory of a server that is gone is removed', is_dir($dead), false);
check('E. the one of a process that runs is not', is_dir($live), true);
if ($start) check('E. a number used again does not keep one', is_dir($reused), false);

// ── F ─ a field of a form, unlike a file, is held by the worker: only as
// much as its memory_limit leaves room for.
file_put_contents($root . DS . 'field.php', '<?php
echo getmypid(), " ", strlen($_POST["v"] ?? ""), " ", md5($_POST["v"] ?? ""), " ", count($_FILES);');
$temp = function () { return count(glob(sys_get_temp_dir() . DS . 'qbix_upload_*')); };
$tempBefore = $temp();
$form = function ($n) {
	$v = str_repeat('0123456789abcdef', $n * 65536);
	return array("--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.bin\"\r\n\r\nxyz\r\n--B\r\nContent-Disposition: form-data; name=\"v\"\r\n\r\n$v\r\n--B--\r\n", md5($v));
};
$pids = function () use ($port) {
	$p = array();
	for ($i = 0; $i < 30; ++$i) $p[explode(' ', send($port, '/field.php', '')[1])[0]] = 1;
	ksort($p);
	return array_keys($p);
};
$workers = $pids();
foreach (array('multipart/form-data; boundary=B' => 0, 'application/x-www-form-urlencoded' => 1) as $type => $plain) {
	list($b, $sum) = $form(10);
	if ($plain) $b = 'v=' . str_repeat('0123456789abcdef', 10 * 65536);
	$r = send($port, '/field.php', $b, array("Content-Type: $type"));
	check("F. $type: a field of 10 MB arrives", array($r[0], preg_replace('/^\d+ /', '', $r[1])), array(200, 10 * $MB . " $sum " . ($plain ? 0 : 1)));
	list($b) = $form(100);
	if ($plain) $b = 'v=' . str_repeat('0123456789abcdef', 100 * 65536);
	$r = send($port, '/field.php', $b, array("Content-Type: $type"));
	check("F. $type: one of 100 MB is answered 413", $r[0], 413);
	unset($b);
}
$b = '';
for ($i = 0; $i < 400000; ++$i) $b .= "--B\r\nContent-Disposition: form-data; name=\"n$i\"\r\n\r\n\r\n";
$r = send($port, '/field.php', $b . "--B--\r\n", array('Content-Type: multipart/form-data; boundary=B'));
check('F. so is a very large number of empty ones', $r[0], 413);
unset($b);
// Those seen before are still there; the log would name any other that went.
check('F. no worker ended over it', array(array_filter($workers, function ($p) { return !posix_kill((int) $p, 0); }),
	preg_match('/died|exhausted|Fatal/', rh_log('body-files'))), array(array(), 0));
check('F. no temporary file is left', $temp(), $tempBefore);
check('F. nor one of a body', noFiles(), 0);
check('E. nor are other names, or files not named by a server',
	array(is_file($dir . DS . 'keep.txt'), is_dir($dir . DS . 'qbix-bodies-1-mine'), is_file($odd . DS . 'notes.txt')),
	array(true, true, true));

// ── A, B ────────────────────────────────────────────────────────
$before = peak();
foreach (array($MB - 1, $MB, $MB + 1, 3 * $MB + 17, 200 * $MB) as $i => $n) {
	$b = bytes($n, $n);
	$want = array(200, $n . ' ' . md5($b));
	check("A. $n bytes, with length", send($port, '/index.php', $b), $want);
	check("A. $n bytes, chunked", send($port, '/index.php', $b, array(), 500000), $want);
	check("A. $n bytes: no file is left", noFiles(), 0);
}
check('A. the body of a DELETE', send($port, '/index.php', $b = bytes(2 * $MB, 'd'), array(), 0, 'DELETE'), array(200, 2 * $MB . ' ' . md5($b)));
if ($before !== null) {
	$grew = peak() - $before;
	check('B. the server process grew by less than 16 MB over 200 MB bodies', $grew < 16, true);
	rh_note(sprintf('peak of the server process: %.0f MB before, %.0f MB more after', $before, $grew));
}

$one = bytes(150 * $MB, 'one') . "\r\n--almostB\r\n";
$two = "\r\n--Boundar\r\n" . bytes(300000, 'two') . "\r\n";
$form = "--Boundary7\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nA title\r\n"
	. "--Boundary7\r\nContent-Disposition: form-data; name=\"one\"; filename=\"dir/one.bin\"\r\nContent-Type: application/x-one\r\n\r\n$one\r\n"
	. "--Boundary7\r\nContent-Disposition: form-data; name=\"text\"\r\n\r\n" . str_repeat('long text ', 50000) . "\r\n"
	. "--Boundary7\r\nContent-Disposition: form-data; name=\"two\"; filename=\"two.bin\"\r\n\r\n$two\r\n"
	. "--Boundary7\r\nContent-Disposition: form-data; name=\"none\"; filename=\"\"\r\n\r\n\r\n"
	. "--Boundary7\r\nContent-Disposition: form-data; name=\"list[a][]\"\r\n\r\nx\r\n--Boundary7--\r\n";
foreach (array(0, 777777) as $chunk) {
	$r = send($port, '/form.php', $form, array('Content-Type: multipart/form-data; boundary=Boundary7'), $chunk);
	$how = $chunk ? 'chunked' : 'with length';
	$got = json_decode($r[1], true);
	check("A. multipart, $how: the fields", $got['post'] ?? $r, array('title' => 'A title', 'text' => md5(str_repeat('long text ', 50000)), 'list' => array('a' => array('x'))));
	check("A. multipart, $how: the files", $got['files'] ?? null, array(
		'one' => array('one.bin', strlen($one), 0, md5($one), true),
		'two' => array('two.bin', strlen($two), 0, md5($two), true),
		'none' => array('', 0, 4, '', false)));
	check("A. multipart, $how: moved", array($got['moved'] ?? null, md5_file($root . DS . 'moved.bin')), array(true, md5($one)));
	check("A. multipart, $how: php://input can be sought, the length is right",
		array($got['end'] ?? null, $got['eof'] ?? null, $got['length'] ?? null), array(substr($form, -10), true, (string) strlen($form)));
	check("A. multipart, $how: no file is left", noFiles(), 0);
}
$text = str_repeat("a b&c\x01", 300000);
$r = send($port, '/form.php', 'x=1&v=' . urlencode($text), array('Content-Type: application/x-www-form-urlencoded'));
check('A. urlencoded', json_decode($r[1], true)['post'] ?? $r, array('x' => '1', 'v' => md5($text)));
$r = send($port, '/form.php', json_encode(array('x' => 1, 'v' => $text)), array('Content-Type: application/json'));
check('A. JSON', json_decode($r[1], true)['post'] ?? $r, array('x' => 1, 'v' => md5($text)));
$r = send($port, '/index.php', 'small');
check('A. a small body after them is its own', $r, array(200, '5 ' . md5('small')));

// ── C ───────────────────────────────────────────────────────────
function begin($port, $size, $sent, $path = '/index.php')
{
	$c = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	stream_set_timeout($c, 20);
	fwrite($c, "POST $path HTTP/1.1\r\nHost: t\r\nConnection: close\r\nContent-Length: $size\r\n\r\n");
	for ($at = 0; $at < $sent; $at += $n) $n = fwrite($c, str_repeat('h', min(1048576, $sent - $at)));
	usleep(300000);
	return $c;
}
$c = begin($port, 10 * $MB, 5 * $MB);
check('C. a file while it arrives', files(), 1);
$home = array_values(array_diff(glob($dir . DS . 'qbix-bodies-*', GLOB_ONLYDIR), array($live, $odd, $dir . DS . 'qbix-bodies-1-mine')));
check('C. in a directory for the server alone', array(count($home), fileperms($home[0]) & 0777, fileperms(glob($home[0] . DS . '*')[0]) & 0777),
	array(1, posix_geteuid() ? 0700 : 0711, 0600));
fclose($c);
check('C. cut in the middle: it is gone', noFiles(), 0);
$c = begin($port, 10 * $MB, 5 * $MB);
check('C. a sender that falls silent is told', substr((string) fread($c, 100), 9, 3), '408');
check('C. and its file is gone', noFiles(), 0);
fclose($c);
$c = begin($port, 5 * $MB, 5 * $MB, '/late.php');
check('C. still there while the script runs', files(), 1);
check('C. and read by it', substr((string) stream_get_contents($c), -32), md5(str_repeat('h', 5 * $MB)));
check('C. gone after the answer', noFiles(), 0);
$r = send($port, '/die.php', bytes(5 * $MB, 'x'));
check('C. a worker that dies: 502', $r[0], 502);
check('C. and its file is gone', noFiles(), 0);

// ── D ───────────────────────────────────────────────────────────
check('D. larger than all files together may be', send($port, '/index.php', bytes(280 * $MB, 'x'))[0], 413);
$b = bytes(100 * $MB, 'x');   // made first: the two below wait two seconds at most
$held = array(begin($port, 150 * $MB, 140 * $MB), begin($port, 110 * $MB, 100 * $MB));
check('D. no room at the moment', send($port, '/index.php', $b)[0], 503);
check('D. a small one is taken', send($port, '/index.php', 'form=1')[0], 200);
foreach ($held as $c) fclose($c);
unset($c);
check('D. their files are gone', noFiles(), 0);
$b = bytes(200 * $MB, 'again');
check('D. and there is room again', send($port, '/index.php', $b), array(200, 200 * $MB . ' ' . md5($b)));
unset($b);

// ── E: a server that is killed ──────────────────────────────────
if ($server) {
	$c = begin($port, 10 * $MB, 5 * $MB);
	posix_kill($server, SIGKILL);
	usleep(500000);
	rh_server_pid('body-files');   // collected, or its number would still be taken
	check('E. a killed server leaves its file', files(), 1);
	$second = rh_start('body-files-2', array('Q' => array('webserver' => array('body' => array('dir' => $dir)))), 1);
	send($second, '/index.php', 'x');
	check('E. the next one removes it, and the directory', array(files(), is_dir($home[0])), array(0, false));
	$mine = function () use ($dir, $live, $odd) {
		return count(array_diff(glob($dir . DS . 'qbix-bodies-*', GLOB_ONLYDIR), array($live, $odd, $dir . DS . 'qbix-bodies-1-mine')));
	};
	$b = bytes(3 * $MB, 'z');
	check('E. which takes bodies too', send($second, '/index.php', $b), array(200, 3 * $MB . ' ' . md5($b)));
	check('E. in a directory of its own', $mine(), 1);
	posix_kill(rh_server_pid('body-files-2'), SIGTERM);
	for ($i = 0; $i < 100 and $mine(); ++$i) usleep(100000);
	check('E. and takes that along when it is stopped', $mine(), 0);
	fclose($c);
}

rh_finish();
