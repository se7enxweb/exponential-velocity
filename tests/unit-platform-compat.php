<?php
/**
 * What the Platform audit (tests/platform-compat.php) lets through and what it
 * does not: a member the Platform's class lacks may be used where an early
 * return has ruled that class out, and nowhere else.
 *
 * Usage: php tests/unit-platform-compat.php
 */
$pass = 0;
$fail = 0;
$base = sys_get_temp_dir() . '/qbix-compat-' . getmypid();
foreach (array('/platform/classes', '/ws/src') as $d) mkdir($base . $d, 0700, true);
// "half" the Platform has as well; "name", $paths and $other are ours alone.
file_put_contents("$base/platform/classes/Q.php", '<?php class Q { static function known() {} static function half() {} }');
file_put_contents("$base/ws/src/Q.php", '<?php class Q { static $paths = array(); static $other = 1; static function known() {} static function half() {} static function name() {} }');

/** The members the audit names for a function body (and what stands beside the function). */
function audit($body, $beside = '')
{
	global $base;
	file_put_contents("$base/ws/src/Used.php", "<?php\nclass Used {\n\tstatic function f(\$a = null) {\n$body\n\t}\n$beside\n}\n");
	$out = array();
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/platform-compat.php') . ' '
		. escapeshellarg("$base/platform") . ' ' . escapeshellarg("$base/ws") . ' 2>&1', $out, $code);
	$named = array();
	foreach ($out as $l) if (preg_match('/^  (Q::\S+)/', $l, $m)) $named[] = $m[1];
	if ($code !== ($named ? 1 : 0) or !preg_grep('/^(PASS|FAIL): /', $out)) return implode("\n", $out);
	sort($named);
	return implode(' ', $named);
}
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

$guard = "if (!method_exists('Q', 'name')) { return 1; }\n";
$both = 'Q::$paths Q::name()';
$uses = "\n\n\nreturn Q::name() . count(Q::\$paths);";

// ── Let through ──────────────────────────────────────────────────────────
check('nothing the Platform lacks', audit('return Q::known();'), '');
check('an early return', audit($guard . $uses), '');
check('... with a throw', audit("if (!method_exists('Q', 'name')) { \$b = 1; throw new Exception(\"no {\$b}\"); }$uses"), '');
check('... with more in its block', audit("if (!method_exists('Q', 'name')) {\n if (\$a) { throw new Exception('x'); }\n return \$a;\n}$uses"), '');
check('... of a closure', audit("if (!method_exists('Q', 'name')) { return function () { \$x = 1; }; }$uses"), '');
check('... in a loop, for the rest of it', audit("foreach (array(1) as \$b) { if (!method_exists('Q', 'name')) { return 1; }\n\n\n Q::name(); }"), '');
check('... for a use in a block further in', audit("$guard\n\n foreach (array(1) as \$b) { if (\$b) {\n\n Q::name(); } }"), '');
check('... that asks for the property', audit("if (!property_exists('Q', 'paths')) { return 1; }\n\n\n return Q::\$paths;"), '');
check('a question on the same line, as before', audit("return method_exists('Q', 'name') ? Q::name() : 1;"), '');

// ── Not let through ──────────────────────────────────────────────────────
check('no guard', audit($uses), $both);
check('a use before the guard', audit("Q::name();\n\n\n\n\n$guard"), 'Q::name()');
check('a use in another function', audit($guard, "static function g() {\n\n\n return Q::name() . count(Q::\$paths);\n}"), $both);
check('a use in a closure', audit("$guard\n\n return function () {\n\n return Q::name(); };"), 'Q::name()');
check('a guard in a closure', audit("\$b = function () { $guard };$uses"), $both);
check('a block that goes on', audit("if (!method_exists('Q', 'name')) { \$a = 1; }$uses"), $both);
check('a block that returns only sometimes', audit("if (!method_exists('Q', 'name')) { if (\$a) return 1; }$uses"), $both);
check('... or returns before its end', audit("if (!method_exists('Q', 'name')) { if (\$a) { return 1; } \$a = 2; }$uses"), $both);
check('... or returns in a loop', audit("if (!method_exists('Q', 'name')) { foreach (\$a as \$b) return 1; }$uses"), $both);
check('the opposite question', audit("if (method_exists('Q', 'name')) { return 1; }$uses"), $both);
check('a question with a second condition', audit("if (!method_exists('Q', 'name') and \$a) { return 1; }$uses"), $both);
check('a guard in a block that is not always entered', audit("if (\$a) { $guard }$uses"), $both);
check('... without braces around it', audit("foreach (\$a as \$b) if (!method_exists('Q', 'name')) { return 1; }$uses"), $both);
check('... in an else', audit("if (\$a) { \$b = 1; } else if (!method_exists('Q', 'name')) { return 1; }$uses"), $both);
check('... in another case', audit("switch (\$a) { case 1: \$b = 1; $guard break;\n\n\n case 2: Q::name(); }"), 'Q::name()');
check('... that a goto passes by', audit("goto on; $guard on:$uses"), $both);
check('a guard for another class', audit("if (!method_exists('Other', 'name')) { return 1; }$uses"), $both);
check('a guard for a member the Platform has', audit("if (!method_exists('Q', 'half')) { return 1; }$uses"), $both);
check('a guard for a member nobody has', audit("if (!method_exists('Q', 'nobody')) { return 1; }$uses"), $both);
check('a use of a member nobody has', audit("$guard\n\n return Q::nothing();"), 'Q::nothing()');
check('a comment and a string are no guard', audit("// $guard\$b = \"if (!method_exists('Q', 'name')) { return 1; }\";$uses"), $both);

foreach (array('platform/classes/Q.php', 'ws/src/Q.php', 'ws/src/Used.php') as $f) @unlink("$base/$f");
foreach (array('/platform/classes', '/platform', '/ws/src', '/ws', '') as $d) @rmdir($base . $d);
printf("%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
