#!/usr/bin/env php
<?php

/**
 * Q_WebServer_HostRules without a server: access (deny, files, filesMatch,
 * Basic auth on a directory and its subtree, bcrypt, $apr1$, {SHA}), the
 * rewrite subset ([F], [G], redirects, front controller behind !-f/!-d,
 * [OR] conditions, RewriteBase of a subdirectory), DirectoryIndex, and paths
 * that try to step past a rule. tests/host-rules.sh runs the same against a
 * live server.
 *
 *   php tests/unit-host-rules.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer/HostRules.php';

$pass = 0; $fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

$root = sys_get_temp_dir() . '/unit-host-rules-' . getmypid();
@mkdir("$root/admin/deep", 0755, true);
@mkdir("$root/docs", 0755, true);
@mkdir("$root/sub", 0755, true);
file_put_contents("$root/admin/start.html", 'a');
file_put_contents("$root/docs/start.html", 'd');
file_put_contents("$root/plain.txt", 'p');
file_put_contents("$root/sub/real.txt", 'r');
@mkdir("$root/htmlonly", 0755, true);
file_put_contents("$root/htmlonly/index.html", 'h');
$users = "$root.users";
file_put_contents($users, "alice:" . password_hash('s3cret', PASSWORD_BCRYPT) . "\n"
	. "bob:\$apr1\$Ab3dEf9h\$" . "PLACEHOLDER\n" . "carol:{SHA}" . base64_encode(sha1('pw', true)) . "\n");

// Apache MD5: a known pair (htpasswd -nbm, password "hunter2", salt Ab3dEf9h) is checked against openssl when present.
$openssl = trim((string) @shell_exec('openssl passwd -apr1 -salt Ab3dEf9h hunter2 2>/dev/null'));
if (strncmp($openssl, '$apr1$', 6) === 0) {
	check('apr1 matches openssl', Q_WebServer_HostRules::apr1('hunter2', $openssl), $openssl);
	file_put_contents($users, str_replace("\$apr1\$Ab3dEf9h\$PLACEHOLDER", $openssl, (string) file_get_contents($users)));
}

Q_Config::set('Q', 'webserver', 'hosts', 'h.test', array(
	'root' => $root,
	'index' => array('start.html', 'index.php'),
	'access' => array(
		'deny' => array(array('dir' => 'private/'), array('dir' => '', 'files' => '.user.ini'), array('dir' => '', 'filesMatch' => '\.log$')),
		'auth' => array(array('dir' => 'admin/', 'realm' => 'A', 'userFile' => $users)),
	),
	'rewrite' => array(
		array('dir' => '', 'rules' => array(
			array('pattern' => '^var/.*\.php$', 'target' => '-', 'flags' => array('F' => true)),
			array('pattern' => '^gone$', 'target' => '-', 'flags' => array('G' => true)),
			array('pattern' => '^hidden\\.php$', 'target' => '-', 'flags' => array('R' => 404, 'L' => true)),
			array('pattern' => '^app\.php(/(.*)|$)', 'target' => '/$2', 'flags' => array('R' => 301, 'L' => true),
				'conds' => array(array('test' => '%{ENV:REDIRECT_STATUS}', 'pattern' => '^$'))),
			array('pattern' => '^old/(.*)$', 'target' => 'https://n.example/$1', 'flags' => array('R' => 301, 'L' => true)),
			array('pattern' => '.', 'target' => '/index.php', 'flags' => array('L' => true), 'conds' => array(
				array('test' => '%{REQUEST_FILENAME}', 'file' => '-f', 'negate' => true),
				array('test' => '%{REQUEST_FILENAME}', 'file' => '-d', 'negate' => true))),
		)),
		array('dir' => 'sub/', 'base' => '/sub/', 'rules' => array(
			array('pattern' => '^x/(.*)$', 'target' => 'real.txt?k=$1', 'flags' => array('L' => true)),
		)),
	),
));
function req($path, $auth = null, $ua = '')
{
	$p = array('method' => 'GET', 'uri' => $path, 'path' => rawurldecode(explode('?', $path)[0]), 'query' => (string) parse_url('http://x' . $path, PHP_URL_QUERY),
		'headers' => array('host' => 'h.test', 'user-agent' => $ua));
	if ($auth !== null) $p['headers']['authorization'] = 'Basic ' . base64_encode($auth);
	$r = Q_WebServer_HostRules::apply($p);
	return $r === null ? 'pass ' . $p['path'] . ($p['query'] !== '' ? '?' . $p['query'] : '') : $r['status'] . (isset($r['headers']['Location']) ? ' ' . $r['headers']['Location'] : '');
}

check('/admin/ without a password', req('/admin/'), '401');
check('/admin (no slash) without a password', req('/admin'), '401');
check('/admin/deep/x without a password', req('/admin/deep/x'), '401');
check('/admin/ bcrypt right', req('/admin/', 'alice:s3cret'), 'pass /admin/start.html');
check('/admin/ bcrypt wrong', req('/admin/', 'alice:x'), '401');
if (strncmp($openssl, '$apr1$', 6) === 0) {
	check('/admin/ apr1 right', req('/admin/', 'bob:hunter2'), 'pass /admin/start.html');
	check('/admin/ apr1 wrong', req('/admin/', 'bob:hunter3'), '401');
}
check('/admin/ {SHA} right', req('/admin/', 'carol:pw'), 'pass /admin/start.html');
check('/administrator is not /admin/', req('/administrator'), 'pass /index.php');
check('deny dir', req('/private/x'), '403');
check('deny dir via dots', req('/docs/../private/x'), '403');
check('deny dir via encoding', req('/%70rivate/x'), '403');
check('climbing out is refused', req('/../etc/passwd'), '400');
check('files deny', req('/sub/.user.ini'), '403');
check('filesMatch deny', req('/a/b.log'), '403');
check('[F]', req('/var/cache/x.php'), '403');
check('[G]', req('/gone'), '410');
check('external redirect', req('/old/a/b'), '301 https://n.example/a/b');
check('front controller', req('/clean/url'), 'pass /index.php');
check('%{ENV:REDIRECT_STATUS} is empty on the request as asked', req('/app.php/abc'), '301 /abc');
check('existing file', req('/plain.txt'), 'pass /plain.txt');
check('directory index', req('/docs/'), 'pass /docs/start.html');
check('a directory with none of the index list (only index.html) is 403, as Apache without Indexes', req('/htmlonly/'), '403');
check('the same directory without its slash goes on (the server redirects it first)', req('/htmlonly'), 'pass /htmlonly');
check('a file in that directory is served', req('/htmlonly/index.html'), 'pass /htmlonly/index.html');
check('subdirectory rules with RewriteBase', req('/sub/x/7'), 'pass /sub/real.txt?k=7');

// The virtual host's own rules (server context, from vhost.conf): whole URL path, before access and .htaccess.
file_put_contents("$root/e401.html", '<h1>custom 401</h1>');
$h = Q_Config::get('Q', 'webserver', 'hosts', 'h.test', array());
$h['serverRewrite'] = array(
	array('pattern' => '^/\.well-known/acme-challenge/', 'target' => '-', 'flags' => array('L' => true)),
	array('pattern' => '^/moved/(.*)$', 'target' => 'https://n.example/$1', 'flags' => array('R' => 301, 'L' => true)),
	array('pattern' => '^/(.*)$', 'target' => 'https://other.example/$1', 'flags' => array('R' => 301, 'L' => true),
		'conds' => array(array('test' => '%{HTTP_HOST}', 'pattern' => '^nothere\.example$', 'nocase' => true))),
	array('pattern' => '^/inside/(.*)$', 'target' => '/docs/$1', 'flags' => array('L' => true)),
);
$h['errorDocuments'] = array('401' => "$root/e401.html", '403' => "$root/missing.html");
Q_Config::set('Q', 'webserver', 'hosts', 'h.test', $h);
check('server rule redirect, before the password', req('/moved/admin/x'), '301 https://n.example/admin/x');
check('server rule [L] with "-" goes on to the directory rules', req('/.well-known/acme-challenge/t'), 'pass /index.php');
check('server rule whose condition fails does nothing', req('/plain.txt'), 'pass /plain.txt');
check('server rule internal rewrite, then the directory index', req('/inside/'), 'pass /docs/start.html');
check('server rule internal rewrite still meets the password', req('/inside/../admin/'), '401');
$p = array('method' => 'GET', 'uri' => '/admin/', 'path' => '/admin/', 'query' => '', 'headers' => array('host' => 'h.test'));
$r = Q_WebServer_HostRules::apply($p);
check('401 sends the host\'s error document', $r['body'] ?? null, '<h1>custom 401</h1>');
check('401 keeps its realm with an error document', $r['headers']['WWW-Authenticate'] ?? null, 'Basic realm="A"');
$p = array('method' => 'GET', 'uri' => '/private/x', 'path' => '/private/x', 'query' => '', 'headers' => array('host' => 'h.test'));
$r = Q_WebServer_HostRules::apply($p);
check('a missing error document falls back to the plain text', $r['body'] ?? null, "403 Forbidden\n");
@unlink("$root/e401.html");

// SymLinksIfOwnerMatch: a link out of the root counts when it has its target's owner.
if (!class_exists('Q_WebServer', false)) require_once __DIR__ . '/../src/Q/WebServer.php';
$outside = "$root.outside";
@mkdir($outside, 0755);
file_put_contents("$outside/x.php", '<?php');
@symlink("$outside/x.php", "$root/linked.php");
check('a link with its target\'s owner is followed', Q_WebServer::linksOwnerMatch($root, "$root/linked.php"), true);
check('a path that climbs is not', Q_WebServer::linksOwnerMatch($root, "$root/../x"), false);
// A static file arrives at insideRoot() resolved (realpath): the link it came through is asked from resolveStatic()'s record.
$rs = new ReflectionMethod('Q_WebServer', 'resolveStatic');
$rs->setAccessible(true);
$rp = new ReflectionProperty('Q_WebServer', 'rootDir');
$rp->setAccessible(true);
$oldRoot = $rp->getValue();
$rp->setValue(null, $root . '/');
file_put_contents("$outside/x.ico", 'ico');
// (Only where a link can be made: Windows runners without the privilege for one skip it.)
if (DIRECTORY_SEPARATOR === '/' and @symlink("$outside/x.ico", "$root/linked.ico")) {
	$resolved = $rs->invoke(null, '/linked.ico');
	$oldCurrent = Q_WebServer_HostRules::$current;
	Q_WebServer_HostRules::$current = array('followSymlinks' => 'ifOwnerMatch');
	check('a static file reached through a link with its target\'s owner is inside the root', Q_WebServer::insideRoot($resolved), true);
	Q_WebServer_HostRules::$current = array('followSymlinks' => false);
	check('... and not without SymLinksIfOwnerMatch', Q_WebServer::insideRoot($resolved), false);
	Q_WebServer_HostRules::$current = $oldCurrent;
}
$rp->setValue(null, $oldRoot);
@unlink("$root/linked.ico");
@unlink("$outside/x.ico");
if (function_exists('posix_getuid') and posix_getuid() === 0 and @lchown("$root/linked.php", 65534)) {
	check('a link owned by another user is not followed', Q_WebServer::linksOwnerMatch($root, "$root/linked.php"), false);
}
@unlink("$root/linked.php");
@unlink("$outside/x.php");
@rmdir($outside);

check('[R=404] with - answers 404 (the script it hides never runs)', req('/hidden.php'), '404');

// The response cache keys by the path asked for, not the one a rule rewrote it to: two pages of a front-controller
// host must never share an entry.
require_once __DIR__ . '/../src/Q/WebServer/Cache.php';
$pa = array('method' => 'GET', 'uri' => '/clean/url', 'path' => '/clean/url', 'query' => '', 'headers' => array('host' => 'h.test'));
$pb = array('method' => 'GET', 'uri' => '/other/page', 'path' => '/other/page', 'query' => '', 'headers' => array('host' => 'h.test'));
Q_WebServer_HostRules::apply($pa);
Q_WebServer_HostRules::apply($pb);
check('rewritten to the front controller', array($pa['path'], $pb['path']), array('/index.php', '/index.php'));
check('the path asked for is kept', array($pa['_askedPath'], $pb['_askedPath']), array('/clean/url', '/other/page'));
check('two pages, two cache keys', Q_WebServer_Cache::cacheKey($pa) !== Q_WebServer_Cache::cacheKey($pb), true);

// [E=NAME:value] and %{ENV:NAME}; RewriteMap lookups (txt and int:unescape), as exponential.earth and se7enx.com use them
Q_Config::set('Q', 'webserver', 'hosts', 'h.test', array('root' => $root,
	'maps' => array('twin' => array('type' => 'txt', 'map' => array('pid-1' => 'https://s.test/one')),
		'unescape' => array('type' => 'int', 'fn' => 'unescape')),
	'serverRewrite' => array(
		array('pattern' => '^', 'target' => '-', 'flags' => array('E' => array('TWIN' => 'p.test')),
			'conds' => array(array('test' => '%{HTTP_HOST}', 'pattern' => '^h\.test$', 'nocase' => true, 'or' => false))),
		array('pattern' => '^/twin(/.*)$', 'target' => 'https://%{ENV:TWIN}$1', 'flags' => array('R' => 301, 'L' => true),
			'conds' => array(array('test' => '%{ENV:TWIN}', 'pattern' => '.', 'nocase' => false, 'or' => false))),
		array('pattern' => '^/cart\.php$', 'target' => '${twin:%1|https://s.test/}?', 'flags' => array('R' => 301, 'L' => true),
			'conds' => array(array('test' => '%{QUERY_STRING}', 'pattern' => '(?:^|&)a=(pid-\d+)', 'nocase' => false, 'or' => false))),
		array('pattern' => '^/u$', 'target' => '/v?${unescape:%{QUERY_STRING}}', 'flags' => array('R' => 302, 'L' => true)),
	)));
check('[E=] then %{ENV:} in a later rule', req('/twin/x/y'), '301 https://p.test/x/y');
check('RewriteMap txt: found', req('/cart.php?a=pid-1'), '301 https://s.test/one');
check('RewriteMap txt: the default', req('/cart.php?a=pid-9'), '301 https://s.test/');
check('RewriteMap int:unescape', req('/u?q%3D1%26b%3D2'), '302 /v?q=1&b=2');
Q_Config::set('Q', 'webserver', 'hosts', 'h.test', array('root' => $root, 'serverRewrite' => array(
	array('pattern' => '^', 'target' => 'https://e.test%1', 'flags' => array('R' => 301, 'L' => true, 'NE' => true),
		'conds' => array(array('test' => '%{THE_REQUEST}', 'pattern' => '^[A-Z]+\\s+(/[^\\s?]*)', 'nocase' => false, 'or' => false))))));
check('%{THE_REQUEST}: the raw path of the request line', req('/a%20b/c?x=1'), '301 https://e.test/a%20b/c?x=1');

// A wildcard entry ("*.w.test", as Plesk writes a wildcard subdomain's ServerAlias) answers every name below it,
// the most specific first; the bare name, and a name it does not stand above, get nothing from it.
Q_Config::set('Q', 'webserver', 'hosts', '*.w.test', array('root' => $root, 'rewrite' => array(array('dir' => '', 'rules' => array(
	array('pattern' => '^var/([^/]+/)?cache/public/.*', 'target' => 'index_cluster.php', 'flags' => array('L' => true)))))));
Q_Config::set('Q', 'webserver', 'hosts', '*.deep.w.test', array('root' => $root, 'rewrite' => array(array('dir' => '', 'rules' => array(
	array('pattern' => '^x$', 'target' => '-', 'flags' => array('G' => true)))))));
check('wildcard: one level', Q_WebServer_HostRules::entryName('shop.w.test'), '*.w.test');
check('wildcard: two levels', Q_WebServer_HostRules::entryName('a.b.w.test'), '*.w.test');
check('wildcard: the most specific', Q_WebServer_HostRules::entryName('a.deep.w.test'), '*.deep.w.test');
check('wildcard: own entry first', Q_WebServer_HostRules::entryName('h.test'), 'h.test');
check('wildcard: not the bare name', Q_WebServer_HostRules::entryName('w.test'), null);
check('wildcard: not another domain', Q_WebServer_HostRules::entryName('shop.xw.test'), null);
$p = array('method' => 'GET', 'uri' => '/var/site/cache/public/s.css', 'path' => '/var/site/cache/public/s.css', 'query' => '',
	'headers' => array('host' => 'app.w.test:443'));
Q_WebServer_HostRules::apply($p);
check('wildcard: the rules of the entry apply', $p['path'], '/index_cluster.php');

// Apache takes name:hash and ignores the rest of the line after a further colon
$more = "$root.users-more";
$bcrypt = password_hash('s3cret', PASSWORD_BCRYPT);
$sha = '{SHA}' . base64_encode(sha1('pw', true));
file_put_contents($more, "dora:$bcrypt:\nerin:$sha:Erin Example:note\r\nfred:$bcrypt\n# gina:$bcrypt\nnobody:\n");
$read = Q_WebServer_HostRules::users($more);
check('user file: a colon after the hash', $read['dora'] ?? null, $bcrypt);
check('user file: fields after the hash', $read['erin'] ?? null, $sha);
check('user file: a plain line as before', $read['fred'] ?? null, $bcrypt);
check('user file: a comment names nobody', array_keys((array) $read), array('dora', 'erin', 'fred', 'nobody'));
check('user file: the password fits', Q_WebServer_HostRules::verify('s3cret', $read['dora']), true);
check('user file: another password does not', Q_WebServer_HostRules::verify('s3cret:', $read['dora']), false);
check('user file: an empty hash lets nobody in', Q_WebServer_HostRules::verify('', $read['nobody']), false);
@unlink($more);

array_map('unlink', array_filter((array) glob("$root/*/*/*") + (array) glob("$root/*/*"), 'is_file'));
@unlink($users);
echo ($fail ? 'FAIL' : 'PASS') . ": unit-host-rules, $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
