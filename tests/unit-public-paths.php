<?php
/**
 * A host's own list of what is sent as a file:
 * Q.webserver.hosts.<host>.publicPaths.
 *
 * Without it nothing changes. With it a file whose path matches no pattern
 * goes to the front controller as though it were not there, over HTTP/1.1 and
 * HTTP/2, however the path is written and whatever the method; what the
 * host's rules refuse stays refused; a host without an entry whose files are
 * that site's is held to the same list; and a list with a broken pattern
 * keeps the server from starting.
 *
 * Usage: php tests/unit-public-paths.php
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

$http2 = function_exists('curl_init') && defined('CURL_HTTP_VERSION_2TLS')
	&& (curl_version()['features'] & CURL_VERSION_HTTP2) && function_exists('openssl_pkey_new');
$windows = DIRECTORY_SEPARATOR === '\\';
$base = str_replace('\\', '/', sys_get_temp_dir()) . '/qbix-public-' . getmypid();
$null = $windows ? 'NUL' : '/dev/null';

function freePort()
{
	$s = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
	$name = stream_socket_get_name($s, false);
	fclose($s);
	return (int) substr($name, strrpos($name, ':') + 1);
}

/** HTTP/1.1, the path as written: array(status, body, headers), or null. */
function ask1($port, $host, $path, $method = 'GET', array $headers = array())
{
	$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
	if (!$s) return null;
	stream_set_timeout($s, 20);
	$lines = '';
	foreach ($headers as $n => $v) $lines .= "$n: $v\r\n";
	fwrite($s, "$method $path HTTP/1.1\r\nHost: $host\r\n{$lines}Connection: close\r\n\r\n");
	$raw = (string) stream_get_contents($s);
	fclose($s);
	$split = strpos($raw, "\r\n\r\n");
	if ($split === false or !preg_match('#^HTTP/1\.1 (\d+)#', $raw, $m)) return null;
	return array((int) $m[1], substr($raw, $split + 4), substr($raw, 0, $split));
}

/** HTTP/2 over TLS, the same. */
function ask2($port, $host, $path, $method = 'GET', array $headers = array())
{
	$ch = curl_init("https://$host:$port$path");
	if (defined('CURLOPT_PATH_AS_IS')) curl_setopt($ch, CURLOPT_PATH_AS_IS, true);
	$lines = array();
	foreach ($headers as $n => $v) $lines[] = "$n: $v";
	curl_setopt_array($ch, array(
		CURLOPT_RESOLVE => array("$host:$port:127.0.0.1"),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER => true,
		CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => 0,
		CURLOPT_HTTPHEADER => $lines,
		CURLOPT_NOBODY => $method === 'HEAD',
		CURLOPT_TIMEOUT => 20,
	));
	$raw = curl_exec($ch);
	$version = curl_getinfo($ch, CURLINFO_HTTP_VERSION);
	$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	unset($ch);
	if ($raw === false or $version !== CURL_HTTP_VERSION_2_0) return null;
	return array((int) $status, (string) substr($raw, $size), substr($raw, 0, $size));
}

/** What an answer is: the file, the front controller, or its status. */
function kind($r)
{
	if ($r === null) return 'no answer';
	if (strpos($r[1], 'front controller') !== false) return 'front';
	if (strpos($r[1], 'SECRET') !== false or strpos($r[1], 'design{}') !== false) return 'file';
	return $r[0];
}

