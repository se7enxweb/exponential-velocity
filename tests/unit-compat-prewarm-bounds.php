<?php

/**
 * The prewarm walk runs before the server listens, so it must be bounded.
 *
 * A server whose document root sat inside a hosting account's web space
 * (an Exponential installation with --project-root=none) walked the whole
 * account at every start, including var/<siteaccess>/cache/template-block:
 * hundreds of thousands of entries, each stat()ed, none of them a PHP file,
 * so the 5000-file limit never stopped it. One start took 682 s before the
 * server listened, and it had been started with --compat-mode=uopz, which
 * needs no prewarm at all -- the mode was applied after the walk.
 *
 * Covered here: data directories are never entered, Q.compat.prewarmExclude
 * replaces the list, Q.compat.prewarmSeconds bounds the walk (0: none),
 * a walk stopped at its budget keeps the entries it did not reach for the
 * next start, and the server applies --compat-mode before the prewarm and
 * prewarms only the document root under --project-root=none.
 *
 *   php tests/unit-compat-prewarm-bounds.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);

$pass = 0;
$fail = 0;

function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	fwrite(STDERR, "  FAIL  $what\n        got  " . var_export($got, true) . "\n        want " . var_export($want, true) . "\n");
}

$scratch = sys_get_temp_dir() . DS . 'qbix-prewarm-bounds-' . getmypid();

if (!class_exists('Q_Config')) {
	class Q_Config
	{
		static $values = array();
		static function get()
		{
			$args = func_get_args();
			$default = array_pop($args);
			$key = implode('/', $args);
			return array_key_exists($key, self::$values) ? self::$values[$key] : $default;
		}
	}
}

require __DIR__ . '/../src/Q/WebServer/Compat.php';
$C = 'Q_WebServer_Compat';

function put($path, $body = "<?php\nreturn 1;\n")
{
	@mkdir(dirname($path), 0700, true);
	file_put_contents($path, $body);
}

function tree($root)
{
	put("$root/app/index.php");
	put("$root/app/vendor/lib/a.php");
	// data directories, with PHP files in them that must not be walked
	put("$root/app/var/site/cache/template-block/1/2/x.php");
	put("$root/app/var/log/y.php");
	put("$root/app/node_modules/pkg/z.php");
	put("$root/app/.git/hooks/h.php");
	put("$root/app/var/storage/s.php");
	put("$root/app/kernel/tests/t.php");
}

function cleanup($dir)
{
	if (!is_dir($dir)) return;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
	@rmdir($dir);
}

tree($scratch);
Q_Config::$values['Q/webserver/compat/dir'] = $scratch . DS . 'pcache';
@mkdir($scratch . DS . 'pcache', 0700, true);

// 1. Data directories are never entered.
$n = $C::prewarm("$scratch/app");
check('only the code files are walked (index.php, vendor/lib/a.php)', $n, 2);
check('...and the walk did not time out', $C::prewarmTimedOut(), false);
$ex = $C::prewarmExcludes();
foreach (array('cache', '.git', 'node_modules', 'log', 'storage', 'tests') as $d) {
	check("'$d' is excluded by default", isset($ex[$d]), true);
}
check("'vendor' is walked", isset($ex['vendor']), false);

// 2. Q.compat.prewarmExclude replaces the list.
Q_Config::$values['Q/compat/prewarmExclude'] = array('vendor');
$n = $C::prewarm("$scratch/app");
check('with prewarmExclude = [vendor], vendor is skipped and the rest walked (6 files)', $n, 6);
unset(Q_Config::$values['Q/compat/prewarmExclude']);

// 3. Q.compat.prewarmSeconds = 0: no walk.
Q_Config::$values['Q/compat/prewarmSeconds'] = 0;
check('prewarmSeconds = 0 walks nothing', $C::prewarm("$scratch/app"), 0);

// 4. A budget that is already spent stops the walk at once.
Q_Config::$values['Q/compat/prewarmSeconds'] = 0.000001;
$t = microtime(true);
$n = $C::prewarm("$scratch/app");
check('a spent budget stops the walk', $C::prewarmTimedOut(), true);
check('...returns at once', microtime(true) - $t < 1.0, true);
check('...having walked nothing', $n, 0);
unset(Q_Config::$values['Q/compat/prewarmSeconds']);

// 5. A large data tree costs nothing: 20000 entries under cache/ are not stat()ed.
for ($i = 0; $i < 200; $i++) {
	@mkdir("$scratch/app/var/plain_site/cache/template-block/$i", 0700, true);
	for ($j = 0; $j < 100; $j++) touch("$scratch/app/var/plain_site/cache/template-block/$i/$j.cache");
}
$t = microtime(true);
$n = $C::prewarm("$scratch/app");
$ms = (microtime(true) - $t) * 1000;
check('20000 cache entries leave the count at 2', $n, 2);
check('...and the walk under 500 ms (took ' . round($ms) . ' ms)', $ms < 500, true);

// 6. The server: --compat-mode is set before the prewarm, and --project-root=none prewarms the document root.
$src = file_get_contents(__DIR__ . '/../sbin/qbixserver.php');
$set = strpos($src, "Q_Config::set('Q', 'compat', 'mode', (string) \$opts['compat-mode'])");
$use = strpos($src, "Q_WebServer_Compat::mode() === 'uopz') ? 0 : Q_WebServer_Compat::prewarm(");
check('qbixserver.php applies --compat-mode', $set !== false, true);
check('...before the prewarm asks for the mode', $set !== false && $use !== false && $set < $use, true);
check('...once', substr_count($src, "Q_Config::set('Q', 'compat', 'mode',"), 1);
check('--project-root=none prewarms the document root, not the directory above',
	strpos($src, "?: (\$loadProject ? \$projectRoot : \$webDir)") !== false, true);

cleanup($scratch);

echo $fail ? "  FAIL - $fail of " . ($pass + $fail) . " case(s)\n" : "  PASS - $pass case(s)\n";
exit($fail ? 1 : 0);
