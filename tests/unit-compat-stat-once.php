<?php
/**
 * A path's stat in a worker, where open_basedir keeps curl from reading files
 * (see Q_WebServer_CompatFileWrapper::curlHandle()).
 *
 * The stat itself says there whether the path exists, instead of glob() and
 * realpath() asking first: with open_basedir PHP remembers no resolved path,
 * and walks every folder of it again for each of these questions.
 *
 * Asserted, with and without open_basedir, in a process that remembers and in
 * one that does not:
 *   - stat(), filemtime(), is_file() and the like answer as they do without
 *     the wrapper: files, folders, links, links to nothing, names with
 *     pattern characters, paths that are not there, paths outside;
 *   - existsAndIsDir() answers the same whether it is asked before the stat
 *     or after it;
 *   - what is remembered is forgotten with dropStats();
 *   - a path that is not there costs no exchange of the wrapper (each one
 *     leaves a resource behind until the process ends), one that is there
 *     costs one, however often it is asked for.
 *
 *   php tests/unit-compat-stat-once.php
 */
if (getenv('QBIX_STAT_CHILD') === false) {
	$worst = 0;
	$dir = sys_get_temp_dir() . '/qbix-stat-' . getmypid();
	mkdir($dir, 0700, true);
	$dir = realpath($dir);
	file_put_contents($dir . '-outside', 'outside');
	foreach (array('without open_basedir' => '', 'with open_basedir' => dirname(__DIR__) . PATH_SEPARATOR . $dir . '/') as $label => $base) {
		$out = array();
		putenv('QBIX_STAT_CHILD=' . $dir);
		exec(escapeshellarg(PHP_BINARY) . ($base === '' ? '' : ' -d ' . escapeshellarg('open_basedir=' . $base))
			. ' ' . escapeshellarg(__FILE__) . ' 2>&1', $out, $code);
		echo "  [$label]\n", implode("\n", $out), "\n";
		$worst = max($worst, $code);
	}
	@unlink($dir . '-outside');
	@rmdir($dir);
	exit($worst);
}

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require dirname(__DIR__) . '/src/Q/WebServer/Compat.php';

$pass = $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}

$W = 'Q_WebServer_CompatFileWrapper';
$dir = getenv('QBIX_STAT_CHILD');
$windows = DIRECTORY_SEPARATOR === '\\';
file_put_contents("$dir/file.php", '<?php return 1;');
touch("$dir/file.php", time() - 500);
file_put_contents("$dir/a[b]c.txt", 'brackets');
if (!$windows) file_put_contents("$dir/what?*.txt", 'pattern');
mkdir("$dir/folder");
$paths = array('a file' => "$dir/file.php", 'a folder' => "$dir/folder", 'a folder with a slash' => "$dir/folder/",
	'a file with a slash' => "$dir/file.php/", 'brackets in the name' => "$dir/a[b]c.txt",
	'nothing' => "$dir/none.php", 'nothing in a missing folder' => "$dir/no/ne.php", 'a pattern that would match' => "$dir/fil?.php",
	'by way of a folder' => "$dir/folder/../file.php", 'outside' => "$dir-outside");
if (!$windows) {
	$paths['pattern characters in the name'] = "$dir/what?*.txt";
	foreach (array('to a file' => "$dir/file.php", 'to a folder' => "$dir/folder", 'to nothing' => "$dir/gone", 'to the outside' => "$dir-outside") as $k => $to) {
		$paths["a link $k"] = $l = "$dir/link-" . strtr($k, ' ', '-');
		exec('ln -s ' . escapeshellarg($to) . ' ' . escapeshellarg($l));   // symlink() refuses the last one
	}
}
$look = function ($p) {
	clearstatcache();
	$s = @stat($p);
	return array($s ? array($s['mode'], $s['size'], $s['mtime'], $s['ino']) : false,
		@filemtime($p), @filesize($p), @is_file($p), @is_dir($p), @file_exists($p), @is_readable($p));
};
$want = $there = array();
foreach ($paths as $k => $p) {
	$want[$k] = $look($p);
	$there[$k] = $want[$k][0] === false ? null : $want[$k][4];
}
$resource = function () { $h = fopen('php://memory', 'r'); $id = (int) $h; fclose($h); return $id; };

stream_wrapper_unregister('file');
stream_wrapper_register('file', $W);
$W::$installed = true;
$got = array();
foreach (array('a process that remembers nothing' => false, 'a worker' => true) as $who => $on) {
	$W::rememberExistence($on);
	foreach ($paths as $k => $p) {
		$W::dropStats();
		$first = $look($p);
		$after = $W::existsAndIsDir($p);
		$W::dropStats();
		$before = $W::existsAndIsDir($p);
		$got["$who: $k"] = array(array($first, $want[$k]), array($after, $there[$k]), array($before, $there[$k]), array($look($p), $want[$k]));
	}
}
// In the worker: what is remembered, and what an answer costs.
$new = "$dir/new.php";
$W::dropStats();
$remembered = array($W::realStat($new), $W::existsAndIsDir($new));
exec(($windows ? 'type nul > ' : 'touch ') . escapeshellarg($new));
$remembered[] = $W::realStat($new);
$W::dropStats();
$remembered[] = is_array($W::realStat($new));
$remembered[] = $W::existsAndIsDir($new);
$cost = array();
foreach (array('nothing' => "$dir/none.php", 'a file' => "$dir/file.php") as $k => $p) {
	$W::dropStats();
	$n = -$resource() - 1;   // the look at the number is one itself
	for ($i = 0; $i < 20; ++$i) { $W::realStat($p); $W::existsAndIsDir($p); }
	$cost[$k] = $n + $resource();
}
stream_wrapper_restore('file');
$W::$installed = false;

foreach ($got as $k => $r) {
	check("$k: as without the wrapper", $r[0][0], $r[0][1]);
	check("$k: existsAndIsDir() after it", $r[1][0], $r[1][1]);
	check("$k: existsAndIsDir() before it", $r[2][0], $r[2][1]);
	check("$k: the stat after existsAndIsDir()", $r[3][0], $r[3][1]);
}
check('a file made by another process: missing until forgotten', $remembered, array(false, null, false, true, false));
check('exchanges of the wrapper for 20 looks at nothing', $cost['nothing'], 0);
check('one exchange for 20 looks at a file', $cost['a file'] > 0 and $cost['a file'] < 5, true);

foreach (array_merge(glob("$dir/link-*"), array("$dir/file.php", "$dir/a[b]c.txt", "$dir/what?*.txt", $new)) as $f) @unlink($f);
exec($windows ? 'cd .' : 'find ' . escapeshellarg($dir) . ' -mindepth 1 -maxdepth 1 -type l -delete');
@rmdir("$dir/folder");
if ($fail) {
	printf("  FAIL - %d of %d case(s)\n", $fail, $pass + $fail);
	exit(1);
}
printf("  PASS - %d case(s)\n", $pass);
