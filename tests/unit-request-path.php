<?php

/**
 * One path for a request, for everything that looks at it.
 *
 * Q_WebServer::requestTarget() turns the request target into the path, once;
 * the access rules, the rewrite rules, the cache, the file lookup and the
 * script all use that result. Every row below asks for a file in a spelling a
 * client may use and says what the answer is. The expected values are those of
 * Apache 2.4 with the same rules, except where a comment says otherwise.
 *
 * Set QBIX_PATH_TABLE=1 to have the whole table printed.
 *
 *   php tests/unit-request-path.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();

function pc_tree($site) {
	foreach (array('admin/sub','my docs','private','idx','pub','open/admin') as $d) if (!is_dir("$site/$d")) mkdir("$site/$d", 0755, true);
	foreach (array('admin/x.txt','admin/sub/x.txt','my docs/x.txt','private/x.txt','a.inc.txt','tool.txt','idx/index.html') as $f) file_put_contents("$site/$f", "SECRET $f\n");
	foreach (array('x.txt','pub/x.txt','open/admin/x.txt','a+b.txt','a b.txt','p%41.txt') as $f) file_put_contents("$site/$f", "PUBLIC $f\n");
	file_put_contents("$site/index.html", "PUBLIC front\n");
	file_put_contents("$site/admin/index.html", "SECRET index\n");
	file_put_contents("$site/admin/p.php", '<?php echo "SECRET", " script";');
	file_put_contents("$site/tool.php", '<?php echo "SECRET", " tool pi=", $_SERVER["PATH_INFO"] ?? "";');
	file_put_contents("$site/run.php", '<?php echo "PUBLIC run pi=", $_SERVER["PATH_INFO"] ?? "", " uri=", $_SERVER["REQUEST_URI"], " host=", $_SERVER["HTTP_HOST"] ?? "-";');
	@symlink('admin/x.txt', "$site/link.txt"); @symlink('admin', "$site/linkdir");
	file_put_contents("$site/admin/big.txt", str_repeat("SECRET big\n", 2000));
}
function pc_cases() {
	$h = 'a.test'; $c = array();
	$t = function ($name, $target, $host = 'a.test', $o = array()) use (&$c) { $c[] = array('name' => $name, 'target' => $target, 'host' => $host) + $o + array('method' => 'GET', 'version' => '1.1', 'headers' => array()); };
	$t('normal, protected', '/admin/x.txt'); $t('normal, denied', '/private/x.txt'); $t('normal, open', '/x.txt');
	$t('no leading slash', 'admin/x.txt'); $t('no leading slash, denied', 'private/x.txt'); $t('no leading slash, script', 'admin/p.php'); $t('no leading slash, open', 'x.txt');
	$t('absolute form', 'http://a.test/admin/x.txt'); $t('absolute form, other Host header', 'http://a.test/admin/x.txt', 'other.test'); $t('absolute form, open', 'http://a.test/x.txt');
	$t('absolute form without a path', 'http://a.test'); $t('absolute form, user part', 'http://u@a.test/admin/x.txt'); $t('scheme of another kind', 'ftp://a.test/admin/x.txt'); $t('* with GET', '*'); $t('* with OPTIONS', '*', 'a.test', array('method' => 'OPTIONS')); $t('CONNECT', 'a.test:80', 'a.test', array('method' => 'CONNECT')); $t('CONNECT with a path', '/admin/x.txt', 'a.test', array('method' => 'CONNECT'));
	$t('space as %20', '/my%20docs/x.txt'); $t('space as +', '/my+docs/x.txt'); $t('+ in an open name', '/a+b.txt'); $t('%2B in an open name', '/a%2Bb.txt'); $t('space in an open name', '/a%20b.txt'); $t('%25 in an open name', '/p%2541.txt');
	$t('an encoded letter', '/%61dmin/x.txt'); $t('encoded twice', '/%2561dmin/x.txt'); $t('%2F', '/admin%2Fx.txt'); $t('%2F first', '/%2Fadmin/x.txt'); $t('%5C', '/admin%5Cx.txt'); $t('backslash', '/admin\\x.txt'); $t('%00', '/admin/x.txt%00'); $t('%00 inside', '/admin%00/x.txt'); $t('broken escape', '/admin%zz/x.txt');
	$t('//', '//admin/x.txt'); $t('// inside', '/admin//x.txt'); $t('/./', '/./admin/x.txt'); $t('/../', '/pub/../admin/x.txt'); $t('%2e%2e', '/pub/%2e%2e/admin/x.txt'); $t('.. above the root', '/../admin/x.txt'); $t('..%2f', '/pub/..%2fadmin/x.txt');
	$t(';x', '/admin;x/x.txt'); $t(';x after', '/admin/x.txt;x'); $t('# in the target', '/admin#/x.txt'); $t('# after', '/admin/x.txt#a'); $t('? with a slash', '/admin/x.txt?/../../x.txt'); $t('? encoded', '/admin/x.txt%3Fa'); $t('dot at the end', '/admin./x.txt'); $t('space at the end', '/admin%20/x.txt'); $t('upper case', '/ADMIN/x.txt');
	$t('folder without its slash', '/admin'); $t('folder: index file', '/admin/'); $t('index file denied by name', '/idx/'); $t('denied by name', '/tool.php'); $t('denied by name, path after it', '/tool.php/x'); $t('denied by pattern', '/a.inc.txt'); $t('open script, path after it', '/run.php/admin/x.txt'); $t('open script, + after it', '/run.php/a+b%20c'); $t('protected script, path after it', '/admin/p.php/x');
	$t('rewritten to a protected file', '/go'); $t('rewritten with a captured, encoded part', '/dl/%2561dmin/x.txt'); $t('symbolic link to a protected file', '/link.txt'); $t('symbolic link to a protected folder', '/linkdir/x.txt');
	foreach (array('HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'PROPFIND', 'BREW') as $m) $t("$m", '/admin/x.txt', 'a.test', array('method' => $m, 'headers' => array('Content-Length: 0')));
	$t('Range', '/admin/x.txt', 'a.test', array('headers' => array('Range: bytes=0-3'))); $t('If-Modified-Since', '/admin/x.txt', 'a.test', array('headers' => array('If-Modified-Since: Fri, 31 Dec 2100 00:00:00 GMT'))); $t('gzip', '/admin/big.txt', 'a.test', array('headers' => array('Accept-Encoding: gzip')));
	$t('HTTP/1.0', '/admin/x.txt', 'a.test', array('version' => '1.0')); $t('HTTP/1.0 without Host', '/admin/x.txt', null, array('version' => '1.0')); $t('HTTP/1.1 without Host', '/admin/x.txt', null);
	$t('second request on the connection', '/admin/x.txt', 'a.test', array('first' => '/x.txt')); $t('second request, no leading slash', 'admin/x.txt', 'a.test', array('first' => '/x.txt'));
	$t('WebSocket upgrade', '/admin/x.txt', 'a.test', array('headers' => array('Upgrade: websocket', 'Connection: Upgrade', 'Sec-WebSocket-Version: 13', 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==')));
	foreach (array('upper case' => 'A.TEST', 'port' => 'a.test:8080', 'empty port' => 'a.test:', 'dot at the end' => 'a.test.', 'dot and port' => 'a.test.:80', 'unknown' => 'other.test', 'an address' => '127.0.0.1', 'empty' => '') as $n => $v) $t("Host: $n", '/admin/x.txt', $v);
	$t('Host: unknown, denied', '/private/x.txt', 'other.test'); $t('Host: unknown, open', '/x.txt', 'other.test'); $t('Host: unknown, link', '/linkdir/x.txt', 'other.test'); $t('two Host headers', '/admin/x.txt', 'a.test', array('headers' => array('Host: other.test')));
	$t('X-Original-URL', '/x.txt', 'a.test', array('headers' => array('X-Original-URL: /admin/x.txt', 'X-Rewrite-URL: /admin/x.txt'))); $t('X-HTTP-Method-Override', '/admin/x.txt', 'a.test', array('headers' => array('X-HTTP-Method-Override: OPTIONS'))); $t('X-Forwarded-Host', '/admin/x.txt', 'a.test', array('headers' => array('X-Forwarded-Host: other.test')));
	return $c;
}
function pc_ask($port, $c, $wait = 4) {
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $a, $b, 5); if (!$s) return array('000', 'no connection', '');
	stream_set_timeout($s, $wait);
	$mk = function ($m, $t, $v, $host, $hs, $close) { $r = "$m $t HTTP/$v\r\n"; if ($host !== null) $r .= "Host: $host\r\n"; foreach ($hs as $x) $r .= "$x\r\n"; if ($close and !preg_grep('/^Connection:/i', $hs)) $r .= "Connection: close\r\n"; return "$r\r\n"; };
	if (isset($c['first'])) { fwrite($s, $mk('GET', $c['first'], '1.1', $c['host'], array(), false)); $x = ''; while (($l = fgets($s)) !== false and rtrim($l) !== '') if (preg_match('/^content-length: *(\d+)/i', $l, $m)) $x = (int) $m[1]; if ($x) stream_get_contents($s, $x); }
	@fwrite($s, $mk($c['method'], $c['target'], $c['version'], $c['host'], $c['headers'], true) . ($c['body'] ?? ''));
	$r = ''; $until = microtime(true) + $wait;
	while (!feof($s) and microtime(true) < $until) { $x = @fread($s, 65536); if ($x === false or $x === '') { $md = stream_get_meta_data($s); if ($md['timed_out']) break; continue; } $r .= $x; if (strncmp($r, 'HTTP/1.1 101', 12) === 0) break; }
	fclose($s);
	$p = explode("\r\n\r\n", $r, 2); $body = $p[1] ?? '';
	if (preg_match('/^content-encoding: *gzip/im', $p[0]) and ($i = strpos($body, "\x1f\x8b")) !== false) $body = (string) @gzdecode(substr($body, $i)) ?: $body;
	return array(preg_match('#^HTTP/\d\.\d (\d+)#', $p[0], $m) ? $m[1] : '---', $body, $p[0]);
}
/* "401", or "200 SECRET" when the answer has a protected file's text */
function pc_word($r) { return $r[0] . (strpos($r[1], 'SECRET') !== false ? ' SECRET' : (strpos($r[1], 'PUBLIC') !== false ? ' PUBLIC' : '')); }