$files = array(
	'index.php' => '<?php header("X-Front: 1"); echo "front controller";',
	'design/a.css' => 'design{} ' . str_repeat('/* a line of style */ ', 100),
	'design/closed/b.css' => 'design{} closed',
	'private/secret.txt' => 'SECRET ' . str_repeat('kept text ', 200),
	'private/page.html' => 'SECRET page',
	'raw/x.txt' => 'SECRET raw',
);
foreach ($files as $name => $content) {
	foreach (array('web', 'other') as $site) {
		@mkdir(dirname("$base/$site/$name"), 0700, true);
		file_put_contents("$base/$site/$name", $content);
	}
}
// Precompressed copies beside the files.
foreach (array('design/a.css', 'private/secret.txt') as $name) {
	file_put_contents("$base/web/$name.gz", gzencode($files[$name]));
}
if ($http2) {
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$csr = openssl_csr_new(array('commonName' => 'listed.test'), $key, array('digest_alg' => 'sha256'));
	$crt = openssl_csr_sign($csr, null, $key, 1, array('digest_alg' => 'sha256'));
	openssl_x509_export($crt, $crtPem);
	openssl_pkey_export($key, $keyPem);
	file_put_contents("$base/fullchain.pem", $crtPem);
	file_put_contents("$base/privkey.pem", $keyPem);
}

/** Start a server; array(process, port, TLS port), or the exit status and what it wrote if it ended. */
function start($name, array $hosts, $list = null)
{
	global $base, $http2, $null;
	$port = freePort();
	$tls = freePort();
	$config = array(
		'webserver' => array('hosts' => $hosts),
		'web' => array('cache' => array('enabled' => true, 'dir' => "$base/cache")),
	);
	if ($list !== null) $config['web']['static']['paths'] = $list;
	if ($http2) {
		$config['web'] += array(
			'https' => array('mode' => 'manual', 'port' => $tls, 'cert' => "$base/fullchain.pem",
				'key' => "$base/privkey.pem", 'certsDir' => $base),
			'http2' => array('enabled' => true),
		);
	}
	file_put_contents("$base/$name.json", json_encode(array('Q' => $config)));
	$proc = proc_open(array(PHP_BINARY, __DIR__ . '/../sbin/qbixserver.php', "--config=$base/$name.json",
		"--root=$base/web", "--port=$port", '--workers=2'),
		array(array('file', $null, 'r'), array('file', "$base/$name.log", 'w'), array('file', "$base/$name.log", 'a')), $pipes);
	for ($i = 0; $i < 300; ++$i) {
		$st = proc_get_status($proc);
		if (!$st['running']) return array('ended' => $st['exitcode'], 'log' => (string) file_get_contents("$base/$name.log"));
		$s = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1);
		if ($s) { fclose($s); return array($proc, $port, $tls); }
		usleep(100000);
	}
	proc_terminate($proc);
	return array('ended' => null, 'log' => (string) file_get_contents("$base/$name.log"));
}

function stop($server)
{
	proc_terminate($server[0]);
	for ($i = 0; $i < 100 and proc_get_status($server[0])['running']; ++$i) usleep(100000);
	proc_close($server[0]);
}

// The front controller for what is no file, as a site's own rules have it.
$rewrite = array(array('dir' => '', 'base' => '/', 'rules' => array(
	array('pattern' => '^nice\.css$', 'target' => '/design/a.css', 'flags' => array('L' => true)),
	array('pattern' => '^nice\.txt$', 'target' => '/private/secret.txt', 'flags' => array('L' => true)),
	array('pattern' => '^raw/', 'target' => '-', 'flags' => array('L' => true)),
)));
$access = array('deny' => array(array('dir' => 'design/closed/')));
$site = array('root' => "$base/web", 'index' => array('index.php'), 'access' => $access, 'rewrite' => $rewrite);
$listed = $site + array('publicPaths' => array('^/design/', '#^/favicon\.ico$#i'));
$other = array('root' => "$base/other");

/** Every way in: name => function to ask with, and its port in start()'s answer. */
$ways = array('HTTP/1.1' => array('ask1', 1));
if ($http2) $ways['HTTP/2'] = array('ask2', 2);
else printf("  skip  HTTP/2: needs curl with HTTP/2 and openssl\n");

