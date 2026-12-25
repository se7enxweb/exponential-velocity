<?php

/**
 * A file the warm-up loaded and that changes afterwards is reported, once.
 *
 * The warm-up runs once in the parent and every worker inherits what it read:
 * a generated class map rewritten after start keeps its old contents in every
 * worker until a restart, and nothing said so. The application names such
 * files with Q_WebServer_WarmupStamp::watch(); the pool calls check() every
 * ten seconds and logs "warm-up stale" once per new content.
 *
 * Asserted: an unchanged file is not reported (also after a touch that keeps
 * the contents); a rewrite is reported once, not on every check; a second
 * rewrite is reported again; a file put back is no longer stale and is
 * reported again if it changes again; a removed file is reported; and the
 * pool loads the class before the warm-up and runs check() on a timer.
 *
 *   php tests/unit-warmup-stamp.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);

$pass = 0;
$fail = 0;

function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}

require dirname(__DIR__) . '/src/Q/WebServer/WarmupStamp.php';

$dir = sys_get_temp_dir() . DS . 'qws-warmup-stamp-' . getmypid();
@mkdir($dir, 0700, true);
$file = $dir . DS . 'map.php';
file_put_contents($file, '<?php return array("A" => "a.php");');
touch($file, time() - 60);

check('watch() of an existing file', Q_WebServer_WarmupStamp::watch($file, 'the class map'), true);
check('watch() of a missing file', Q_WebServer_WarmupStamp::watch($dir . DS . 'missing.php'), false);
$watched = Q_WebServer_WarmupStamp::watched();
check('the label is kept', $watched[$file]['label'], 'the class map');
check('a missing file is labelled by its name', $watched[$dir . DS . 'missing.php']['label'], 'missing.php');
check('nothing is stale right after the warm-up', Q_WebServer_WarmupStamp::stale(), array());

touch($file, time() - 30);
check('a touch that keeps the contents is not stale', Q_WebServer_WarmupStamp::stale(), array());

file_put_contents($file, '<?php return array("A" => "override/a.php");');
touch($file, time() - 20);
ob_start();
$first = Q_WebServer_WarmupStamp::check();
$second = Q_WebServer_WarmupStamp::check();
ob_end_clean();
check('a rewrite is reported', array_keys($first), array($file));
check('with the label', $first[$file]['label'], 'the class map');
check('only once', $second, array());

file_put_contents($file, '<?php return array("A" => "override2/a.php");');
touch($file, time() - 10);
check('a second rewrite is reported again', array_keys(Q_WebServer_WarmupStamp::check()), array($file));

file_put_contents($file, '<?php return array("A" => "a.php");');
touch($file, time() - 5);
check('a file put back is not stale', Q_WebServer_WarmupStamp::check(), array());
file_put_contents($file, '<?php return array("A" => "override2/a.php");');
touch($file, time() - 2);
check('and is reported again when it changes again', array_keys(Q_WebServer_WarmupStamp::check()), array($file));

unlink($file);
$gone = Q_WebServer_WarmupStamp::check();
check('a removed file is reported', isset($gone[$file]) ? $gone[$file]['now'] : 'not reported', null);
Q_WebServer_WarmupStamp::reset();
check('reset() forgets every file', Q_WebServer_WarmupStamp::watched(), array());
@rmdir($dir);

$pool = file_get_contents(dirname(__DIR__) . '/src/Q/WebServer/Pool.php');
check('the pool loads WarmupStamp before the warm-up runs',
	strpos($pool, "require_once __DIR__ . '/WarmupStamp.php'") !== false
	and strpos($pool, "require_once __DIR__ . '/WarmupStamp.php'") < strpos($pool, '$__run($warmup);'), true);
check('the pool runs check() on a timer', (bool) preg_match('/Q_Evented::repeat\(10\.0, function \(\) \{\s*if \(class_exists\(\'Q_WebServer_WarmupStamp\', false\)\) \{\s*Q_WebServer_WarmupStamp::check\(\);/', $pool), true);

printf("%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
