<?php
/**
 * @module Q
 */

/**
 * Per-host access control and URL rules, evaluated by the server process for
 * every request before the cache, a file or a script is looked at: what an
 * Apache server does with a site's .htaccess files (mod_auth_basic,
 * mod_authz_core / mod_access_compat, mod_rewrite, mod_alias, mod_dir), in a
 * declared form a tool can write from them.
 *
 *   "Q": { "webserver": { "hosts": { "example.com": {
 *     "root": "/var/www/example/httpdocs",
 *     "index": ["index.php", "index.html"],
 *     "indexDirs": [ { "dir": "shop/", "index": ["index.html"] } ],
 *     "publicPaths": ["^/design/", "^/favicon\\.ico$"],
 *     "access": {
 *       "deny": [ { "dir": "attachments/" },
 *                 { "dir": "", "files": ".user.ini" },
 *                 { "dir": "", "filesMatch": "\\.(ini|log)$" } ],
 *       "auth": [ { "dir": "admin/", "realm": "Staff", "userFile": "/var/www/example/.htpasswd" } ]
 *     },
 *     "rewrite": [ { "dir": "", "base": "/", "rules": [
 *       { "pattern": "^var/.*\\.php$", "target": "-", "flags": { "F": true } },
 *       { "pattern": "^old/(.*)$", "target": "https://example.com/new/$1", "flags": { "R": 301, "L": true } },
 *       { "pattern": ".", "target": "/index.php", "flags": { "L": true },
 *         "conds": [ { "test": "%{REQUEST_FILENAME}", "file": "-f", "negate": true },
 *                    { "test": "%{REQUEST_FILENAME}", "file": "-d", "negate": true } ] }
 *     ] } ]
 *   } } } }
 *
 * Order, as in Apache: access first (any matching deny is 403; the deepest
 * auth block that covers the path asks for a user from its file), then the
 * rewrite rules of the deepest directory that has any, then the directory
 * index (the deepest "indexDirs" entry, else "index"). A rule without [L] goes on to the rules after it with
 * the new path; "- [L]" serves the path as it is (no front controller); [T=type] types the file served when no
 * internal rewrite follows. A rewrite to another path is run through the rules again (at most
 * ten times), as Apache does with per-directory rules. A user file that
 * cannot be read is never taken as "no password": the request gets 500.
 *
 * "publicPaths", when set, is the whole list of what is sent as a file: a file whose path (after the rules)
 * matches none of its patterns is treated as though it were not there, so the request goes to the front
 * controller. It opens nothing that "access", a rule or the server refuses (Q_WebServer::servedAsFile()).
 *
 * Password formats: bcrypt ($2y$, $2a$, $2b$), Apache MD5 ($apr1$), {SHA},
 * and crypt(); plain text is refused.
 *
 * @class Q_WebServer_HostRules
 * @static
 */
class Q_WebServer_HostRules
{
	/** @var array|null the credentials and hash that matched in this request */
	private static $signedIn = null;

	/** @var array the headers of the request apply() saw last */
	private static $headers = array();

	/** @var array userFile => [mtime, size and inode, users] */
	static $userFiles = array();

	/**
	 * Host aliases in Q.webserver.hosts: an entry that is a string names another host whose entry it shares
	 * ("www.example.com": "example.com"). Resolved once, after the configuration is read: every alias then holds
	 * the same array, which PHP keeps once in memory, so a site with hundreds of names (a Plesk site with its
	 * aliases) costs one copy of its rules instead of one per name. A name of a missing or non-array entry, or a
	 * chain, is dropped (no entry: the host has no rules). Returns how many aliases were resolved.
	 * @method resolveAliases
	 * @static
	 * @return {integer}
	 */
	static function resolveAliases()
	{
		self::$guarded = null;
		$hosts = Q_Config::get('Q', 'webserver', 'hosts', array());
		if (!is_array($hosts)) return 0;
		$n = 0;
		$changed = false;
		foreach ($hosts as $name => $v) {
			if (!is_string($v)) continue;
			$target = strtolower(trim($v));
			if (isset($hosts[$target]) and is_array($hosts[$target])) {
				$hosts[$name] = $hosts[$target];
				$n++;
			} else {
				unset($hosts[$name]);
			}
			$changed = true;
		}
		if ($changed) Q_Config::set('Q', 'webserver', 'hosts', $hosts);
		return $n;
	}

	/** @var array|null what apply() found for this request: the host's publicPaths, or null for no list */
	private static $public = null;

	/** Whether the request apply() saw last is for a site with a list of public paths ("publicPaths"). */
	static function hasPublicPaths()
	{
		return self::$public !== null;
	}

	/**
	 * Whether that list has $path, the path as the site's rules left it, decoded and without dot segments.
	 * @method isPublicPath
	 * @static
	 * @param {string} $path
	 * @return {boolean}
	 */
	static function isPublicPath($path)
	{
		return self::$public === null or Q_WebServer::matchesAny(self::$public, $path);
	}

