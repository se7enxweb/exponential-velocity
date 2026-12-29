#!/usr/bin/env php
<?php
/**
 * Platform compatibility audit.
 *
 * The webserver is a SUBSET that the Platform must be able to override. In
 * --app mode the Platform's classes win for every name it defines, so any
 * member the webserver touches on a shared class must exist in the Platform's
 * version too. Otherwise the call works standalone and dies under a real app —
 * which is exactly what `Q::$paths` did (undeclared in the Platform's Q.php,
 * so every request became a 500).
 *
 * Rule: anything the Platform does not define belongs on a webserver-only
 * class (Q_WebServer, Q_WebSocket, Q_Scheduler, Q_FileCache, Q_HotReload),
 * never on a shared one.
 *
 * Usage: php tests/platform-compat.php [/path/to/platform [/path/to/webserver]]
 */

$wsRoot = $argv[2] ?? dirname(__DIR__);
$platform = $argv[1] ?? getenv('QBIX_PLATFORM_DIR') ?: '/tmp/qbix/Platform/platform';

if (!is_dir($platform . '/classes')) {
    fwrite(STDERR, "SKIP: no Platform at $platform (pass a path or set QBIX_PLATFORM_DIR)\n");
    exit(0);
}

/**
 * Map class name => file for a classes/ tree.
 *
 * Parses actual `class X` declarations rather than trusting the path. One file
 * can declare several classes — src/Q.php declares Q, Q_Response AND Q_Request —
 * and a path-only map silently misfiled those as "Platform-only", which is how
 * Q_Request::setInput() escaped an earlier version of this audit.
 */
function classMap($root, $sub) {
    $map = array();
    $dir = $root . '/' . $sub;
    if (!is_dir($dir)) return $map;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') continue;
        $rel = substr($f->getPathname(), strlen($dir) + 1, -4);
        $map[str_replace(DIRECTORY_SEPARATOR, '_', $rel)] = $f->getPathname();
        $src = file_get_contents($f->getPathname());
        if (preg_match_all('/^\s*(?:final\s+|abstract\s+)?class\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $m)) {
            foreach ($m[1] as $cls) {
                if (!isset($map[$cls])) $map[$cls] = $f->getPathname();
            }
        }
    }
    return $map;
}

$platformClasses = classMap($platform, 'classes');
$wsClasses       = classMap($wsRoot, 'src');

// Two categories, both governed by the same rule.
//  SHARED   — we define it AND the Platform defines it. The Platform wins at
//             runtime, so we may only use members IT declares.
//  PLATFORM — the Platform defines it and we do NOT. Every use is the
//             Platform's class, so again only its members exist.
// Missing the second category is how `Q_Request::setInput()` slipped through:
// Q_Request is Platform-only, so a shared-classes-only audit never looked at it.
$shared     = array_intersect(array_keys($wsClasses), array_keys($platformClasses));
$platformOnly = array_diff(array_keys($platformClasses), array_keys($wsClasses));
$governed   = array_merge($shared, $platformOnly);
sort($shared); sort($governed);

