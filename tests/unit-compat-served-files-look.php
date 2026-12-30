<?php
/**
 * How a persistent worker looks again at the PHP files it has served, when
 * the opcode cache does not check timestamps on every include.
 *
 * It has to look at all of them before each request: the cache answers an
 * include without opening the file, so nothing else would notice that another
 * process changed it. That look used to be made twice per request, as one
 * ended and as the next started, and with open_basedir set -- where PHP does
 * not let curl read files -- it swapped the file wrapper out and in again for
 * every single file, each swap leaving a resource behind for the life of the
 * worker. With some 300 files that was the larger part of a small request.
 *
 * Asserted, with and without open_basedir:
 *   - a file another process changed or removed is noticed by the next
 *     request, however soon it starts;
 *   - so is one changed after the last answer, while the worker waited;
 *   - the look is made as a request starts, not a second time as it ends;
 *   - a process that never says a request starts still looks at the end;
 *   - looking at many files leaves at most one resource behind per request.
 *
 *   php tests/unit-compat-served-files-look.php
 */
$src = dirname(__DIR__) . '/src';
if (getenv('QBIX_LOOK_CHILD') === false) {
	$worst = 0;
	$dir = sys_get_temp_dir() . '/qbix-look-' . getmypid();
	mkdir($dir, 0700, true);
	$dir = realpath($dir);
	foreach (array('without open_basedir' => '', 'with open_basedir' => dirname(__DIR__) . PATH_SEPARATOR . $dir) as $label => $base) {
		$out = array();
		exec('QBIX_LOOK_CHILD=' . escapeshellarg($dir) . ' ' . escapeshellarg(PHP_BINARY)
			. ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.revalidate_freq=600'
			. ($base === '' ? '' : ' -d ' . escapeshellarg('open_basedir=' . $base))
			. ' ' . escapeshellarg(__FILE__) . ' 2>&1', $out, $code);
		echo "  [$label]\n", implode("\n", $out), "\n";
		$worst = max($worst, $code);
	}
	@rmdir($dir);
	exit($worst);
}

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require $src . '/Q/WebServer/Compat.php';
$en = new ReflectionProperty('Q_WebServer_Compat', 'enabled');
if (PHP_VERSION_ID < 80100) $en->setAccessible(true);
$en->setValue(null, true);

$pass = $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}
if (!function_exists('opcache_get_status') or !($s = @opcache_get_status(false)) or empty($s['opcache_enabled'])) {
	echo "  skip  the opcode cache is not available\n";
	exit(0);
}

$dir = getenv('QBIX_LOOK_CHILD');
$W = 'Q_WebServer_CompatFileWrapper';
$other = function ($file, $code, $age) {
	stream_wrapper_restore('file');
	if ($code === null) unlink($file);
	else { file_put_contents($file, $code); touch($file, time() - $age); }
	stream_wrapper_unregister('file');
	stream_wrapper_register('file', 'Q_WebServer_CompatFileWrapper');
	clearstatcache();
};
$left = function () {
	$n = 0;
	foreach (get_resources() as $r) if (get_resource_type($r) === 'stream factory') ++$n;
	return $n;
};
// Whether the wrapper counts as in place is its own business: set as
// Compat::init() leaves it.
stream_wrapper_unregister('file');
stream_wrapper_register('file', $W);
$in = new ReflectionProperty($W, 'installed');
if (PHP_VERSION_ID < 80100) $in->setAccessible(true);
$in->setValue(null, true);

$files = array();
for ($i = 0; $i < 60; ++$i) {
	$files[$i] = $dir . DS . 'f' . $i . '.php';
	$other($files[$i], '<?php return ' . $i . ';', 500);
}
$serve = function () use ($files) {
	$sum = 0;
	foreach ($files as $f) $sum += include $f;
	return $sum;
};
$sum = 60 * 59 / 2;

// A process that has only ends: they look.
check('the files run', $serve(), $sum);
check('...and the opcode cache holds them', opcache_is_script_cached($files[0]), true);
$other($files[0], '<?php return 100;', 400);
$W::endRequest();
check('without a start, the end of a request looks', $serve(), $sum + 100);

// A worker: every request starts and ends.
$W::startRequest();
check('a request runs them', $serve(), $sum + 100);
$other($files[1], '<?php return 201;', 300);
$W::endRequest();
check('the end of a request leaves the look to the next start',
	opcache_is_script_cached($files[1]), true);
$W::startRequest();
check('...which notices the change', $serve(), $sum + 300);
$W::endRequest();

$other($files[2], '<?php return 302;', 200);
$W::startRequest();
check('a file changed while the worker waited is noticed', $serve(), $sum + 600);
$W::endRequest();

$before = $left();
for ($r = 0; $r < 10; ++$r) {
	$W::startRequest();
	$serve();
	$W::endRequest();
}
$grown = $left() - $before;
check("ten requests over 60 files leave at most one resource each (left $grown)", $grown <= 10, true);

$other($files[3], null, 0);
$W::startRequest();
check('a removed file is not run any more', @include $files[3], false);
$other($files[3], '<?php return 3;', 100);
$W::endRequest();
$W::startRequest();
check('...and runs again once it is back', $serve(), $sum + 600);

stream_wrapper_restore('file');
$in->setValue(null, false);
foreach ($files as $f) @unlink($f);

if ($fail) {
	printf("  FAIL - %d of %d case(s)\n", $fail, $pass + $fail);
	exit(1);
}
printf("  PASS - %d case(s)\n", $pass);