	/**
	 * What is wrong with the hosts' "publicPaths", one sentence each: something that is no list, or an entry that
	 * is no valid pattern. The server does not start with one (sbin/qbixserver.php), and configtest names it.
	 * @method publicPathProblems
	 * @static
	 * @param {array|null} $hosts Q.webserver.hosts; null for the configuration in use
	 * @return {array}
	 */
	static function publicPathProblems($hosts = null)
	{
		if ($hosts === null) $hosts = Q_Config::get('Q', 'webserver', 'hosts', array());
		$out = array();
		foreach (is_array($hosts) ? $hosts : array() as $name => $hc) {
			if (!is_array($hc) or !isset($hc['publicPaths'])) continue;
			$key = "Q.webserver.hosts.$name.publicPaths";
			$list = $hc['publicPaths'];
			if (!is_array($list) or array_values($list) !== $list) {
				$out[] = "$key must be a list of patterns";
				continue;
			}
			foreach ($list as $pattern) {
				if (is_string($pattern) and $pattern !== '' and @preg_match(Q_WebServer::ensureRegex($pattern), '/') !== false) continue;
				$out[] = "$key: not a valid pattern: " . json_encode($pattern, JSON_UNESCAPED_SLASHES);
			}
		}
		return $out;
	}

	/**
	 * The name of the Q.webserver.hosts entry that answers $host: the host's own entry, or else the most specific
	 * wildcard entry above it ("*.example.com" for "shop.example.com" and "a.b.example.com", as Apache's
	 * ServerAlias *.example.com; "*.b.example.com" before "*.example.com"). A wildcard never answers the bare
	 * name it stands below ("example.com"). Returns null when no entry answers.
	 *
	 * Before, an entry named with a wildcard was never looked up: every host only it covers (a Plesk wildcard
	 * subdomain, whose ServerAlias is *.example.com) ran without the site's rules, so the rewrites that hand
	 * var/cache/public/ and stored images to index_cluster.php never ran and those files answered 404.
	 * @method entryName
	 * @static
	 * @param {string} $host lower case, without a port
	 * @return {string|null}
	 */
	static function entryName($host)
	{
		$host = (string) $host;
		if ($host === '' or !class_exists('Q_Config', false)) return null;
		$hosts = Q_Config::get('Q', 'webserver', 'hosts', null);
		if (!is_array($hosts)) return null;
		if (isset($hosts[$host])) return $host;
		for ($p = strpos($host, '.'); $p !== false and $p < strlen($host) - 1; $p = strpos($host, '.', $p + 1)) {
			$w = '*' . substr($host, $p);
			if (isset($hosts[$w]) and is_array($hosts[$w])) return $w;
		}
		return null;
	}

	/**
	 * Apply the rules of the request's host. $parsed may be changed (an
	 * internal rewrite: path and query). Returns null to go on, or an answer
	 * array('status' =>, 'headers' =>, 'body' =>) to send as it is.
	 * @method apply
	 * @static
	 * @param {array} $parsed
	 * @return {array|null}
	 */
	static function apply(array &$parsed)
	{
		self::$asIs = false;
		self::$forcedType = null;
		self::$signedIn = null;
		self::$public = null;
		self::$headers = (array) ($parsed['headers'] ?? array());
		$host = self::hostName($parsed['headers']['host'] ?? '');
		$name = self::entryName($host);
		$hc = $name === null ? null : Q_Config::get('Q', 'webserver', 'hosts', $name, null);
		self::$current = is_array($hc) ? $hc : null;
		if (isset($hc['publicPaths'])) self::$public = (array) $hc['publicPaths'];
		// What the client asked for, before any rule rewrites 'path': the response cache keys by it.
		if (!isset($parsed['_askedPath'])) $parsed['_askedPath'] = (string) ($parsed['path'] ?? '/');
		// A host without an entry has no rules of its own, but what it is served from may be another host's site.
		if (self::$current === null) return self::sharedRoot($host, (string) ($parsed['path'] ?? '/'), $parsed);
		if (!is_array($hc) or (empty($hc['access']) and empty($hc['rewrite']) and empty($hc['index'])
			and empty($hc['indexDirs']) and empty($hc['serverRewrite']))) return null;
		$root = isset($hc['root']) ? rtrim((string) $hc['root'], '/') : '';
		// The path the server will serve (Q_WebServer::requestTarget()), never one worked out again from the address.
		$asked = (string) ($parsed['path'] ?? '/');
		if ($asked === '') $asked = '/';
		// The virtual host's own rules (Apache: mod_rewrite in server context, from Plesk's vhost.conf or
		// vhost_ssl.conf) come first, before access control and before any .htaccess, as in Apache.
		if (!empty($hc['serverRewrite'])) {
			$r = self::serverRewrite((array) $hc['serverRewrite'], $root, $asked, $parsed);
			if (is_array($r)) return $r;
			if (is_string($r)) {
				$asked = $r;
				$parsed['path'] = $r;
			}
		}
		$rel = self::relPath($asked);
		if ($rel === null) return self::answer(400, 'Bad Request');

		$a = self::access($hc, $rel, $parsed);
		if ($a !== null) return $a;

		for ($round = 0; $round < 10; $round++) {
			// %{ENV:REDIRECT_STATUS}: empty on the request as asked, 200 after an internal rewrite (as Apache).
			$parsed['_rewriteRound'] = $round;
			// A [T=] type is the last round's: Apache's internal redirect is a new request without it (a rule's
			// download path that the next round sends to index.php is index.php's answer, type and all).
			self::$forcedType = null;
			$r = self::rewrite($hc, $root, $rel, $parsed);
			if (is_array($r) and isset($r['status'])) return $r;
			if ($r === null) break;
			// Internal rewrite: the new path goes through access and the rules again.
			$rel = self::relPath('/' . ltrim($r, '/'));
			if ($rel === null) return self::answer(400, 'Bad Request');
			$parsed['path'] = '/' . $rel;
			$a = self::access($hc, $rel, $parsed);
			if ($a !== null) return $a;
		}
		$indexList = self::indexFor($hc, $rel);
		if ($indexList !== array() and $root !== '') {
			$dir = $root . '/' . $rel;
			if ($rel === '' or substr($rel, -1) === '/' or is_dir($dir)) {
				$found = false;
				foreach ($indexList as $idx) {
					$idx = basename((string) $idx);
					if ($idx !== '' and is_file(rtrim($dir, '/') . '/' . $idx)) {
						$parsed['path'] = '/' . ($rel === '' ? '' : rtrim($rel, '/') . '/') . $idx;
						// The index file is judged by its own name too, as in Apache.
						$a = self::judge($parsed['path'], $parsed);
						if ($a !== null) return $a;
						$found = true;
						break;
					}
				}
				// The host's index list is the whole list, as Apache's DirectoryIndex: a directory asked for as
				// one ("/" or ".../") without any of its files is refused (403, Apache without Indexes), never
				// served from the server's own defaults (index.html where the list says only index.php). A
				// directory asked without its slash goes on: the server redirects it to the slash first.
				// Unless the host lists that directory (its "indexes", Apache's Options +Indexes): then the
				// server's listing answers, as mod_autoindex does when no DirectoryIndex file is there
				// (mirror.exponential.se7enx.com on cluster, 2026-11-30: 403 where Apache lists the mirror).
				if (!$found and ($rel === '' or substr($rel, -1) === '/') and is_dir($dir)
					and !Q_WebServer::hostIndexed('/' . $rel, (array) ($hc['indexes'] ?? array()))) {
					return self::answer(403, 'Forbidden');
				}
			}
		}
		return null;
	}