/** Members declared by a PHP source file. */
function declaredMembers($file) {
    $src = file_get_contents($file);
    $out = array('methods' => array(), 'props' => array(), 'consts' => array());
    if (preg_match_all('/function\s+&?([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $src, $m)) {
        $out['methods'] = array_map('strtolower', $m[1]);
    }
    if (preg_match_all('/(?:public|protected|private|static)[\s\w]*?\$([A-Za-z_][A-Za-z0-9_]*)\s*(?:=|;)/', $src, $m)) {
        $out['props'] = $m[1];
    }
    if (preg_match_all('/const\s+([A-Za-z_][A-Za-z0-9_]*)/', $src, $m)) {
        $out['consts'] = $m[1];
    }
    return $out;
}

$platformMembers = array();
foreach ($governed as $c) {
    $platformMembers[$c] = declaredMembers($platformClasses[$c]);
}
$sharedSet = array_flip($governed);
$shimMembers = array();
foreach ($shared as $c) $shimMembers[$c] = declaredMembers($wsClasses[$c]);

/** Whether a set of declaredMembers() has a method ('method') or a property ('property'). */
function hasMember($members, $kind, $name) {
    return $kind === 'method' ? in_array(strtolower($name), $members['methods'], true)
        : in_array($name, $members['props'], true);
}

/**
 * The uses an early return guards:
 *
 *     if (!method_exists('Q', 'handlerName')) { ...; return ...; }
 *     Q::handlerName(...);    // never reached where Q has no handlerName
 *
 * Kept narrow, so that what it lets through cannot be reached. The condition is
 * that one question and nothing else, with braces. The block's last statement is
 * a return or a throw with no condition of its own. It guards what follows in
 * the block the if stands in, never in a switch or in a file with a goto, and
 * only in the same function: not a closure in it, not another function.
 *
 * @return array of array(first token, last token, function, class, kind, member)
 */
function earlyReturns(array $tokens, &$functionOf) {
    $at = array();      // the tokens that count => their place in $tokens
    foreach ($tokens as $k => $t) {
        if (is_array($t) and in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
        $at[] = $k;
    }
    $n = count($at);
    $type = function ($i) use ($tokens, $at) { return isset($at[$i]) && is_array($tokens[$at[$i]]) ? $tokens[$at[$i]][0] : null; };
    $text = function ($i) use ($tokens, $at) { return !isset($at[$i]) ? '' : (is_array($tokens[$at[$i]]) ? $tokens[$at[$i]][1] : $tokens[$at[$i]]); };
    // Every brace and parenthesis with its partner, and the brace each token stands in.
    $partner = $in = $open = $braces = array();
    for ($i = 0; $i < $n; ++$i) {
        $x = $text($i);
        $string = $type($i) === T_CONSTANT_ENCAPSED_STRING || $type($i) === T_ENCAPSED_AND_WHITESPACE || $type($i) === T_INLINE_HTML;
        if (!$string and ($x === '}' or $x === ')')) {
            $o = array_pop($open);
            if ($o !== null) { $partner[$o] = $i; $partner[$i] = $o; }
            if ($x === '}') array_pop($braces);
        }
        $in[$i] = $braces ? end($braces) : -1;
        if (!$string and ($x === '{' or $x === '(' or $type($i) === T_CURLY_OPEN or $type($i) === T_DOLLAR_OPEN_CURLY_BRACES)) {
            $open[] = $i;
            if ($x !== '(') $braces[] = $i;
        }
    }
    // The innermost function of each token; an arrow function counts as one too.
    $functionOf = array();
    $own = array_fill(0, $n, -1);
    for ($i = 0; $i < $n; ++$i) {
        $arrow = defined('T_FN') && $type($i) === T_FN;
        if ($type($i) !== T_FUNCTION and !$arrow) continue;
        for ($j = $i; $j < $n and $text($j) !== '('; ++$j);
        $j = $partner[$j] ?? $n;
        if ($arrow) {
            // To the end of its expression.
            for ($e = $j + 1; $e < $n and !in_array($text($e), array(';', ',', ')', ']', '}'), true); ++$e) {
                if ($text($e) === '(' or $text($e) === '{') $e = $partner[$e] ?? $n;
            }
        } else {
            for (; $j < $n and $text($j) !== '{' and $text($j) !== ';'; ++$j) if ($text($j) === '(') $j = $partner[$j] ?? $n;
            if ($text($j) !== '{') continue;
            $e = $partner[$j] ?? $n;
        }
        for ($k = $j; $k < $e and $k < $n; ++$k) $own[$k] = $i;
    }
    foreach ($at as $i => $k) $functionOf[$k] = $own[$i];

    $guards = array();
    // A goto may lead past any of them.
    foreach ($tokens as $t) if (is_array($t) and $t[0] === T_GOTO) return $guards;
    for ($i = 1; $i < $n; ++$i) {
        if ($type($i) !== T_IF or !in_array($text($i - 1), array(';', '{', '}'), true)) continue;
        $j = $i + 1;
        if ($text($j++) !== '(' or $text($j++) !== '!') continue;
        $asks = ltrim($text($j++), '\\');
        if ($asks !== 'method_exists' and $asks !== 'property_exists') continue;
        if ($text($j) !== '(' or $type($j + 1) !== T_CONSTANT_ENCAPSED_STRING or $text($j + 2) !== ','
            or $type($j + 3) !== T_CONSTANT_ENCAPSED_STRING or $text($j + 4) !== ')' or $text($j + 5) !== ')'
            or $text($j + 6) !== '{') continue;
        $start = $j + 6;
        $end = $partner[$start] ?? null;
        $block = $in[$i];
        if ($end === null or $block < 0 or !isset($partner[$block]) or $own[$i] < 0) continue;
        // A case of a switch is entered past what stands above it.
        if ($text($block - 1) === ')' and $type($partner[$block - 1] - 1) === T_SWITCH) continue;
        // The first token of the block's last statement.
        $first = null;
        for ($k = $start + 1; $k < $end; ++$k) {
            $first = $k;
            $leaves = $type($k) === T_RETURN || $type($k) === T_THROW;
            for (; $k < $end and $text($k) !== ';'; ++$k) {
                if ($text($k) === '(') $k = $partner[$k];
                elseif ($text($k) === '{') { $k = $partner[$k]; if (!$leaves) break; }
            }
        }
        if ($first === null or ($type($first) !== T_RETURN and $type($first) !== T_THROW)) continue;
        $guards[] = array($at[$end], $at[$partner[$block]], $own[$i], ltrim(stripslashes(substr($text($j + 1), 1, -1)), '\\'),
            $asks === 'method_exists' ? 'method' : 'property', substr($text($j + 3), 1, -1));
    }
    return $guards;
}

/**
 * Whether an early return guards the use of a member at token $k. It counts for
 * the member it asks for. For another one of the same class it counts only where
 * both come and go together: this repository's class declares both, the
 * Platform's neither.
 */
function guardedByReturn(array $guards, $functionOf, $k, $cls, $kind, $name, $shim, $platform) {
    foreach ($guards as list($from, $to, $function, $c, $gKind, $gName)) {
        if ($k <= $from or $k >= $to or $c !== $cls or ($functionOf[$k] ?? -1) !== $function) continue;
        if ($gKind === $kind and ($kind === 'method' ? !strcasecmp($gName, $name) : $gName === $name)) return true;
        if ($shim !== null and hasMember($shim, $gKind, $gName) and hasMember($shim, $kind, $name)
            and !hasMember($platform, $gKind, $gName) and !hasMember($platform, $kind, $name)) return true;
    }
    return false;
}

$violations = array();
$checked = 0;

/**
 * Scan one file using PHP's own tokenizer.
 *
 * An earlier version stripped comments with /\*.*?\*\/ and then regex-matched.
 * That is unsafe: a `/*` sequence inside a string literal makes the match run to
 * the next `*\/` anywhere later in the file. On src/Q/WebServer.php it silently
 * deleted 22KB of real code — including the Q_Uri::fromPath() call — so the audit
 * reported PASS on a class that fatals in --app mode. Tokenizing is exact.
 */
function scanFile($file, $sharedSet, $platformMembers, &$violations, &$checked, $rel) {
    global $shimMembers;
    $tokens = token_get_all(file_get_contents($file));
    $guards = earlyReturns($tokens, $functionOf);
    // Build a comment-free, string-free stream of (type, text) we care about.
    $stream = array();
    foreach ($tokens as $k => $t) {
        if (is_array($t)) {
            if (in_array($t[0], array(T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML,
                T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE), true)) {
                continue;
            }
            if ($t[0] === T_WHITESPACE) continue;
            $stream[] = array($t[0], $t[1], $t[2], $k);
        } else {
            $stream[] = array(null, $t, 0, $k);
        }
    }
    $m = count($stream);
    for ($i = 0; $i < $m - 2; ++$i) {
        if ($stream[$i][0] !== T_STRING) continue;
        if ($stream[$i+1][0] !== T_DOUBLE_COLON) continue;
        $cls = $stream[$i][1];
        if (!isset($sharedSet[$cls])) continue;

        // Guarded uses degrade cleanly; skip if guarded on the same line.
        $line = $stream[$i][2];
        $guarded = false;
        for ($j = max(0, $i - 14); $j < min($m, $i + 4); ++$j) {
            if ($stream[$j][0] === T_STRING
            && in_array($stream[$j][1], array('method_exists', 'property_exists'), true)
            && abs($stream[$j][2] - $line) <= 1) { $guarded = true; break; }
        }
        if ($guarded) continue;

        $next = $stream[$i+2];
        if ($next[0] === T_VARIABLE) {              // Cls::$prop
            $prop = ltrim($next[1], '$');
            ++$checked;
            if (!in_array($prop, $platformMembers[$cls]['props'], true)
                and !guardedByReturn($guards, $functionOf, $stream[$i][3], $cls, 'property', $prop, $shimMembers[$cls] ?? null, $platformMembers[$cls])) {
                $violations[] = array($rel, "$cls::\$$prop", 'property', $line);
            }
        } else if ($next[0] === T_STRING
        && isset($stream[$i+3]) && $stream[$i+3][1] === '(') {   // Cls::method(
            $meth = $next[1];
            ++$checked;
            if (!in_array(strtolower($meth), $platformMembers[$cls]['methods'], true)
                and !guardedByReturn($guards, $functionOf, $stream[$i][3], $cls, 'method', $meth, $shimMembers[$cls] ?? null, $platformMembers[$cls])) {
                $violations[] = array($rel, "$cls::$meth()", 'method', $line);
            }
        }
    }
}

// Scan src/ AND the test fixtures. tests/web/*.php are executed by the server
// in BOTH modes, so a fixture calling a shim-only method (Q::header(),
// Q_Response::header()) passes standalone and 500s under --app -- exactly the
// bug this audit exists to prevent, but invisible while only src/ was scanned.
$scanDirs = array('/src', '/tests/web', '/tests/handlers', '/tests/classes');
foreach ($scanDirs as $sub) {
    $dir = $wsRoot . $sub;
    if (!is_dir($dir)) continue;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') continue;
        $rel = substr($f->getPathname(), strlen($wsRoot) + 1);
        scanFile($f->getPathname(), $sharedSet, $platformMembers, $violations, $checked, $rel);
    }
}

echo "Platform: $platform\n";
echo "Shared class names (Platform overrides these): " . implode(', ', $shared) . "\n";
echo "Platform-only classes also governed: " . count($platformOnly) . "\n";
echo "Member references checked on shared classes: $checked\n\n";

if (!$violations) {
    echo "PASS: the webserver uses nothing on a shared class that the Platform lacks.\n";
    exit(0);
}

$seen = array();
foreach ($violations as $v) {
    $key = $v[1];
    if (isset($seen[$key])) { $seen[$key][] = $v[0]; continue; }
    $seen[$key] = array($v[0]);
}
echo "FAIL: " . count($seen) . " member(s) used but not defined by the Platform.\n";
echo "These break under --app mode. Move them onto a webserver-only class.\n\n";
foreach ($seen as $member => $files) {
    echo sprintf("  %-42s %s\n", $member, implode(', ', array_unique($files)));
}
exit(1);