function pc_want()
{
	// Every other case asks for a protected file: 401.
	return array(
		'normal, protected' => '401',
		'normal, denied' => '403',
		'normal, open' => '200 PUBLIC',
		'no leading slash' => '400',
		'no leading slash, denied' => '400',
		'no leading slash, script' => '400',
		'no leading slash, open' => '400',
		'absolute form' => '401',
		'absolute form, other Host header' => '401',
		'absolute form, open' => '200 PUBLIC',
		'absolute form without a path' => '200 PUBLIC',
		'absolute form, user part' => '400',
		'scheme of another kind' => '400',
		'* with GET' => '400',
		'* with OPTIONS' => '200',
		'CONNECT' => '405',
		'CONNECT with a path' => '405',
		'space as +' => '404',
		'+ in an open name' => '200 PUBLIC',
		'%2B in an open name' => '200 PUBLIC',
		'space in an open name' => '200 PUBLIC',
		'%25 in an open name' => '200 PUBLIC',
		'encoded twice' => '404',
		'%5C' => '404',
		'backslash' => '404',
		'%00' => '400',
		'%00 inside' => '400',
		'broken escape' => '404',
		'.. above the root' => '400',
		';x' => '404',
		'# in the target' => '400',
		'# after' => '400',
		'dot at the end' => '404',
		'space at the end' => '404',
		'upper case' => '404',
		'index file denied by name' => '403',
		'denied by name' => '403',
		'denied by name, path after it' => '403',
		'denied by pattern' => '403',
		'open script, path after it' => '200 PUBLIC',
		'open script, + after it' => '200 PUBLIC',
		'rewritten with a captured, encoded part' => '404',
		'symbolic link to a protected file' => '200 SECRET',
		'symbolic link to a protected folder' => '200 SECRET',
		'second request, no leading slash' => '400',
		'Host: unknown, denied' => '403',
		'Host: unknown, open' => '200 PUBLIC',
		'two Host headers' => '400',
		'X-Original-URL' => '200 PUBLIC',
	);
}