	/** A host as a request names it, as the settings name it: lower case, no port, no dot at the end. */
	static function hostName($host)
	{
		return rtrim(preg_replace('/:\d*$/', '', strtolower(trim((string) $host))), '.');
	}

	/** Whether names that differ only in case are one file here (Windows, macOS). */
	static $foldNames = null;

	/** A path as it is compared: as it is, or in lower case where the file system does not tell the two apart. */
	private static function fold($s)
	{
		if (self::$foldNames === null) self::$foldNames = in_array(PHP_OS_FAMILY, array('Windows', 'Darwin'), true);
		if (!self::$foldNames) return $s;
		if (class_exists('Normalizer', false) and ($n = Normalizer::normalize($s)) !== false) $s = $n;
		return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
	}

	/**
	 * The access rules for a file the server is about to answer with under another name than the one asked for: a
	 * directory's index, or the script before a path ("/tool.php/extra"). Null to go on, or an answer.
	 * @param {string} $path its path below the document root
	 * @param {array|null} [$parsed] the request; by default the one apply() saw last
	 */
	static function judge($path, ?array $parsed = null)
	{
		if ($parsed === null) $parsed = array('headers' => self::$headers);
		if (self::$current === null) return self::sharedRoot(self::hostName($parsed['headers']['host'] ?? ''), $path, $parsed);
		$rel = self::relPath($path);
		return $rel === null ? self::answer(400, 'Bad Request') : self::access(self::$current, $rel, $parsed);
	}

	/** @var array|null list of array(real document root, entry) of the hosts with access rules; see sharedRoot() */
	private static $guarded = null;

	/**
	 * The access rules a host without an entry of its own meets (another name, an address, no Host at all): those of
	 * every host whose document root holds the file. A password or a deny belongs to the files as well as to the
	 * name, as it does in Apache, where it stands in the directory's .htaccess. An entry of its own, with rules or
	 * without, decides for its host alone.
	 */
	private static function sharedRoot($host, $path, array $parsed)
	{
		if (!class_exists('Q_Config', false)) return null;
		$default = class_exists('Q_WebServer', false) ? (string) Q_WebServer::$rootDir : '';
		if (self::$guarded === null) {
			self::$guarded = array();
			foreach ((array) Q_Config::get('Q', 'webserver', 'hosts', array()) as $hc) {
				if (!is_array($hc) or (empty($hc['access']) and !isset($hc['publicPaths']))) continue;
				$root = @realpath(!empty($hc['root']) ? (string) $hc['root'] : $default);
				if ($root === false) continue;
				self::$guarded[md5($root . serialize(array($hc['access'] ?? null, $hc['publicPaths'] ?? null)))] = array(self::slashes($root), $hc);
			}
		}
		if (!self::$guarded) return null;
		// The server's own pages, and the answer a certificate authority asks for, are no files of a site.
		if (strncmp($path, '/Q/', 3) === 0 or strncmp($path, '/.well-known/acme-challenge/', 28) === 0) return null;
		// The root the server will take for this host (applyDomainRoot(), then Q.webserver.domains).
		$root = class_exists('Q_WebServer_Domains') && strncmp($path, '/.well-known/', 13) !== 0
			? Q_WebServer_Domains::resolveRoot($host) : null;
		if ($root === null and $host !== '') $root = Q_Config::get('Q', 'webserver', 'domains', $host, 'root', null);
		$root = @realpath($root === null ? $default : (string) $root);
		if ($root === false) return null;
		// By its name below the root, and by the file it leads to when that is somewhere else.
		$named = self::slashes($root) . $path;
		$files = array($named);
		$real = @realpath($named);
		if ($real !== false and self::slashes($real) !== rtrim($named, '/')) $files[] = self::slashes($real);
		foreach (self::$guarded as list($guard, $hc)) {
			$judged = !isset($hc['publicPaths']);
			foreach ($files as $file) {
				if (!self::under($file, $guard)) continue;
				// Its list of what is sent as a file, for the first name the file has in that site.
				if (!$judged) {
					$judged = true;
					$in = self::relPath(substr($file, strlen($guard)));
					if ($in === null or !Q_WebServer::matchesAny((array) $hc['publicPaths'], '/' . $in)) {
						self::$public = array();
					}
				}
				$rel = self::relPath(substr($file, strlen($guard)));
				$a = $rel === null ? self::answer(400, 'Bad Request') : self::access($hc, $rel, $parsed);
				if ($a !== null) return $a;
			}
		}
		return null;
	}

