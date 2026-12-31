<?php

/**
 * Processes the server forks beside its event loop: they end, and there are
 * only so many of them.
 *
 * A child whose exit() did not end it went back into the event loop and lived
 * on as a second server, which ran the same scheduled task and forked again:
 * twice as many processes with every run. And a request got a process however
 * many there were already.
 *
 *   php tests/unit-forked-processes.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
$src = dirname(__DIR__) . '/src';

// ── One place for every fork ──
// These become something else (a worker, the zygote, a server, the timekeeper
// that ends one) and run that in Fork::only(), or end by themselves.
$may = array('Q/WebServer/Fork.php', 'Q/WebServer/Pool.php', 'Q/WebServer/Instances.php', 'Q/WebServer/Watchdog.php',
	'Q/WebServer.php timekeeper');
$forks = $exits = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
	if ($f->getExtension() !== 'php') continue;
	$name = str_replace(DIRECTORY_SEPARATOR, '/', substr($f, strlen($src) + 1));
	$tokens = array_values(array_filter(token_get_all(file_get_contents($f)), function ($t) {
		return !is_array($t) or !in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
	}));
	foreach ($tokens as $i => $t) {
		if (!is_array($t)) continue;
		if ($t[0] === T_EXIT) $exits[$name] = ($exits[$name] ?? 0) + 1;
		if (ltrim($t[1], '\\') === 'pcntl_fork' or ($t[1] === 'fork' and ($tokens[$i - 1][0] ?? 0) === T_DOUBLE_COLON
			and ($tokens[$i - 2][1] ?? '') === 'Q_WebServer_Fork')) $forks[$name][] = $t[2];
	}
}
foreach ($may as $m) if (strpos($m, ' ') === false) unset($forks[$m]);
check('one fork in WebServer.php, the timekeeper\'s', count($forks['Q/WebServer.php'] ?? array()), 1);
unset($forks['Q/WebServer.php']);
check('everything else is forked by Q_WebServer_Fork::start()', $forks, array());

// Every exit in the server's own files ends the process. A new one has to be
// looked at: one that is meant to end a request must say so.
ksort($exits);
check('the exits in the server\'s own files', $exits, array(
	'Q/WebServer.php' => 12,                       // a refused start, a stop, endAtHead() in the process forked for a page
	'Q/WebServer/About.php' => 1,                  // --version
	'Q/WebServer/Compat.php' => 1,                 // PHP's own, behind the hook
	'Q/WebServer/Distribution/Vc/expinfo.php' => 1,// a program
	'Q/WebServer/Fork.php' => 2,
	'Q/WebServer/Instances.php' => 1,
	'Q/WebServer/Pool.php' => 5,                   // a worker told to end
	'Q/WebServer/RunAs.php' => 1,                  // refuses to run as root
	'Q/WebServer/Watchdog.php' => 5));

// ── What ends such a process ──
define('Q_TEST', 1);
require_once "$src/Q.php";
require_once "$src/Q/WebServer/Fork.php";
require_once "$src/Q/WebServer/Compat.php";
$ends = function ($work, $quiet = false) {
	$pid = pcntl_fork();
	if ($pid === 0) {
		fclose(STDERR); // saying what went wrong fails too
		try { Q_WebServer_Fork::only($work, 'test', $quiet); } catch (\Throwable $e) {}
		// Back where it came from: what must not happen.
		file_put_contents($GLOBALS['back'], '1');
		posix_kill(getmypid(), SIGKILL);
	}
	pcntl_waitpid($pid, $status);
	return array(Q_WebServer_Fork::endedWell($status), file_exists($GLOBALS['back']));
};
$back = sys_get_temp_dir() . '/qbix-forked-back-' . getmypid();
check('done: ends', $ends(function () {}), array(true, false));
check('done, quietly: ends', $ends(function () {}, true), array(true, false));
check('an exit() that throws: ends', $ends(function () { Q_WebServer_Compat::_exit(0); }), array(true, false));
check('an exception: ends, and not well', $ends(function () { throw new Exception('x'); }), array(false, false));
check('an exception, quietly', $ends(function () { throw new Error('x'); }, true), array(false, false));
require_once "$src/Q/WebServer.php";
$noted = function ($signal) {
	$pid = pcntl_fork();
	if ($pid === 0) { pcntl_signal($signal, SIG_DFL); posix_kill(getmypid(), $signal); sleep(5); }
	pcntl_waitpid($pid, $status);
	Q_WebServer::noteReaped($pid, $status);
	return Q_WebServer::reapedExit($pid);
};
check('the exit code of a process that ended well, and of one that was killed', array($noted(SIGUSR2), $noted(SIGTERM)), array(0, 143));
check('a status', $ends(function () { return 3; }), array(false, false));

list($base, $root) = rh_setup('forked-processes');
$code = "<?php\nfunction f() { if (a()) exit(0); header('X: y'); die; }\n";
check('exit is replaced in the application\'s files', substr_count(Q_WebServer_Compat::transformSource($code), '_exit('), 2);
$own = Q_WebServer_Compat::transformSource($code, '', true);
check('...and not in the server\'s own, where the rest still is',
	array(strpos($own, '_exit'), strpos($own, 'exit(0)') !== false, strpos($own, '_header(') !== false), array(false, true, true));
check('which files are the server\'s', array(Q_WebServer_Compat::isOwnFile("$src/Q/Scheduler.php"),
	Q_WebServer_Compat::isOwnFile("$root/index.php"), Q_WebServer_Compat::isOwnFile(dirname($src) . '/index.php')), array(true, false, false));

// ── A server ──
/** The processes under $pid, itself included. */
function family($pid)
{
	$n = 1;
	foreach (rh_children($pid) as $c => $state) if ($state !== 'Z') $n += family($c);
	return $n;
}
$put = function ($file, $code) use ($base) {
	@mkdir(dirname("$base/handlers/$file"), 0777, true);
	file_put_contents("$base/handlers/$file", '<?php ' . $code);
};
$put('aside/task.php', "function aside_task(\$p) { file_put_contents('$base/task', 't', FILE_APPEND); }");
$put('aside/bad.php', "function aside_bad(\$p) { file_put_contents('$base/bad', 't', FILE_APPEND); throw new Exception('bad'); }");
$put('aside/leaves.php', "function aside_leaves(\$p) { file_put_contents('$base/leaves', 't', FILE_APPEND); exit; }");
$tasks = array();
foreach (array('task', 'bad', 'leaves') as $t) $tasks[$t] = array('handler' => "aside/$t", 'every' => 1);
$programs = array('from its files' => 'qbixserver.php');
if (is_file(dirname(__DIR__) . '/sbin/qbixserver.phar')) $programs['from the archive'] = 'qbixserver.phar';
foreach ($programs as $how => $rh_program) {
	foreach (array_keys($tasks) as $t) @unlink("$base/$t");
	rh_start('tasks-' . $rh_program, array('Q' => array('scheduler' => $tasks)), 2);
	$pid = rh_server_pid('tasks-' . $rh_program);
	$most = 0;
	$until = microtime(true) + 10;
	// Three workers' worth of processes, the zygote, and three tasks at a time. Doubling passes that in seconds.
	while (microtime(true) < $until and $most <= 12) {
		usleep(250000);
		$most = max($most, family($pid));
	}
	check("$how: no more processes after ten seconds of tasks", $most <= 12 ? 'few' : $most, 'few');
	clearstatcache();
	foreach (array_keys($tasks) as $t) {
		$n = (int) @filesize("$base/$t");
		check("$how: the task '$t' ran about once a second", ($n >= 5 and $n <= 12) ? 'yes' : $n, 'yes');
	}
	rh_stop($GLOBALS['rh']['servers']['tasks-' . $rh_program]);
}
unset($rh_program);

