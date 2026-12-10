<?php

/**
 * More than one generation marker: Q.web.cache.generationFiles and the
 * generation sources (Q_WebServer_Cache::addGenerationSource()), and the
 * Velocity distribution's source that names a cluster's shared purge state.
 *
 * Several servers of a cluster each keep their own response cache. Each
 * server's application purges its own state file, which is the server's
 * generationFile; a purge made on another server reached that server's state
 * only, so this server kept answering with the old page (28 s on
 * exponential.earth, 2026-12-10). The application also writes every purge to
 * a state on the shared disk; with it as one more marker, a purge on any
 * server empties every server's copy.
 *
 * Asserted in-process, without a server:
 *   - the generation is the newest mtime of generationFile and generationFiles;
 *   - a missing marker counts as nothing, and a marker with no file at all
 *     leaves the generation at 0;
 *   - markers are read at most once a second;
 *   - a source's files count as markers, are asked again once a minute, and a
 *     source that throws names nothing;
 *   - the Velocity source reads the shared state from the application's
 *     contract: from the contract file, and from the application's own class
 *     when it is loaded; nothing for another application cache, a contract
 *     without sharedDir, or a switched-off one.
 *
 *   php tests/unit-cache-generation-files.php
 */

class Q_Config
{
	static $data = array();
	static function get()
	{
		$args = func_get_args();
		$default = array_pop($args);
		$node = self::$data;
		foreach ($args as $key) {
			if (!is_array($node) or !array_key_exists($key, $node)) return $default;
			$node = $node[$key];
		}
		return $node;
	}
}
class Q
{
	static function ifset($array)
	{
		$args = func_get_args();
		$default = array_pop($args);
		array_shift($args);
		foreach ($args as $key) {
			if (!is_array($array) or !isset($array[$key])) return $default;
			$array = $array[$key];
		}
		return $array;
	}
}
require __DIR__ . '/../src/Q/WebServer/Cache.php';
require __DIR__ . '/../src/Q/WebServer/Distribution/Vc/SharedPurge.php';

$pass = 0; $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}

$base = sys_get_temp_dir() . '/qbix-gen-files-' . getmypid();
@mkdir($base . '/cache', 0700, true);
@mkdir($base . '/shared', 0700, true);
@mkdir($base . '/app', 0700, true);
$own = $base . '/cache/state.ser';
$shared = $base . '/shared/state.ser';
$extra = $base . '/shared/other.marker';

$checked = new ReflectionProperty('Q_WebServer_Cache', 'generationChecked');
$checked->setAccessible(true);
$sourcesChecked = new ReflectionProperty('Q_WebServer_Cache', 'sourcesChecked');
$sourcesChecked->setAccessible(true);
function reread() { global $checked; $checked->setValue(null, -1); }

/** A contract file as the application writes it; opcache (enable_cli) must not keep the one before. */
function write_contract($file, $export)
{
	file_put_contents($file, '<?php return ' . $export . ';');
	if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
}

function start(array $cache)
{
	Q_Config::$data = array('Q' => array('web' => array('cache' => $cache + array('enabled' => true, 'dir' => ''))));
	Q_WebServer_Cache::init();
}

// ── generationFiles ─────────────────────────────────────────────────────
start(array('generationFile' => $own, 'generationFiles' => array($shared, '', 42)));
check('generationFiles is read, empty and non-string entries dropped', Q_WebServer_Cache::$generationFiles, array($shared));
check('no marker exists yet: generation 0', Q_WebServer_Cache::generation(), 0);

touch($own, 1000000100);
reread();
check('the own marker alone', Q_WebServer_Cache::generation(), 1000000100);

touch($shared, 1000000200);
check('read at most once a second: a change within the second is not seen yet', Q_WebServer_Cache::generation(), 1000000100);
reread();
check('a newer shared marker is the generation', Q_WebServer_Cache::generation(), 1000000200);

touch($own, 1000000300);
reread();
check('the newest of all markers wins', Q_WebServer_Cache::generation(), 1000000300);

start(array('generationFile' => '', 'generationFiles' => array($shared)));
check('generationFiles works without a generationFile', Q_WebServer_Cache::generation(), 1000000200);

start(array('generationFile' => '', 'generationFiles' => array()));
check('no markers at all: 0, nothing read', Q_WebServer_Cache::generation(), 0);