	/** A directory with forward slashes and none at the end. */
	private static function slashes($dir)
	{
		return rtrim(DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $dir) : $dir, '/');
	}

	/** The path below the document root, dot segments resolved, no leading slash; null if it climbs out. It is decoded already. */
	static function relPath($path)
	{
		$path = (string) $path;
		if (strpos($path, "\0") !== false) return null;
		$out = array();
		$trail = substr($path, -1) === '/';
		foreach (explode('/', $path) as $seg) {
			if ($seg === '' or $seg === '.') continue;
			if ($seg === '..') {
				if (!$out) return null;
				array_pop($out);
				continue;
			}
			$out[] = $seg;
		}
		$rel = implode('/', $out);
		return $rel . ($trail && $rel !== '' ? '/' : '');
	}

	/** Whether $rel is $dir or below it ($dir '' = everything). */
	static function under($rel, $dir)
	{
		$dir = self::fold(trim((string) $dir, '/'));
		if ($dir === '') return true;
		$rel = self::fold(ltrim((string) $rel, '/'));
		return $rel === $dir or strpos($rel, $dir . '/') === 0;
	}

	static function access(array $hc, $rel, array $parsed)
	{
		$ac = isset($hc['access']) && is_array($hc['access']) ? $hc['access'] : array();
		$name = basename(rtrim($rel, '/'));
		foreach ((array) ($ac['deny'] ?? array()) as $d) {
			if (!self::under($rel, $d['dir'] ?? '')) continue;
			if (isset($d['files']) and self::fold((string) $d['files']) !== self::fold($name)) continue;
			if (isset($d['filesMatch']) and !@preg_match('#' . str_replace('#', '\#', $d['filesMatch']) . (self::$foldNames ? '#iu' : '#'), $name)) continue;
			return self::answer(403, 'Forbidden');
		}
		$best = null;
		foreach ((array) ($ac['auth'] ?? array()) as $au) {
			$dir = trim((string) ($au['dir'] ?? ''), '/');
			if (!self::under($rel, $dir)) continue;
			if ($best === null or strlen($dir) >= strlen(trim((string) $best['dir'], '/'))) $best = $au + array('dir' => '');
		}
		if ($best === null or !empty($best['off'])) return null;
		$realm = str_replace('"', '', (string) ($best['realm'] ?? 'Restricted'));
		$ask = self::answer(401, 'Unauthorized');
		$ask['headers']['WWW-Authenticate'] = 'Basic realm="' . $realm . '"';
		$h = (string) ($parsed['headers']['authorization'] ?? '');
		if (stripos($h, 'basic ') !== 0) return $ask;
		$pair = base64_decode(trim(substr($h, 6)), true);
		if ($pair === false or strpos($pair, ':') === false) return $ask;
		list($user, $pass) = explode(':', $pair, 2);
		$users = self::users((string) ($best['userFile'] ?? ''));
		if ($users === null) {
			if (class_exists('Q_WebServer_Log', false)) Q_WebServer_Log::error('access: cannot read user file ' . ($best['userFile'] ?? ''));
			return self::answer(500, 'Internal Server Error');
		}
		if (!isset($users[$user])) return $ask;
		// Checked once in a request, however many of its paths are judged: a bcrypt check is slow on purpose.
		if (self::$signedIn === array($h, $users[$user])) return null;
		if (!self::verify($pass, $users[$user])) return $ask;
		self::$signedIn = array($h, $users[$user]);
		return null;
	}

	/** user => hash, or null when the file cannot be read. */
	static function users($file)
	{
		// Read, not asked with is_readable(): under the compat file wrapper PHP
		// answers is_readable() from the mode bits of the wrapper's stat, so a
		// file the server may read through its access list or a further group
		// (setfacl u:nag:r /etc/nagios/passwd, root:apache 0640) was taken for
		// unreadable and every request with a password answered 500.
		if ($file === '') return null;
		// Asked of the disk each time: under the compat file wrapper a remembered answer kept a removed user's
		// password working for some seconds. Size and inode too, for two changes within one second.
		if (class_exists('Q_WebServer_CompatFileWrapper', false)) Q_WebServer_CompatFileWrapper::forgetPath($file);
		clearstatcache(true, $file);
		$st = @stat($file);
		$mt = $st ? $st['mtime'] . ' ' . $st['size'] . ' ' . $st['ino'] : false;
		if (isset(self::$userFiles[$file]) and self::$userFiles[$file][0] === $mt) return self::$userFiles[$file][1];
		$text = @file_get_contents($file);
		if ($text === false) return null;
		$users = array();
		foreach (preg_split('/\r?\n/', $text) as $line) {
			$line = trim($line);
			if ($line === '' or $line[0] === '#' or strpos($line, ':') === false) continue;
			// name:hash, and whatever follows a further colon is not part of the hash: Apache reads the line that way
			// (a comment or a real name after the hash), and no hash format has a colon.
			list($u, $hash) = explode(':', $line, 3);
			$users[$u] = $hash;
		}
		self::$userFiles[$file] = array($mt, $users);
		return $users;
	}

	static function verify($pass, $hash)
	{
		if (preg_match('/^\$2[aby]\$/', $hash)) return password_verify($pass, $hash);
		if (strncmp($hash, '$apr1$', 6) === 0) return hash_equals($hash, self::apr1($pass, $hash));
		if (strncmp($hash, '{SHA}', 5) === 0) return hash_equals($hash, '{SHA}' . base64_encode(sha1($pass, true)));
		if (preg_match('/^\$[156]\$/', $hash) or strlen($hash) === 13) {
			$c = crypt($pass, $hash);
			return is_string($c) and strlen($c) > 12 and hash_equals($hash, $c);
		}
		return false;
	}

	/** Apache's MD5 ($apr1$salt$hash). */
	static function apr1($pass, $hash)
	{
		$salt = substr(explode('$', $hash)[2] ?? '', 0, 8);
		$len = strlen($pass);
		$text = $pass . '$apr1$' . $salt;
		$bin = md5($pass . $salt . $pass, true);
		for ($i = $len; $i > 0; $i -= 16) $text .= substr($bin, 0, min(16, $i));
		for ($i = $len; $i > 0; $i >>= 1) $text .= ($i & 1) ? chr(0) : $pass[0];
		$bin = md5($text, true);
		for ($i = 0; $i < 1000; $i++) {
			$new = ($i & 1) ? $pass : $bin;
			if ($i % 3) $new .= $salt;
			if ($i % 7) $new .= $pass;
			$new .= ($i & 1) ? $bin : $pass;
			$bin = md5($new, true);
		}
		$tmp = '';
		foreach (array(array(0, 6, 12), array(1, 7, 13), array(2, 8, 14), array(3, 9, 15), array(4, 10, 5)) as $t) {
			$tmp .= self::to64((ord($bin[$t[0]]) << 16) | (ord($bin[$t[1]]) << 8) | ord($bin[$t[2]]), 4);
		}
		$tmp .= self::to64(ord($bin[11]), 2);
		return '$apr1$' . $salt . '$' . $tmp;
	}

	private static function to64($v, $n)
	{
		$itoa = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
		$s = '';
		while (--$n >= 0) { $s .= $itoa[$v & 0x3f]; $v >>= 6; }
		return $s;
	}

	/**
	 * The rules of the deepest directory with any. Returns null (no rewrite),
	 * a new path (internal rewrite) or an answer array.
	 */
	static function rewrite(array $hc, $root, $rel, array &$parsed)
	{
		$set = null;
		foreach ((array) ($hc['rewrite'] ?? array()) as $s) {
			$dir = trim((string) ($s['dir'] ?? ''), '/');
			if (!self::under($rel, $dir)) continue;
			if ($set === null or strlen($dir) > strlen(trim((string) $set['dir'], '/'))) $set = $s + array('dir' => '');
		}
		if ($set === null) return null;
		$dir = trim((string) $set['dir'], '/');
		$local = $dir === '' ? $rel : (string) substr($rel, strlen($dir) + 1);
		$base = isset($set['base']) ? '/' . trim((string) $set['base'], '/') : '/' . $dir;
		// A substitution without [L] (or [END]) goes on to the rules after it, which see the new path, as Apache's
		// per-directory rules do (basic.demo.ezpublish.one: "RewriteRule !\.(ico|png|...)$ index.php" before the
		// rules of other host names). The last such path is the rewrite when no later rule ends the round.
		$asked = $rel;
		$changed = null;
		foreach ((array) ($set['rules'] ?? array()) as $rule) {
			$flags = (array) ($rule['flags'] ?? array());
			$re = '#' . str_replace('#', '\#', (string) $rule['pattern']) . '#' . (!empty($flags['NC']) ? 'i' : '');
			$neg = !empty($rule['negate']);
			$hit = @preg_match($re, $local, $m);
			if ($hit === false) continue;
			if ((bool) $hit === $neg) continue;
			if ($neg) $m = array($local);
			$cm = array();
			if (!self::conds((array) ($rule['conds'] ?? array()), $root, $rel, $parsed, $m, $cm)) continue;
			self::setEnv($flags, $m, $cm, $parsed, $root, $rel);
			// [T=type]: the file this request ends up serving goes out with that Content-Type (Apache's
			// mod_rewrite forced type; site.basic.alpha.se7enx.com's ezfilemanager downloads).
			if (isset($flags['T']) and is_string($flags['T']) and $flags['T'] !== '') self::$forcedType = $flags['T'];
			$target = (string) ($rule['target'] ?? '-');
			if (!empty($flags['F'])) return self::answer(403, 'Forbidden');
			if (!empty($flags['G'])) return self::answer(410, 'Gone');
			// [R=4xx/5xx]: Apache drops the substitution and answers that status (`RewriteRule x - [R=404,L]`, the
			// usual way to hide a file). Taken as "no redirect" before, the request went on: a script it was
			// meant to hide ran.
			if (!empty($flags['R']) and (int) $flags['R'] >= 400 and (int) $flags['R'] <= 599) {
				return self::answer((int) $flags['R'], self::reason((int) $flags['R']));
			}
			if ($target === '-') {
				if (!empty($flags['L']) or !empty($flags['END'])) {
					if ($changed !== null) return trim($changed, '/') === trim($asked, '/') ? null : $changed;
					// Ended without a substitution: the path as asked, a missing file 404 (no front controller).
					self::$asIs = true;
					return null;
				}
				continue;
			}
			$sub = self::expand($target, $m, $cm, $parsed, $root, $rel);
			$q = '';
			if (($p = strpos($sub, '?')) !== false) {
				$q = (string) substr($sub, $p + 1);
				$sub = substr($sub, 0, $p);
				if (!empty($flags['QSA']) and (string) ($parsed['query'] ?? '') !== '') $q .= ($q === '' ? '' : '&') . $parsed['query'];
			} else {
				$q = (string) ($parsed['query'] ?? '');
			}
			$abs = (bool) preg_match('#^https?://#i', $sub);
			if (!empty($flags['R']) or $abs) {
				$code = !empty($flags['R']) && (int) $flags['R'] >= 300 ? (int) $flags['R'] : 302;
				$loc = $abs ? $sub : rtrim($base, '/') . '/' . ltrim($sub, '/');
				if (!$abs and $sub !== '' and $sub[0] === '/') $loc = $sub;
				if ($q !== '') $loc .= '?' . $q;
				return array('status' => $code, 'headers' => array('Location' => $loc, 'Content-Type' => 'text/html; charset=utf-8'),
					'body' => '<a href="' . htmlspecialchars($loc, ENT_QUOTES) . '">Moved</a>');
			}
			$parsed['query'] = $q;
			$newPath = ($sub !== '' and $sub[0] === '/') ? $sub : rtrim($base, '/') . '/' . $sub;
			if (empty($flags['L']) and empty($flags['END'])) {
				$next = self::relPath($newPath);
				if ($next === null) return self::answer(400, 'Bad Request');
				$changed = $newPath;
				$rel = $next;
				$local = $dir === '' ? $rel : (self::under($rel, $dir) ? (string) substr($rel, strlen($dir) + 1) : $rel);
				continue;
			}
			if (trim($newPath, '/') === trim($asked, '/')) return null;   // same path: nothing more to do
			return $newPath;
		}
		if ($changed !== null and trim($changed, '/') !== trim($asked, '/')) return $changed;
		return null;
	}

	/** RewriteCond chain with [OR]; $cm gets the last matching condition's groups (%1 ...). */
	static function conds(array $conds, $root, $rel, array $parsed, array $m, &$cm)
	{
		$result = true;
		$orOpen = false;
		$orHit = false;
		foreach ($conds as $c) {
			$val = self::expand((string) $c['test'], $m, $cm, $parsed, $root, $rel);
			$ok = false;
			$groups = array();
			if (!empty($c['file'])) {
				$ok = $c['file'] === '-f' ? is_file($val) : ($c['file'] === '-d' ? is_dir($val) : ($c['file'] === '-s' ? (is_file($val) && filesize($val) > 0) : file_exists($val)));
			} else {
				$re = '#' . str_replace('#', '\#', (string) $c['pattern']) . '#' . (!empty($c['nocase']) ? 'i' : '');
				$ok = (bool) @preg_match($re, $val, $groups);
			}
			if (!empty($c['negate'])) $ok = !$ok;
			if ($ok and $groups) $cm = $groups;
			if (!empty($c['or'])) {
				$orOpen = true;
				$orHit = $orHit || $ok;
				continue;
			}
			if ($orOpen) {
				$ok = $orHit || $ok;
				$orOpen = false;
				$orHit = false;
			}
			$result = $result && $ok;
			if (!$result) return false;
		}
		if ($orOpen) $result = $result && $orHit;
		return $result;
	}

	/**
	 * [E=NAME:value] of a matching rule (Apache's mod_rewrite environment variables): kept with the request for
	 * the conditions and substitutions of the rules after it (%{ENV:NAME}).
	 */
	static function setEnv(array $flags, array $m, array $cm, array &$parsed, $root, $rel)
	{
		if (empty($flags['E']) or !is_array($flags['E'])) return;
		foreach ($flags['E'] as $name => $value) {
			$parsed['_env'][(string) $name] = self::expand((string) $value, $m, $cm, $parsed, $root, $rel);
		}
	}

	/**
	 * A RewriteMap lookup ${map:key|default} of the request's host (Q.webserver.hosts.<host>.maps):
	 * {"type": "txt", "map": {"key": "value"}} (a txt: map, read by the configuration's writer) or
	 * {"type": "int", "fn": "unescape|escape|tolower|toupper"}. An unknown map answers the default, as Apache's
	 * lookup that finds nothing.
	 */
	static function mapLookup($name, $key, $default)
	{
		$map = self::$current['maps'][$name] ?? null;
		if (!is_array($map)) return $default;
		if (($map['type'] ?? '') === 'int') {
			switch ($map['fn'] ?? '') {
				case 'unescape': return rawurldecode($key);
				case 'escape': return rawurlencode($key);
				case 'tolower': return strtolower($key);
				case 'toupper': return strtoupper($key);
			}
			return $default;
		}
		$v = $map['map'][$key] ?? null;
		return $v === null ? $default : (string) $v;
	}

	/** $n, %n, %{ENV:NAME}, ${map:key|default} and the %{VAR} this engine knows. */
	static function expand($s, array $m, array $cm, array $parsed, $root, $rel)
	{
		$h = (array) ($parsed['headers'] ?? array());
		$https = !empty($parsed['_https']) || strtolower((string) ($h['x-forwarded-proto'] ?? '')) === 'https';
		$vars = array(
			'REQUEST_FILENAME' => $root . '/' . $rel,
			'REQUEST_URI' => (string) ($parsed['path'] ?? '/'),
			'QUERY_STRING' => (string) ($parsed['query'] ?? ''),
			'HTTP_HOST' => (string) ($h['host'] ?? ''),
			'HTTP_USER_AGENT' => (string) ($h['user-agent'] ?? ''),
			'HTTP_REFERER' => (string) ($h['referer'] ?? ''),
			'HTTP_COOKIE' => (string) ($h['cookie'] ?? ''),
			'REQUEST_METHOD' => (string) ($parsed['method'] ?? 'GET'),
			'HTTPS' => $https ? 'on' : 'off',
			'DOCUMENT_ROOT' => $root,
			// The request line as the client sent it (the raw path, before any decoding or rewrite).
			'THE_REQUEST' => (string) ($parsed['method'] ?? 'GET') . ' ' . (string) ($parsed['uri'] ?? ($parsed['path'] ?? '/'))
				. ' HTTP/' . (string) ($parsed['httpVersion'] ?? '1.1'),
		);
		$env = (array) ($parsed['_env'] ?? array());
		$env['REDIRECT_STATUS'] = empty($parsed['_rewriteRound']) ? '' : '200';
		// One pass, as Apache expands a substitution: what a variable brings in (a query string with %3D ...) is
		// never read again as a back-reference.
		$s = preg_replace_callback('/%\{ENV:([A-Za-z0-9_]+)\}|%\{HTTP:([A-Za-z0-9-]+)\}|%\{([A-Z_]+)\}|\$(\d)|%(\d)/',
			function ($x) use ($env, $h, $vars, $m, $cm) {
				if (isset($x[1]) and $x[1] !== '') return (string) ($env[$x[1]] ?? '');
				if (isset($x[2]) and $x[2] !== '') return (string) ($h[strtolower($x[2])] ?? '');
				if (isset($x[3]) and $x[3] !== '') return (string) ($vars[$x[3]] ?? '');
				if (isset($x[4]) and $x[4] !== '') return (string) ($m[(int) $x[4]] ?? '');
				return (string) ($cm[(int) $x[5]] ?? '');
			}, $s);
		// RewriteMap lookups last, with their keys already expanded (Apache: ${map:%{QUERY_STRING}}, ${map:kb-$1|-}).
		if (strpos($s, '${') !== false) {
			$s = preg_replace_callback('/\$\{([A-Za-z0-9_-]+):([^|}]*)(?:\|([^}]*))?\}/', function ($x) {
				return self::mapLookup($x[1], $x[2], isset($x[3]) ? $x[3] : '');
			}, $s);
		}
		return $s;
	}

	/** The current request's host entry (set by apply()), for its error documents. */
	static $current = null;

	/**
	 * Set by apply() for the current request: a per-directory rule "RewriteRule <pattern> - [L]" ended the rules
	 * without a substitution, so the path is served as it is, as Apache does: a file that is not there is 404,
	 * never the front controller (edit.vincent.portfolio.se7enx.com: "RewriteRule ^robots\.txt - [L]" with no
	 * robots.txt is 404 on Apache and was index.php here).
	 */
	static $asIs = false;

	/** Set by apply() for the current request: the Content-Type a matching rule's [T=type] gives the file served. */
	static $forcedType = null;

	/** Marker for tools that write rules: per-directory rules without [L] go on to the rules after them. */
	static function chainsRules()
	{
		return true;
	}

	/**
	 * The index list of the deepest directory with its own DirectoryIndex ("indexDirs": [{"dir": "sub/",
	 * "index": [...]}]), else the host's "index". A directory's .htaccess DirectoryIndex covers it and every
	 * directory below, as in Apache (sub-sites in folders of a parent site's document root).
	 */
	static function indexFor(array $hc, $rel)
	{
		$best = null;
		$len = -1;
		foreach ((array) ($hc['indexDirs'] ?? array()) as $e) {
			if (!is_array($e) or !isset($e['index'])) continue;
			$dir = trim((string) ($e['dir'] ?? ''), '/');
			if (!self::under(trim((string) $rel, '/'), $dir) or strlen($dir) <= $len) continue;
			$best = (array) $e['index'];
			$len = strlen($dir);
		}
		return $best !== null ? $best : (array) ($hc['index'] ?? array());
	}

	/**
	 * An answer of the server's own: the host's error document for that status when it names one
	 * (Q.webserver.hosts.<host>.errorDocuments: {"401": "/var/www/vhosts/example.com/error_docs/unauthorized.html"},
	 * what Apache's ErrorDocument sends), else a short plain text.
	 */
	static function answer($status, $text)
	{
		$doc = self::errorDocument($status);
		if ($doc !== null) {
			return array('status' => $status, 'headers' => array('Content-Type' => 'text/html'), 'body' => $doc);
		}
		return array('status' => $status, 'headers' => array('Content-Type' => 'text/plain; charset=utf-8'), 'body' => "$status $text\n");
	}

	/** The reason phrase of an HTTP status this class answers with. */
	static function reason($status)
	{
		$r = array(400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
			410 => 'Gone', 429 => 'Too Many Requests', 500 => 'Internal Server Error', 501 => 'Not Implemented', 503 => 'Service Unavailable');
		return $r[(int) $status] ?? 'Error';
	}

	/** The body of the current host's error document for $status, or null. */
	static function errorDocument($status)
	{
		$docs = is_array(self::$current) ? (self::$current['errorDocuments'] ?? null) : null;
		if (!is_array($docs)) return null;
		$file = $docs[(string) (int) $status] ?? null;
		if (!is_string($file) or $file === '' or !is_file($file)) return null;
		$body = @file_get_contents($file);
		return $body === false ? null : $body;
	}

	/**
	 * The virtual host's rules (Apache's mod_rewrite in server context): each pattern is matched against the whole
	 * URL path, leading slash included. Returns null (nothing changed), a new path (internal rewrite, which then
	 * goes through access control and the per-directory rules) or an answer array.
	 */
	static function serverRewrite(array $rules, $root, $path, array &$parsed)
	{
		$rel = (string) self::relPath($path);
		foreach ($rules as $rule) {
			$flags = (array) ($rule['flags'] ?? array());
			$re = '#' . str_replace('#', '\#', (string) $rule['pattern']) . '#' . (!empty($flags['NC']) ? 'i' : '');
			$neg = !empty($rule['negate']);
			$hit = @preg_match($re, $path, $m);
			if ($hit === false) continue;
			if ((bool) $hit === $neg) continue;
			if ($neg) $m = array($path);
			$cm = array();
			if (!self::conds((array) ($rule['conds'] ?? array()), $root, $rel, $parsed, $m, $cm)) continue;
			self::setEnv($flags, $m, $cm, $parsed, $root, $rel);
			$target = (string) ($rule['target'] ?? '-');
			if (!empty($flags['F'])) return self::answer(403, 'Forbidden');
			if (!empty($flags['G'])) return self::answer(410, 'Gone');
			// [R=4xx/5xx]: Apache drops the substitution and answers that status (`RewriteRule x - [R=404,L]`, the
			// usual way to hide a file). Taken as "no redirect" before, the request went on: a script it was
			// meant to hide ran.
			if (!empty($flags['R']) and (int) $flags['R'] >= 400 and (int) $flags['R'] <= 599) {
				return self::answer((int) $flags['R'], self::reason((int) $flags['R']));
			}
			if ($target === '-') {
				if (!empty($flags['L']) or !empty($flags['END'])) return null;
				continue;
			}
			$sub = self::expand($target, $m, $cm, $parsed, $root, $rel);
			if (($p = strpos($sub, '?')) !== false) {
				$q = (string) substr($sub, $p + 1);
				$sub = substr($sub, 0, $p);
				if (!empty($flags['QSA']) and (string) ($parsed['query'] ?? '') !== '') $q .= ($q === '' ? '' : '&') . $parsed['query'];
			} else {
				$q = (string) ($parsed['query'] ?? '');
			}
			$abs = (bool) preg_match('#^https?://#i', $sub);
			if (!empty($flags['R']) or $abs) {
				$code = !empty($flags['R']) && (int) $flags['R'] >= 300 ? (int) $flags['R'] : 302;
				$loc = $abs ? $sub : '/' . ltrim($sub, '/');
				if ($q !== '') $loc .= '?' . $q;
				return array('status' => $code, 'headers' => array('Location' => $loc, 'Content-Type' => 'text/html; charset=utf-8'),
					'body' => '<a href="' . htmlspecialchars($loc, ENT_QUOTES) . '">Moved</a>');
			}
			$parsed['query'] = $q;
			// In server context a substitution is a URL path (Apache also takes a file path; vcc refuses those).
			return '/' . ltrim($sub, '/');
		}
		return null;
	}
}