// ── How many at once ──
// A handler's page has a process of its own, also beside a pool.
$put('aside/page/get.php', 'function aside_page_get($p) { usleep((int) ($_GET["ms"] ?? 0) * 1000);
	echo empty($_GET["big"]) ? "page" : str_repeat("0123456789", 300000); }');
$start = function ($name, $settings) {
	$port = rh_start($name, array('Q' => array('webserver' => $settings + array('fallback' => array('handler' => 'aside/page')))), 1);
	rh_get($port, '/none');
	// What is there with nothing to do: the same number for a second.
	$pid = rh_server_pid($name);
	for ($same = 0, $n = -1, $until = microtime(true) + 30; $same < 10 and microtime(true) < $until; usleep(100000)) {
		$was = $n;
		$same = ($n = family($pid)) === $was ? $same + 1 : 0;
	}
	$GLOBALS['before'] = $n;
	return $port;
};
$ask = function ($n, $path) { return array_fill(0, $n, array('path' => $path)); };
$count = function ($rs) { $c = array_count_values(array_column($rs, 'status')); ksort($c); return $c; };
$most = 0;
$watch = function ($name) use (&$most) {
	$most = 0;
	$pid = rh_server_pid($name);
	return function () use ($pid, &$most) {
		static $next = 0;
		if (microtime(true) < $next) return;
		$next = microtime(true) + 0.05;
		$most = max($most, family($pid) - $GLOBALS['before']);
	};
};
$port = $start('burst', array());
$rs = rh_many($port, $ask(80, '/none?ms=50'), 80, 30);
check('80 requests at once, as the server is set up: all answered', $count($rs), array(200 => 80));