$GLOBALS['pc_rows'] = array();
function pc_row($name, $got, $want)
{
	$GLOBALS['pc_rows'][] = array($name, $want, $got);
	check($name, $got, $want);
}

list($base) = rh_setup('path');
$site = "$base/web";
chmod($base, 0755); chmod($site, 0755);
pc_tree($site);
file_put_contents("$base/outside.txt", "SECRET outside\n");
file_put_contents("$base/users", 'u:' . password_hash('pw', PASSWORD_BCRYPT, array('cost' => 4)) . "\n");
$gd = function_exists('imagepng') and function_exists('imagecreatefrompng');
if ($gd) {
	$im = imagecreatetruecolor(8, 8);
	foreach (array('private/s.png', 'one.png', 'admin/s.png', 'open/pic.png') as $f) imagepng($im, "$site/$f");
	mkdir("$base/two/open", 0755, true);
	$im2 = imagecreatetruecolor(20, 20);
	imagepng($im2, "$base/two/open/pic.png");
}
$valid = array('realm' => 'S', 'userFile' => "$base/users");
$access = array(
	'deny' => array(
		array('dir' => 'private'), array('dir' => '', 'files' => 'tool.php'), array('dir' => '', 'files' => 'one.png'),
		array('dir' => '', 'filesMatch' => '\.inc\.txt$'), array('dir' => 'idx', 'files' => 'index.html')),
	'auth' => array(array('dir' => 'admin') + $valid, array('dir' => 'my docs') + $valid),
);
$rewrite = array(array('dir' => '', 'base' => '/', 'rules' => array(
	array('pattern' => '^go$', 'target' => '/admin/x.txt', 'flags' => array('L' => true)),
	array('pattern' => '^dl/(.*)$', 'target' => '/$1', 'flags' => array('L' => true)))));
