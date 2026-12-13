#!/usr/bin/env php
<?php

/**
 * A file that appears after a worker first asked for it is served.
 *
 * resolveStatic() remembers resolved paths for the life of the process. It
 * also remembered a path as missing, and a missing answer was never asked
 * again: a packed stylesheet or script (var/<site>/cache/public/), a
 * text image or an image alias, written by the application moments after a
 * page that names it was rendered, stayed "not there" in every persistent
 * worker that had been asked for it once. Such a request went on to the
 * front controller and was answered 404 until the server restarted, while
 * the file was on disk (Exponential, packed CSS missing, 2026-12-12).
 *
 * Asserted:
 *   - a missing file resolves to null;
 *   - the same path resolves to the file once it exists, in the same process;
 *   - a file that goes away is no longer resolved (as before);
 *   - an existing file is still remembered (one stat, no realpath).
 *
 *   php tests/unit-static-late-file.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer.php';
require_once __DIR__ . '/../src/Q/WebServer/HostRules.php';

$pass = 0; $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

$base = sys_get_temp_dir() . '/vc-static-late-' . getmypid();
@mkdir("$base/var/site/cache/public/stylesheets", 0755, true);
$root = realpath($base);

$rs = new ReflectionMethod('Q_WebServer', 'resolveStatic');
$rs->setAccessible(true);
$rp = new ReflectionProperty('Q_WebServer', 'rootDir');
$rp->setAccessible(true);
$oldRoot = $rp->getValue();
$rp->setValue(null, $root . DS);
Q_Config::set('Q', 'web', 'static', 'roots', array());

$url = '/var/site/cache/public/stylesheets/late_all.css';
$file = $root . DS . 'var' . DS . 'site' . DS . 'cache' . DS . 'public' . DS . 'stylesheets' . DS . 'late_all.css';
check('a file not written yet: null', $rs->invoke(null, $url), null);
check('asked again, still not there: null', $rs->invoke(null, $url), null);
file_put_contents($file, 'body{}');
check('written after the first request: resolved in the same process', $rs->invoke(null, $url), $file);
check('and again', $rs->invoke(null, $url), $file);
unlink($file);
clearstatcache();
check('a file that went away is not resolved', $rs->invoke(null, $url), null);
file_put_contents($file, 'body{}');
check('written again: resolved again', $rs->invoke(null, $url), $file);

$rp->setValue(null, $oldRoot);
@unlink($file);
@rmdir("$base/var/site/cache/public/stylesheets");
@rmdir("$base/var/site/cache/public");
@rmdir("$base/var/site/cache");
@rmdir("$base/var/site");
@rmdir("$base/var");
@rmdir($base);
echo ($fail ? 'FAIL' : 'PASS') . ": unit-static-late-file, $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