// --- Without a list nothing changes -------------------------------------------------------------
$off = start('off', array('listed.test' => $site, 'other.test' => $other));
if (isset($off[0])) {
	foreach ($ways as $way => list($ask, $p)) {
		foreach (array('/design/a.css' => 'file', '/private/secret.txt' => 'file', '/private/page.html' => 'file',
			'/nice.txt' => 'file', '/raw/x.txt' => 'file', '/design/closed/b.css' => 403, '/no/such' => 'front') as $path => $want) {
			check("$way, no list: $path", kind($ask($off[$p], 'listed.test', $path)), $want);
		}
	}
	stop($off);
} else check('the server without a list starts', $off, true);
$before = @file_get_contents("$base/cache/.access-lists");

// --- With one ------------------------------------------------------------------------------------
$on = start('on', array('listed.test' => $listed, 'www.listed.test' => 'listed.test',
	'open.test' => $site, 'other.test' => $other));
if (isset($on[0])) {
	check('the response cache starts anew when a host gets a list',
		$before !== @file_get_contents("$base/cache/.access-lists"), true);
	foreach ($ways as $way => list($ask, $p)) {
		$port = $on[$p];
		// The same files by a host with rules of its own and no list: its file is now in the memory cache.
		check("$way: a host without a list, with an entry of its own", kind($ask($port, 'open.test', '/private/secret.txt')), 'file');
		check("$way: ... once more", kind($ask($port, 'open.test', '/private/secret.txt')), 'file');
		check("$way: another site", kind($ask($port, 'other.test', '/private/secret.txt')), 'file');

		foreach (array('listed.test', 'www.listed.test') as $host) {
			foreach (array('/design/a.css' => 'file', '/design/../design/a.css' => 'file', '/nice.css' => 'file',
				'/private/secret.txt' => 'front', '/private/page.html' => 'front', '/nice.txt' => 'front',
				'/raw/x.txt' => 404, '/no/such' => 'front', '/' => 'front', '/design/closed/b.css' => 403) as $path => $want) {
				check("$way, $host: $path", kind($ask($port, $host, $path)), $want);
			}
		}
		// A name with no entry whose files are the listed site's.
		check("$way, a name without an entry: a listed file", kind($ask($port, 'nobody.test', '/design/a.css')), 'file');
		check("$way, a name without an entry: an unlisted file", kind($ask($port, 'nobody.test', '/private/secret.txt')), 'front');

		foreach (array('/private/%73ecret.txt', '/%70rivate/secret.txt', '/private%2fsecret.txt', '//private/secret.txt',
			'/private//secret.txt', '/./private/secret.txt', '/private/./secret.txt', '/design/../private/secret.txt',
			'/design/%2e%2e/private/secret.txt', '/design/..%2fprivate/secret.txt', '/design//../private/secret.txt',
			'/design/..\\private\\secret.txt', '/PRIVATE/secret.txt', '/private/SECRET.TXT', '/DESIGN/../private/secret.txt',
			'/private/secret.txt?design/a.css', '/private/secret.txt.gz', '/private/secret.txt/', '/private/secret.txt%00',
			'/private/page.html?w=10') as $path) {
			$r = $ask($port, 'listed.test', $path);
			check("$way: $path does not lead to the file", $r === null or strpos($r[1], 'SECRET') === false
				and strpos($r[1], "\x1f\x8b") !== 0, true);
		}

		// Methods, conditions and encodings.
		$file = $ask($port, 'listed.test', '/design/a.css', 'HEAD');
		check("$way: HEAD, a listed file", array($file[0], stripos($file[2], 'x-front')), array(200, false));
		$front = $ask($port, 'listed.test', '/private/secret.txt', 'HEAD');
		check("$way: HEAD, an unlisted file is the front controller's", stripos($front[2], 'x-front: 1') !== false, true);
		check("$way: HEAD, and has nothing of the file", stripos($front[2], 'etag') === false
			and stripos($front[2], 'content-length: ' . strlen($files['private/secret.txt'])) === false, true);
		$range = array('Range' => 'bytes=0-7');
		// The part, or the whole file: a server may answer a range with either.
		$r = $ask($port, 'listed.test', '/design/a.css', 'GET', $range);
		check("$way: a range of a listed file", in_array(array($r[0], $r[1]), array(array(206, 'design{}'), array(200, $files['design/a.css'])), true), true);
		$r = $ask($port, 'listed.test', '/private/secret.txt', 'GET', $range);
		check("$way: a range of an unlisted file", strpos($r[1], 'SECRET') === false and strpos($r[2], (string) strlen($files['private/secret.txt'])) === false, true);
		$tag = preg_match('/^etag:\s*(\S.*?)\s*$/im', $ask($port, 'open.test', '/private/secret.txt')[2], $m) ? $m[1] : '"x"';
		$since = array('If-None-Match' => $tag, 'If-Modified-Since' => gmdate('D, d M Y H:i:s', time() + 60) . ' GMT');
		check("$way: the file's own tag on the open host", in_array($ask($port, 'open.test', '/private/secret.txt', 'GET', $since)[0],
			$way === 'HTTP/2' ? array(304, 200) : array(304), true), true);
		check("$way: the file's own tag on the listed host", kind($ask($port, 'listed.test', '/private/secret.txt', 'GET', $since)), 'front');
		$gz = array('Accept-Encoding' => 'gzip');
		$r = $ask($port, 'listed.test', '/design/a.css', 'GET', $gz);
		check("$way: a listed file, compressed", (string) @gzdecode($r[1]), $files['design/a.css']);
		$r = $ask($port, 'listed.test', '/private/secret.txt', 'GET', $gz);
		$body = strpos($r[1], "\x1f\x8b") === 0 ? gzdecode($r[1]) : $r[1];
		check("$way: an unlisted file, compressed", $body, 'front controller');
	}
	stop($on);
} else check('the server with a list starts', $on, true);

