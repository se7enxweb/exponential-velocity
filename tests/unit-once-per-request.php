<?php

/**
 * Which once-includes the source transform hands to onceDue(), that what it
 * writes means the same as before, and which files run a second time.
 *
 *   php tests/unit-once-per-request.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require_once __DIR__ . '/../src/Q/WebServer/Compat.php';

$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

$dir = sys_get_temp_dir() . DS . 'qbix-once-' . getmypid();
mkdir($dir, 0700, true);
$dir = realpath($dir);
$write = function ($name, $code) use ($dir) {
	file_put_contents($dir . DS . $name, $code);
	touch($dir . DS . $name, time() - 100);
	return $dir . DS . $name;
};
$rewritten = function ($code) {
	$new = Q_WebServer_Compat::transformSource("<?php\n" . $code);
	token_get_all($new, TOKEN_PARSE);   // throws when it no longer parses
	return substr_count($new, 'onceDue(');
};

// What is rewritten, and what is left as it is.
$cases = array(
	array("require_once 'a.php';", 0),
	array("require_once 'a.php'; return;", 0),
	array("require_once 'a.php'; return function () {};", 1),
	array("if (\$a) { require_once 'a.php'; } else include_once 'b.php';", 0),
	array("if (!\$a) require_once('a.php');", 0),
	array("if (!\$a) require_once('a.php'); return new ArrayObject;", 1),
	array("  require_once('a.php');\n  return new ArrayObject;", 1),
	array("function f() { require_once 'a.php'; return 1; }", 0),
	array("namespace A { require_once 'a.php'; return new \\ArrayObject; }", 1),
	array("namespace A { require_once 'a.php'; } namespace B { function f() { require_once 'b.php'; return 1; } }", 0),
	array("namespace A { class C {} } namespace B { require_once 'b.php'; return new \\ArrayObject; }", 1),
	array("namespace A; if (\$a) { return namespace\\f(); } require_once 'a.php';", 0),
	array("class C { function f() { include_once 'a.php'; return 1; } }", 0),
	array("\$l = require_once __DIR__ . '/a.php';", 1),
	array("if (true === (require_once __DIR__.'/a.php') || empty(\$x)) { return; }", 1),
	array("function f() { return include_once 'a.php'; }", 1),
	array("\$l = include_once \$a ? 'a.php' : 'b.php'; echo 1;", 1),
	array("\$l = \$a ? require_once 'a.php' : require_once 'b.php';", 2),
	array("\$l = array('x' => require_once \$p['a'], 'y' => 2);", 1),
	array("\$l = (require_once 'a.php') or die('no');", 1),
	array("\$l = require_once 'a.php' ?>text", 1),
	array("\$l = require_once \"{\$d}/a.php\";", 1),
	array("echo 'require_once x'; // require_once 'a.php'\nreturn 1;", 0),
);
foreach ($cases as $case) check($case[0], $rewritten($case[0]), $case[1]);
$own = "<?php\n\$l = require_once 'a.php';";
check("the server's own files are left alone", Q_WebServer_Compat::transformSource($own, '', true), $own);

// Which files count again.
$again = array(
	'plain.php' => array('<?php return array(1);', true),
	'closure.php' => array('<?php $c = stdClass::class; $n = new class { public $a; }; return function () { return static fn() => 1; };', true),
	'use.php' => array('<?php namespace OnceN; use function strlen; use const PHP_EOL; return strlen(PHP_EOL);', true),
	'function.php' => array('<?php function once_f() {} return 1;', false),
	'reference.php' => array('<?php function &once_r() { static $a; return $a; } return 1;', false),
	'class.php' => array('<?php class OnceC {} return 1;', false),
	'interface.php' => array('<?php interface OnceI {} return 1;', false),
	'const.php' => array('<?php const ONCE_K = 1; return 1;', false),
);
$entry = $write('index.php', "<?php\nrequire_once 'x.php';\nreturn function () {};");
$other = $write('other.php', "<?php\nrequire_once 'x.php';\necho 1;");
foreach ($again as $name => $a) {
	$file = $write($name, $a[0]);
	require_once $file;
	Q_WebServer_Compat::onceBegin($entry);
	check("$name runs again", Q_WebServer_Compat::onceDue($file), $a[1]);
	check("$name, the second time in one request", Q_WebServer_Compat::onceDue($file), false);
	Q_WebServer_Compat::onceEnd();
	check("$name between requests", Q_WebServer_Compat::onceDue($file), false);
	Q_WebServer_Compat::onceBegin($other);
	check("$name for a script that returns nothing", Q_WebServer_Compat::onceDue($file), false);
	Q_WebServer_Compat::onceEnd();
}
Q_WebServer_Compat::onceBegin($entry);
check('a file not included yet is left to PHP', Q_WebServer_Compat::onceDue($write('new.php', '<?php return 5;')), false);
check('a file that does not exist too', Q_WebServer_Compat::onceDue($dir . '/none.php'), false);
Q_WebServer_Compat::onceEnd();

// The value: what the file returns when it counts again, true as ever otherwise.
$use = $write('use-value.php', Q_WebServer_Compat::transformSource("<?php\n\$v = require_once __DIR__ . '/plain.php';\nreturn array(\$v);"));
Q_WebServer_Compat::onceBegin($entry);
check('the value of a file that counts again', require $use, array(array(1)));
check('and of the same file once more', require $use, array(true));
Q_WebServer_Compat::onceEnd();
check('and for every other script', require $use, array(true));

// The project's .env in the environment.
require_once dirname(__DIR__) . '/src/Q/WebServer/State.php';
putenv('ONCE_GIVEN=process');
putenv('ONCE_OTHER=kept');
Q_WebServer_State::environmentFile(array('ONCE_GIVEN' => 'file', 'ONCE_NEW' => ''));
$now = function () { return array(getenv('ONCE_GIVEN'), getenv('ONCE_NEW'), $_ENV['ONCE_NEW'] ?? null); };
check('.env wins over a variable of the process', $now(), array('file', '', ''));
$given = Q_WebServer_State::givenEnvironment();
check('a server that starts itself again gets what this one was given',
	array($given['ONCE_GIVEN'], isset($given['ONCE_NEW']), $given['ONCE_OTHER'] ?? null), array('process', false, 'kept'));
Q_WebServer_State::withoutEnvironmentFile(true);
check('taken out', $now(), array('process', false, null));
Q_WebServer_State::withoutEnvironmentFile(false);
check('and back', $now(), array('file', '', ''));

foreach (glob($dir . DS . '*') as $f) unlink($f);
rmdir($dir);
printf("  passed: %d  failed: %d\n", $pass, $fail);
exit($fail ? 1 : 0);