$port = $start('few', array('maxProcesses' => 3, 'waitTimeout' => 20));
$rs = rh_many($port, $ask(30, '/none?ms=100'), 30, 20, $watch('few'));
check('30 at once for 3 processes: all answered', $count($rs), array(200 => 30));
check('...by three, and those that wait hold none', $most <= 3 ? 'three' : $most, 'three');
$port = $start('soon', array('maxProcesses' => 3, 'waitTimeout' => 1.5));
$rs = rh_many($port, $ask(9, '/none?ms=1000'), 9, 20);
$c = $count($rs);
check('those that would wait too long get a 503', array(array_keys($c), $c[200] >= 3, $c[503] >= 1), array(array(200, 503), true, true));
$late = array_values(array_filter($rs, function ($r) { return $r['status'] === 503; }))[0] ?? null;
check('...which says when to come back, and is whole', array(isset($late['headers']['retry-after']), $late['complete'] ?? null), array(true, true));

$port = $start('line', array('maxProcesses' => 1, 'maxWaiting' => 2));
$t = microtime(true);
$c = $count(rh_many($port, $ask(6, '/none?ms=1000'), 6, 20));
check('no more wait than maxWaiting', array($c, microtime(true) - $t < 5), array(array(200 => 3, 503 => 3), true));

// Who leaves while waiting: no process for them, and the next one at once.
$put('aside/page/get.php', 'function aside_page_get($p) { file_put_contents("' . $base . '/ran", $_GET["who"] ?? "-", FILE_APPEND);
	usleep((int) ($_GET["ms"] ?? 0) * 1000); echo empty($_GET["big"]) ? "page" : str_repeat("0123456789", 300000); }');
$port = $start('left', array('maxProcesses' => 1));
@unlink("$base/ran");
$in = array();
foreach (array('a' => 2000, 'b' => 3000, 'c' => 3000, 'd' => 3000, 'e' => 0) as $who => $ms) {
	$in[$who] = stream_socket_client("tcp://127.0.0.1:$port");
	fwrite($in[$who], "GET /none?who=$who&ms=$ms HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
	usleep(50000);
}
$t = microtime(true);
foreach (array('b', 'c', 'd') as $who) fclose($in[$who]);
stream_set_timeout($in['e'], 10);
$last = (string) stream_get_contents($in['e']);
check('three leave the line: the one behind them is next', array(substr($last, -4), microtime(true) - $t < 3.5), array('page', true));
check('...and no process ran for the three', file_get_contents("$base/ran"), 'ae');

$port = $start('none', array('maxProcesses' => 0, 'maxWaiting' => 0));
check('maxProcesses 0: no limit', $count(rh_many($port, $ask(70, '/none?ms=300'), 70, 20)), array(200 => 70));

// Who reads slowly holds no process, and is still counted as a connection.
$port = $start('slow', array('maxProcesses' => 2, 'maxConnections' => 6));
$slow = array();
for ($i = 0; $i < 5; ++$i) {
	$s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
	socket_set_option($s, SOL_SOCKET, SO_RCVBUF, 4096);
	socket_connect($s, '127.0.0.1', $port);
	socket_write($s, "GET /none?big=1 HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
	$slow[] = $s;
	usleep(150000);
}
// They read nothing yet, however long the five pages take to be made.
for ($until = microtime(true) + 30; ($left = family(rh_server_pid('slow')) - $before) > 0 and microtime(true) < $until;) usleep(100000);
check('five slow readers of a page: no process left', $left, 0);
check('...and another visitor is served', rh_get($port, '/none')['body'], 'page');
$sixth = stream_socket_client("tcp://127.0.0.1:$port");
usleep(200000);
check('a connection counts until its answer has left', rh_get($port, '/none')['status'], 503);
fclose($sixth);
$whole = 0;
foreach ($slow as $s) {
	$got = '';
	while (($x = @socket_read($s, 65536)) !== false and $x !== '') $got .= $x;
	if (substr($got, strpos($got, "\r\n\r\n") + 4) === str_repeat('0123456789', 300000)) ++$whole;
	socket_close($s);
}
check('...and each gets the whole page', $whole, 5);
check('then there is room again', rh_get($port, '/none')['status'], 200);

rh_finish();