// --- With the server's own list as well: both must have the path ---------------------------------
$both = start('both', array('listed.test' => $listed), array('^/private/', '^/design/a'));
if (isset($both[0])) {
	foreach ($ways as $way => list($ask, $p)) {
		check("$way, both lists: in both", kind($ask($both[$p], 'listed.test', '/design/a.css')), 'file');
		check("$way, both lists: in the server's only", kind($ask($both[$p], 'listed.test', '/private/secret.txt')), 'front');
	}
	stop($both);
} else check('the server with both lists starts', $both, true);

// An empty list is a list: no file at all.
$none = start('none', array('listed.test' => array('publicPaths' => array()) + $site));
if (isset($none[0])) {
	check('an empty list sends no file', kind(ask1($none[1], 'listed.test', '/design/a.css')), 'front');
	stop($none);
} else check('the server with an empty list starts', $none, true);

// --- A list that is none --------------------------------------------------------------------------
foreach (array('a pattern that is none' => array('^/design/', '^/(open'), 'an entry that is no text' => array(1),
	'an empty entry' => array(''), 'no list' => '^/design/', 'false' => false,
	'names as keys' => array('design' => '^/design/')) as $what => $value) {
	$r = start('broken', array('listed.test' => array('publicPaths' => $value) + $site));
	if (isset($r[0])) stop($r);
	check("$what: the server does not start", $r['ended'] ?? 'started', 1);
	check("$what: and says where", strpos($r['log'] ?? '', 'Q.webserver.hosts.listed.test.publicPaths') !== false, true);
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../sbin/qbixctl.php')
		. ' configtest --config=' . escapeshellarg("$base/broken.json") . ' 2>&1', $out, $code);
	check("$what: configtest finds it", $code === 1
		and strpos(implode("\n", $out), 'Q.webserver.hosts.listed.test.publicPaths') !== false, true);
	unset($out);
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($base);

printf("%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