// ── generation sources ─────────────────────────────────────────────────
$asked = 0;
$named = array($extra);
Q_WebServer_Cache::addGenerationSource(function ($config) use (&$asked, &$named) {
	++$asked;
	return $named;
});
Q_WebServer_Cache::addGenerationSource(function ($config) { throw new RuntimeException('broken source'); });
Q_WebServer_Cache::addGenerationSource('not a callable at all');
start(array('generationFile' => $own));
touch($extra, 1000000400);
$log = ini_get('error_log');
ini_set('error_log', $base . '/error.log');
check('a source\'s file is a marker', Q_WebServer_Cache::generation(), 1000000400);
check('...the source was asked once', $asked, 1);
check('a source that throws is logged', strpos((string) @file_get_contents($base . '/error.log'), 'broken source') !== false, true);
check('the markers in force', Q_WebServer_Cache::generationMarkers(), array($own, $extra));

$named = array($shared);
reread();
Q_WebServer_Cache::generation();
check('sources are not asked again within the minute', $asked, 1);
$sourcesChecked->setValue(null, time() - Q_WebServer_Cache::SOURCES_EVERY);
reread();
check('...and are asked again after it: the new file is a marker, the old one no longer', Q_WebServer_Cache::generation(), 1000000300);
check('...asked twice in all', $asked, 2);
check('a throwing source is logged once, not on every question', substr_count((string) @file_get_contents($base . '/error.log'), 'broken source'), 1);
ini_set('error_log', $log === false ? '' : $log);

// ── the Velocity source: the application's shared purge state ──────────
$S = 'Q_WebServer_Distribution_Vc_SharedPurge';
$app = array('file' => '/x/kernel/private/classes/httpcache/ezphttpcachecontract.php', 'class' => 'ezpHttpCacheContract', 'dir' => $base . '/app');
check('no contract file: nothing', $S::markers(array(), $app), array());

write_contract($base . '/app/contract.php', var_export(array('enabled' => true, 'secret' => str_repeat('s', 40), 'sharedDir' => $base . '/shared/'), true));
check('the contract file\'s sharedDir names its state.ser', $S::markers(array(), $app), array($shared));
check('another application cache: nothing', $S::markers(array(), array('class' => 'PageCache') + $app), array());
check('no dir: nothing', $S::markers(array(), array('dir' => '') + $app), array());
check('no appCache configured: nothing', $S::markers(array(), array()), array());
Q_Config::$data = array('Q' => array('web' => array('appCache' => $app)));
check('read from Q.web.appCache when not given', $S::markers(array()), array($shared));

write_contract($base . '/app/contract.php', var_export(array('enabled' => true, 'secret' => str_repeat('s', 40), 'sharedDir' => ''), true));
check('a single server (sharedDir empty): nothing', $S::markers(array(), $app), array());
write_contract($base . '/app/contract.php', var_export(array('enabled' => false, 'sharedDir' => $base . '/shared'), true));
check('a switched-off contract: nothing', $S::markers(array(), $app), array());

// The application's class loaded (it is, in a server whose appCache loaded it): its own answer counts.
// Declared inside a block, so PHP does not hoist it above the cases before.
if (!class_exists('ezpHttpCacheContract', false)) {
	class ezpHttpCacheContract
	{
		static $shared = null;
		static function fromDir($dir) { return self::$shared === false ? null : new self(); }
		function sharedStatePath() { return self::$shared; }
	}
}
ezpHttpCacheContract::$shared = $base . '/shared/state.ser';
check('the loaded class\'s sharedStatePath() is used', $S::markers(array(), $app), array($shared));
ezpHttpCacheContract::$shared = null;
check('...null from it: nothing', $S::markers(array(), $app), array());
ezpHttpCacheContract::$shared = false;
check('...no contract from fromDir(): nothing', $S::markers(array(), $app), array());

foreach (array($own, $shared, $extra, $base . '/app/contract.php', $base . '/error.log') as $f) @unlink($f);
foreach (array('/cache', '/shared', '/app', '') as $d) @rmdir($base . $d);

echo "\n";
if ($fail === 0) { printf("  PASS - %d case(s)\n\n", $pass); exit(0); }
printf("  FAIL - %d of %d\n\n", $fail, $pass + $fail);
exit(1);
