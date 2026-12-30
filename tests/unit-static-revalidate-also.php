<?php

/**
 * Several settings files can each name files that must always be asked for again.
 *
 * Q.web.static.revalidate is one list. Two files that each hold such a list are
 * merged by position, so the second replaces entries of the first; a service
 * worker can drop off the list that way, and is then kept for as long as any
 * other static file. Q.web.static.revalidateAlso has the patterns as keys, and
 * keys add up.
 *
 *   php tests/unit-static-revalidate-also.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';

$pass = 0;
$fail = 0;

function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		json_encode($got), json_encode($want));
}

// The two methods as they are in the source, in a new class for every case:
// both remember their answer for the life of the process.
$src = file_get_contents(__DIR__ . '/../src/Q/WebServer.php');
$code = '';
foreach (array('staticCacheControl', 'revalidateAlways') as $name) {
	if (!preg_match('/\n\tstatic function ' . $name . '\(.*?\n\t\}\n/s', $src, $m)) {
		fwrite(STDERR, "  FAIL - $name() not found in src/Q/WebServer.php\n");
		exit(1);
	}
	$code .= $m[0];
}

/** The settings files, merged in this order by the engine's own merge. */
function with(/* static settings, ... */)
{
	global $code;
	static $n = 0;
	$class = 'T' . ++$n;
	Q_Config::clear();
	Q_Config::merge(array('Q' => array('web' => array('static' => array('maxAge' => 31536000)))));
	foreach (func_get_args() as $static) {
		Q_Config::merge(array('Q' => array('web' => array('static' => $static))));
	}
	eval('class ' . $class . ' { ' . $code . ' }');
	return $class;
}

$ask = 'no-cache, must-revalidate';
$keep = 'public, max-age=31536000';
$defaults = array('sw.js', 'service-worker.js', '*.webmanifest', 'manifest.json');
$first = array('revalidate' => array('/app/index.js', 'sw.js', 'service-worker.js', '*.webmanifest', 'manifest.json'));

// ── Why there is a second setting ────────────────────────────────────────
$T = with($first, array('revalidate' => array('robots.txt', 'llms.txt', 'sitemap*.xml')));
check('two lists are merged by position', $T::revalidateAlways(),
	array('robots.txt', 'llms.txt', 'sitemap*.xml', '*.webmanifest', 'manifest.json'));

// ── It adds, to the defaults and to a list of the installation ───────────
$also = array('revalidateAlso' => array('robots.txt' => true, 'sitemap*.xml' => true));
$T = with($also);
check('it adds to the defaults', $T::revalidateAlways(), array_merge($defaults, array('robots.txt', 'sitemap*.xml')));
foreach (array('/web/sw.js', '/web/robots.txt', '/web/sitemap.xml', '/web/sitemap-2.xml') as $path) {
	check("$path is asked for again", $T::staticCacheControl($path), $ask);
}
check('any other file keeps its lifetime', $T::staticCacheControl('/web/logo.svg'), $keep);

$T = with($first, $also);
check('it adds to a configured list', $T::revalidateAlways(), array_merge($first['revalidate'], array('robots.txt', 'sitemap*.xml')));
$U = with($also, $first);
check('whichever file is read first', $U::revalidateAlways(), $T::revalidateAlways());

$T = with($first, $also, array('revalidateAlso' => array('llms.txt' => true)));
check('and every further file adds its own', $T::revalidateAlways(),
	array_merge($first['revalidate'], array('robots.txt', 'sitemap*.xml', 'llms.txt')));

// ── Taking one off, and the empty list ───────────────────────────────────
$T = with($also, array('revalidateAlso' => array('robots.txt' => false, 'manifest.json' => false)));
check('false takes a pattern off', $T::revalidateAlways(), array('sw.js', 'service-worker.js', '*.webmanifest', 'sitemap*.xml'));
$T = with(array('revalidate' => array()), $also);
check('an empty list leaves only what is added', $T::revalidateAlways(), array('robots.txt', 'sitemap*.xml'));
$T = with(array('revalidateAlso' => array('sw.js' => true)));
check('a pattern that is there already is there once', count(array_keys($T::revalidateAlways(), 'sw.js', true)), 1);

// ── Other shapes ─────────────────────────────────────────────────────────
$T = with(array('revalidateAlso' => array('robots.txt', 'llms.txt')));
check('a plain list is understood', $T::revalidateAlways(), array_merge($defaults, array('robots.txt', 'llms.txt')));
$T = with(array('revalidateAlso' => null));
check('null adds nothing', $T::revalidateAlways(), $defaults);
$T = with();
check('without it nothing changes', $T::revalidateAlways(), $defaults);

echo "\n";
if ($fail === 0) { printf("  PASS - %d case(s)\n\n", $pass); exit(0); }
printf("  FAIL - %d of %d\n\n", $fail, $pass + $fail);
exit(1);