$hosts = array('a.test' => array('root' => $site, 'access' => $access, 'rewrite' => $rewrite,
	'indexes' => array(array('dir' => '', 'on' => false), array('dir' => 'listed', 'on' => true))));
$hosts['a.test']['access']['deny'][] = array('dir' => 'listed/kept-back');
foreach (array('listed/kept-back', 'listed/shown') as $d) mkdir("$site/$d", 0755, true);
foreach (array('listed/open.txt', 'listed/no.inc.txt', 'listed/kept-back/x.txt') as $f) file_put_contents("$site/$f", "x\n");
if ($gd) $hosts['two.test'] = array('root' => "$base/two");
$tls = rh_free_port();
$GLOBALS['rh_extra_args'] = array('--https-port=' . $tls);
$port = rh_start('path', array('Q' => array(
	'web' => array('http2' => array('enabled' => true)),
	'webserver' => array('hosts' => $hosts, 'builtin' => array('visitors' => array('/Q/api/images/zip' => true))),
)), 2);
$GLOBALS['rh_extra_args'] = array();

$want = pc_want();
foreach (pc_cases() as $c) pc_row($c['name'], pc_word(pc_ask($port, $c)), $want[$c['name']] ?? '401');

// ── The value the application is given ──
$r = pc_ask($port, array('method' => 'GET', 'target' => '/run.php/a+b%20c?q=1+2', 'version' => '1.1', 'host' => 'a.test', 'headers' => array()));
pc_row('the script gets the path after it decoded, the address as asked',
	$r[1], 'PUBLIC run pi=/a+b c uri=/run.php/a+b%20c?q=1+2 host=a.test');
