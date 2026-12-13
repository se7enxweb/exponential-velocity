<?php
/**
 * Q_WebServer_OwnClasses: the server's names from the server's files, first.
 *
 * An application's Composer autoloader registers itself in front of every
 * other and may map Q_WebServer_* to its own, older copy of this engine;
 * v0.0.4.95 then ran its Compat with a site's v0.0.4.88 State and answered
 * 500 to every request (2026-12-12). tests/own-classes.sh checks that over
 * HTTP; this checks the pieces:
 *   - owns() and fileFor(): the server's names, its own files;
 *   - claim() puts the loader first, again after another is prepended, and
 *     registers it once;
 *   - a class of the server's not loaded yet comes from the server's file
 *     even with a foreign loader prepended in front;
 *   - foreign() names a server class loaded from another file.
 *
 *   php tests/unit-own-classes.php
 */
$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}
require __DIR__ . '/../src/Q/WebServer/OwnClasses.php';
$O = 'Q_WebServer_OwnClasses';
$src = realpath(__DIR__ . '/../src');

check('owns Q_WebServer_State', $O::owns('Q_WebServer_State'), true);
check('owns Q_WebServer', $O::owns('Q_WebServer'), true);
check('owns \\Q_WebSocket', $O::owns('\\Q_WebSocket'), true);
check('does not own Q_Utils (shared with the Platform)', $O::owns('Q_Utils'), false);
check('does not own eZINI', $O::owns('eZINI'), false);
check('fileFor: the server\'s file', realpath($O::fileFor('Q_WebServer_State')), $src . '/Q/WebServer/State.php');
check('fileFor: none for a name with no file', $O::fileFor('Q_WebServer_NoSuchThing'), null);

$tmp = sys_get_temp_dir() . '/qbix-own-' . getmypid();
@mkdir($tmp);
// A foreign copy: a Q_WebServer_GitHead of the application's, never the server's.
file_put_contents("$tmp/GitHead.php", "<?php class Q_WebServer_GitHead { const FOREIGN = true; }\n");
file_put_contents("$tmp/Banner.php", "<?php class Q_WebServer_Banner { const FOREIGN = true; }\n");
$foreignLoader = function ($c) use ($tmp) {
	$f = $tmp . '/' . substr($c, strlen('Q_WebServer_')) . '.php';
	if (strncmp($c, 'Q_WebServer_', 12) === 0 && is_file($f)) require $f;
};

check('claim(): registered', $O::claim(), true);
check('claim(): first', spl_autoload_functions()[0], array($O, 'load'));
spl_autoload_register($foreignLoader, true, true);
check('a prepended loader goes in front', spl_autoload_functions()[0] === $foreignLoader, true);
$O::claim();
check('claim() again: first again', spl_autoload_functions()[0], array($O, 'load'));
$count = 0;
foreach (spl_autoload_functions() as $l) if ($l === array($O, 'load')) $count++;
check('claim(): registered once', $count, 1);

check('a server class comes from the server\'s file', class_exists('Q_WebServer_GitHead'), true);
check('...not the foreign copy', defined('Q_WebServer_GitHead::FOREIGN'), false);
check('foreign(): nothing yet', $O::foreign(), array());

// The foreign loader first, unclaimed: what happened before the fix.
spl_autoload_register($foreignLoader, true, true);
class_exists('Q_WebServer_Banner');
check('foreign(): names a class loaded from another file', array_keys($O::foreign()), array('Q_WebServer_Banner'));

@unlink("$tmp/GitHead.php"); @unlink("$tmp/Banner.php"); @rmdir($tmp);
printf("%s  own-classes: %d passed, %d failed\n", $fail ? 'FAIL' : '  ok', $pass, $fail);
exit($fail ? 1 : 0);
