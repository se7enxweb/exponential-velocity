<?php

/**
 * The examples of docs/password-protection.md, and those of docs/migrate-apache.md
 * for what a .htaccess does, each as a running server.
 *
 * The settings are read out of the pages themselves, so an example that stops
 * working, or is changed into one that does not work, fails here.
 *
 *   php tests/unit-password-protection.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('pwdoc');
foreach (array('admin/sub', 'public', 'clients', 'open') as $d) mkdir("$root/$d", 0755, true);
foreach (array('', 'admin/', 'admin/sub/', 'public/', 'clients/', 'open/') as $d) {
	file_put_contents("$root/{$d}index.html", "page $d");
	file_put_contents("$root/{$d}a.txt", "file $d");
}
file_put_contents("$root/admin/who.php", '<?php echo json_encode(array($_SERVER["PHP_AUTH_USER"] ?? null, $_SERVER["PHP_AUTH_PW"] ?? null, isset($_SERVER["HTTP_AUTHORIZATION"]), $_SERVER["REMOTE_USER"] ?? null, $_SERVER["AUTH_TYPE"] ?? null));');
mkdir("$root/old", 0755);
file_put_contents("$root/old/.htaccess", "AuthType Basic\nAuthName Staff\nAuthUserFile $base/.htpasswd\nRequire valid-user\n");
file_put_contents("$root/old/a.txt", 'open');

$users = array(
	'anna' => password_hash('pw', PASSWORD_BCRYPT, array('cost' => 4)),
	'sha' => '{SHA}' . base64_encode(sha1('pw', true)),
	'sha256' => crypt('pw', '$5$rounds=1000$abcdefgh$'),
	'sha512' => crypt('pw', '$6$rounds=1000$abcdefgh$'),
	'plain' => 'pw',
);
if (defined('PASSWORD_ARGON2ID')) $users['argon'] = password_hash('pw', PASSWORD_ARGON2ID);
$apr = trim((string) shell_exec('openssl passwd -apr1 pw 2>/dev/null'));
if (strncmp($apr, '$apr1$', 6) === 0) $users['apr'] = $apr;
$text = '';
foreach ($users as $u => $h) $text .= "$u:$h\n";
foreach (array('.htpasswd', 'admin.htpasswd') as $f) file_put_contents("$base/$f", $text);
file_put_contents("$base/clients.htpasswd", 'carl:' . password_hash('pw', PASSWORD_BCRYPT, array('cost' => 4)) . "\n");

function pw_get($port, $path, $user = null, $method = 'GET')
{
	$s = stream_socket_client("tcp://127.0.0.1:$port", $e, $m, 5);
	stream_set_timeout($s, 8);
	fwrite($s, "$method $path HTTP/1.1\r\nHost: www.example.com\r\nConnection: close\r\n"
		. ($user !== null ? 'Authorization: Basic ' . base64_encode($user) . "\r\n" : '') . "\r\n");
	$r = (string) stream_get_contents($s);
	fclose($s);
	$p = explode("\r\n\r\n", $r, 2);
	return array((int) substr($r, 9, 3), $p[1] ?? '', $p[0]);
}

// ── The examples, out of the page ──
$page = (string) file_get_contents(dirname(__DIR__) . '/docs/password-protection.md');
preg_match_all('/### ([^\n]+)\n\n```json\n(.*?)```/s', $page, $m, PREG_SET_ORDER);
$examples = array();
foreach ($m as $x) {
	$json = json_decode($x[2], true) ?? json_decode('{' . $x[2] . '}', true);
	$auth = $json['access']['auth'] ?? $json['Q']['webserver']['hosts']['www.example.com']['access']['auth'] ?? null;
	foreach ((array) $auth as $i => $a) if (isset($a['userFile'])) $auth[$i]['userFile'] = str_replace('/var/www/example', $base, $a['userFile']);
	$examples[$x[1]] = $auth;
}
// example => path => status without a password, with anna's, with carl's
$want = array(
	'A whole site' => array('/' => array(401, 200, 401), '/open/a.txt' => array(401, 200, 401), '/Q/health' => array(401, 200, 401)),
	'One folder' => array('/' => array(200, 200, 200), '/admin' => array(401, 301, 401), '/admin/' => array(401, 200, 401),
		'/admin/sub/a.txt' => array(401, 200, 401), '/admin/who.php' => array(401, 200, 401), '/old/a.txt' => array(200, 200, 200), '/old/.htaccess' => array(403, 403, 403), '/Q/health' => array(200, 200, 200)),
	'An open folder inside a protected site' => array('/' => array(401, 200, 401), '/public/a.txt' => array(200, 200, 200), '/admin/a.txt' => array(401, 200, 401)),
	'Several folders, each with its own file' => array('/' => array(200, 200, 200), '/admin/a.txt' => array(401, 200, 401), '/clients/a.txt' => array(401, 401, 200)),
);
check('the page has these examples', array_keys($examples), array_keys($want));
foreach ($want as $name => $paths) {
	$port = rh_start(preg_replace('/\W+/', '', $name), array('Q' => array('webserver' => array('hosts' => array(
		'www.example.com' => array('root' => $root, 'access' => array('auth' => $examples[$name])))))), 1);
	foreach ($paths as $path => $codes) {
		foreach (array(null, 'anna:pw', 'carl:pw') as $i => $user) {
			$got = pw_get($port, $path, $user);
			// A folder asked for without its slash is redirected; which code is not the point here.
			if ($codes[$i] === 301 and in_array($got[0], array(301, 302, 308), true)) $got[0] = 301;
			check("$name: $path as " . ($user ?? 'nobody'), $got[0], $codes[$i]);
		}
	}
	if ($name !== 'One folder') continue;
	check('the realm is shown', strpos(pw_get($port, '/admin/')[2], 'Basic realm="Staff"') !== false, true);
	check('what PHP sees', pw_get($port, '/admin/who.php', 'anna:pw')[1], '["anna","pw",true,null,null]');
	check('HEAD', pw_get($port, '/admin/a.txt', null, 'HEAD')[0], 401);
	check('POST', pw_get($port, '/admin/who.php', null, 'POST')[0], 401);
	foreach ($users as $u => $h) {
		check("the form \"$u\"", pw_get($port, '/admin/a.txt', "$u:pw")[0], in_array($u, array('plain', 'argon'), true) ? 401 : 200);
		check("the form \"$u\", a wrong password", pw_get($port, '/admin/a.txt', "$u:no")[0], 401);
	}
	// The file counts from the next request on.
	file_put_contents("$base/.htpasswd", str_replace('anna:', 'berta:', $text));
	check('a removed user', pw_get($port, '/admin/a.txt', 'anna:pw')[0], 401);
	check('an added user', pw_get($port, '/admin/a.txt', 'berta:pw')[0], 200);
	unlink("$base/.htpasswd");
	check('no password file, no password', pw_get($port, '/admin/a.txt')[0], 401);
	check('no password file, a password', pw_get($port, '/admin/a.txt', 'berta:pw')[0], 500);
	file_put_contents("$base/.htpasswd", $text);
}

// ── A .htaccess file has no effect, and the settings that take its place (docs/migrate-apache.md) ──
mkdir("$root/private");
file_put_contents("$root/private/a.txt", 'open');
file_put_contents("$root/index.php", '<?php echo "front:", $_SERVER["REQUEST_URI"];');
file_put_contents("$root/.htaccess", "RewriteEngine On\nRewriteRule ^private/ - [F]\nRewriteRule ^old/(.*)$ /new/\$1 [R=301,L]\n");
foreach (array(1, 0) as $workers) {
	$port = rh_start("htaccess$workers", array('Q' => array('x' => 1)), $workers);
	check("$workers workers: [F] in .htaccess blocks nothing", pw_get($port, '/private/a.txt')[0], 200);
	check("$workers workers: a redirect in .htaccess goes to index.php", pw_get($port, '/old/x')[1], 'front:/old/x');
	check("$workers workers: .htaccess itself", pw_get($port, '/.htaccess')[0], 403);
	check("$workers workers: the front controller needs no rule", pw_get($port, '/clean/address')[1], 'front:/clean/address');
}
$page = (string) file_get_contents(dirname(__DIR__) . '/docs/migrate-apache.md');
$page = substr($page, (int) strpos($page, '### The three common cases'));
$page = substr($page, 0, (int) strpos($page, "\n### ", 5));
preg_match_all('/```json\n(.*?)```/s', $page, $m);
$is = array('front' => array(), 'redirect' => array('/old/x'), 'deny' => array('/private/a.txt'), 'block' => array('/private/a.txt'));
check('the page has these examples', count($m[1]), count($is));
foreach (array_keys($is) as $i => $name) {
	$set = json_decode('{' . $m[1][$i] . '}', true);
	check("$name: is JSON", is_array($set), true);
	$port = rh_start("rule-$name", array('Q' => array('webserver' => array('hosts' => array('www.example.com' => array('root' => $root) + (array) $set)))), 1);
	$old = pw_get($port, '/old/x');
	check("$name: /old/x", $name === 'redirect' ? array($old[0], (bool) preg_match('#^Location: \S*/new/x\r?$#mi', $old[2])) : $old[1],
		$name === 'redirect' ? array(301, true) : 'front:/old/x');
	check("$name: /private/a.txt", pw_get($port, '/private/a.txt')[0], in_array($name, array('deny', 'block'), true) ? 403 : 200);
	check("$name: a clean address", pw_get($port, '/clean/address')[1], 'front:/clean/address');
	check("$name: a file", pw_get($port, '/open/a.txt')[1], 'file open/');
}

rh_finish();