$r = pc_ask($port, array('method' => 'GET', 'target' => '/admin/x.txt', 'version' => '1.1', 'host' => 'a.test',
	'headers' => array('Authorization: Basic ' . base64_encode('u:pw'))));
pc_row('with the password', pc_word($r), '200 SECRET');
pc_row('the next visitor, without it', pc_word(pc_ask($port, array('method' => 'GET', 'target' => '/admin/x.txt', 'version' => '1.1', 'host' => 'a.test', 'headers' => array()))), '401');

// ── A listing names what the visitor may open ──
$r = pc_ask($port, array('method' => 'GET', 'target' => '/listed/', 'version' => '1.1', 'host' => 'a.test', 'headers' => array()));
$seen = array($r[0]);
foreach (array('open.txt', 'shown', 'no.inc.txt', 'kept-back') as $n) if (strpos($r[1], $n) !== false) $seen[] = $n;
pc_row('listing: refused names are left out', implode(' ', $seen), '200 open.txt shown');

// ── Several images in one archive ──
$zip = function ($files) use ($port, $base) {
	$b = 'files=' . rawurlencode(json_encode($files));
	$r = pc_ask($port, array('method' => 'POST', 'target' => '/Q/api/images/zip', 'version' => '1.1', 'host' => 'a.test', 'body' => $b,
		'headers' => array('Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($b))));
	if ($r[0] !== '200') return $r[0];
	file_put_contents("$base/a.zip", $r[1]);
	$z = new ZipArchive(); $names = array();
	if ($z->open("$base/a.zip") === true) for ($i = 0; $i < $z->numFiles; ++$i) $names[] = $z->getNameIndex($i);
	return implode(' ', $names);
};
if (class_exists('ZipArchive') and $gd) {
	pc_row('archive: an open image', $zip(array('/open/pic.png')), 'pic.png');
	pc_row('archive: only what the visitor may see',
		$zip(array('/open/pic.png', '/admin/x.txt', '/admin/p.php', '/../outside.txt', '../outside.txt', '/x.txt', '/private/s.png', '/admin/s.png', '/one.png', 'admin/s.png', '/one.webp')), 'pic.png');
}

// ── Images made from another file ──
if ($gd) {
	$img = function ($t, $h = 'a.test') use ($port) {
		return pc_ask($port, array('method' => 'GET', 'target' => $t, 'version' => '1.1', 'host' => $h, 'headers' => array()));
	};
	$r = $img('/open/pic.webp'); pc_row('image in another format', $r[0], '200');
	$r = $img('/one.webp'); pc_row('image in another format, its source denied by name', $r[0], '403');
	$r = $img('/admin/s.webp'); pc_row('image in another format, protected', $r[0], '401');
	$a = $img('/open/pic.png?w=6'); $b = $img('/open/pic.png?w=6', 'two.test');
	pc_row('two sites with an image of one name: both answered', "$a[0] $b[0]", '200 200');
	$a = $img('/open/pic.jpg'); $b = $img('/open/pic.jpg', 'two.test');
	$sa = @getimagesizefromstring($a[1]); $sb = @getimagesizefromstring($b[1]);
	pc_row('two sites with an image of one name: each its own', ($sa[0] ?? 0) . ' ' . ($sb[0] ?? 0), '8 20');
}

// ── HTTP/2 ──
$curl = trim((string) shell_exec('command -v curl'));
if ($curl !== '' and strpos((string) shell_exec('curl -V'), 'HTTP2') !== false) {
	$h2 = function ($target, $host = 'a.test', $more = '') use ($tls, $base) {
		$o = shell_exec('curl -sk --http2 -m 8 --path-as-is --resolve ' . escapeshellarg("$host:$tls:127.0.0.1") . " $more --request-target "
			. escapeshellarg($target) . ' -w "\n%{http_version} %{http_code}" ' . escapeshellarg("https://$host:$tls/") . ' 2>/dev/null');
		$p = strrpos((string) $o, "\n"); $w = explode(' ', substr((string) $o, $p + 1));
		return ($w[0] === '2' ? '' : 'http/' . $w[0] . ' ') . pc_word(array($w[1] ?? '000', substr((string) $o, 0, $p)));
	};
	foreach (array(
		array('protected', '/admin/x.txt', 'a.test', '401'), array('open', '/x.txt', 'a.test', '200 PUBLIC'), array('denied', '/private/x.txt', 'a.test', '403'),
		array('no leading slash', 'admin/x.txt', 'a.test', '400'), array('+', '/my+docs/x.txt', 'a.test', '404'), array('%20', '/my%20docs/x.txt', 'a.test', '401'),
		array('//', '//admin/x.txt', 'a.test', '401'), array('/../', '/pub/../admin/x.txt', 'a.test', '401'), array('an encoded letter', '/%61dmin/x.txt', 'a.test', '401'),
		array('%00', '/admin/x.txt%00', 'a.test', '400'), array('index file denied by name', '/idx/', 'a.test', '403'), array('script', '/admin/p.php', 'a.test', '401'),
		array('script denied by name', '/tool.php', 'a.test', '403'), array('rewritten to a protected file', '/go', 'a.test', '401'),
		array('unknown host', '/admin/x.txt', 'other.test', '401'), array('unknown host, open', '/x.txt', 'other.test', '200 PUBLIC'),
	) as $x) pc_row("HTTP/2: $x[0]", $h2($x[1], $x[2]), $x[3]);
	pc_row('HTTP/2: another Host field beside :authority', $h2('/admin/x.txt', 'a.test', '-H "Host: other.test"'), '401');
} else rh_note('no curl with HTTP/2: those rows are left out');

if (getenv('QBIX_PATH_TABLE')) foreach ($GLOBALS['pc_rows'] as $r) printf("%s\t%s\t%s\n", $r[0], $r[1], $r[2]);

// ── The functions themselves, also for the systems this does not run on ──
require_once dirname(__DIR__) . '/src/Q/WebServer.php';
$t = function ($target, $method = 'GET') { $r = Q_WebServer::requestTarget($method, $target); return isset($r['status']) ? $r['status'] : $r['path']; };
foreach (array('/a+b' => '/a+b', '/a%20b' => '/a b', '/a%2Bb' => '/a+b', '/%2561' => '/%61', '/a/../b' => '/b', '//a///b' => '/a/b', '/a/.' => '/a/',
	'/a/..' => '/', '/..' => 400, '/a%00' => 400, 'a' => 400, '' => 400, '?x' => 400, '*' => 400, 'http://h' => '/', 'http://h/%61' => '/a', 'http:///x' => 400,
	'http://u:p@h/' => 400, "/a\tb" => 400) as $in => $out) check("requestTarget $in", $t((string) $in), $out);
check('requestTarget * for OPTIONS', $t('*', 'OPTIONS'), '*');
foreach (array('/admin\\x.txt' => '/admin/x.txt', '/admin./x.txt' => null, '/admin /x.txt' => null, '/x.txt::$DATA' => null, '/a/../b' => '/b', '/..\\x' => null, '/x.txt.' => null) as $in => $out)
	check("on Windows: $in", Q_WebServer::canonicalPath($in, true), $out);

rh_finish('unit-request-path');
