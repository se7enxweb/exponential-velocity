<?php
/**
 * @module Q
 */

/**
 * The node module: a URL prefix of a host rendered by a Node.js (or any other)
 * server-side-rendering service, with this server's own handling as the
 * fallback. GET and HEAD under the prefix are passed to the service; when it
 * cannot or will not answer, the same request is served here exactly as if the
 * module were not configured.
 *
 * Switched on by the module file (mods-available/node.conf, enabled with
 * `qbixctl enmod node` or `exp:velocity mod enable node`):
 *
 *   "Q": { "webserver": { "node": { "enabled": true, "timeout": 5 } } }
 *
 * and configured per host, in the site's file (sites-available):
 *
 *   "Q": { "webserver": { "hosts": { "example.com": {
 *     "root": "...",
 *     "node": { "upstream": "127.0.0.1:7390", "prefix": "/react/", "timeout": 5 }
 *   } } } }
 *
 * The request goes to the service when: the module is enabled, the host has a
 * "node" block with an upstream and a prefix, the method is GET or HEAD, the
 * path starts with the prefix, the path does not end in a static file
 * extension ("static", a regex alternation; the service's own assets under
 * <prefix>_ssr/ always go) and the request does not carry
 * "X-Exp-SSR: off"; a GET or HEAD with a body, and a path with dot segments
 * (plain or percent-encoded), a backslash or a NUL, stay here too. It is sent
 * (requestText()) with the request's own headers less the hop-by-hop ones,
 * those the Connection header names, Cookie and Authorization (unless the
 * host sets "forwardCookies" / "forwardAuthorization"), X-Real-IP and
 * Forwarded; with X-Forwarded-For (the incoming chain only from a trusted
 * proxy, Q.webserver.proxy.trusted), X-Forwarded-Proto, X-Forwarded-Host and
 * an X-Request-Id (the request's own when it is a plain token, else a new one).
 * The connect is asynchronous: the event loop never waits on the service.
 *
 * It is served here instead (replayed through the normal path, the same
 * connection kept alive as usual) when the service: refuses the connection or
 * does not connect within 2 seconds; has not sent its whole answer head within
 * "timeout" seconds; answers any 5xx; answers with "X-Exp-SSR: pass" or an
 * "X-Accel-Redirect" header (a page it declines); or closes before its head.
 * An X-Accel-Redirect is never followed: its value is not read, the original
 * request is simply served here, so a service cannot name a file to be sent.
 * Any other answer is passed to the client as it arrives, and the connection is
 * closed after it, as Q_WebServer_Upstream does. HTTP/2 requests are always
 * served here (the HTTP/2 path relays nothing).
 *
 * @class Q_WebServer_Node
 * @static
 */
class Q_WebServer_Node
{
	/** Extensions never sent to the service (a file, or this server's 404 for it). */
	const STATIC_EXT = 'css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|ogg|mp3|wav|pdf|zip|gz|tgz|txt|xml|json|csv|swf';

	/** @var array client key => true: the next run of this request is the fallback, never the service */
	static $replay = array();

	/** @var array client key => relay waiting for the service's answer head */
	static $pending = array();

	/** @var int requests answered by the service, and served here instead, since start */
	static $served = 0;
	static $fellBack = 0;

	/**
	 * Where a request goes, or null when it is served here.
	 * @method target
	 * @static
	 * @param {array} $parsed parseRequest()'s result
	 * @return {array|null} address (a stream_socket_client() address), timeout (seconds), host
	 */
	static function target($parsed)
	{
		if (!Q_Config::get('Q', 'webserver', 'node', 'enabled', false)) return null;
		$method = strtoupper((string) ($parsed['method'] ?? ''));
		if ($method !== 'GET' and $method !== 'HEAD') return null;
		if (strtolower(trim((string) ($parsed['headers']['x-exp-ssr'] ?? ''))) === 'off') return null;
		$host = strtolower(preg_replace('/:\d+$/', '', (string) ($parsed['headers']['host'] ?? '')));
		if ($host === '') return null;
		$name = method_exists('Q_WebServer_HostRules', 'entryName') ? Q_WebServer_HostRules::entryName($host) : $host;
		$cfg = $name === null ? null : Q_Config::get('Q', 'webserver', 'hosts', $name, 'node', null);
		if (!is_array($cfg) or empty($cfg['upstream']) or !is_string($cfg['upstream'])
			or empty($cfg['prefix']) or !is_string($cfg['prefix'])) return null;
		$prefix = '/' . trim($cfg['prefix'], '/') . '/';
		if ($prefix === '//') return null;
		// A GET or HEAD with a body is not one the service is asked: what it would be sent is not what came.
		if (!empty($parsed['headers']['transfer-encoding'])
			or (int) ($parsed['headers']['content-length'] ?? 0) > 0) return null;
		$path = (string) ($parsed['path'] ?? '/');
		if (($q = strpos($path, '?')) !== false) $path = substr($path, 0, $q);
		if (strncmp($path, $prefix, strlen($prefix)) !== 0) return null;
		// Dot segments (plain or encoded), backslashes and NUL: never past the prefix to the service; the server's own checks judge them.
		if (preg_match('#(?:^|/|%2f)(?:\.|%2e){1,2}(?:/|%2f|$)|\\\\|%5c|%00|\x00#i', $path)) return null;
		$static = (string) Q_Config::get('Q', 'webserver', 'node', 'static', self::STATIC_EXT);
		// The service's own assets (its browser bundle under <prefix>_ssr/) are only the service's, whatever they end in.
		if ($static !== '' and strncmp($path, $prefix . '_ssr/', strlen($prefix) + 5) !== 0
			and preg_match('/\.(?:' . $static . ')$/i', $path)) return null;
		$timeout = (float) ($cfg['timeout'] ?? Q_Config::get('Q', 'webserver', 'node', 'timeout', 5));
		$t = array('address' => Q_WebServer_Upstream::address($cfg['upstream']), 'timeout' => max(0.2, $timeout), 'host' => $host);
		// Credentials reach the service only when the host says so.
		if (!empty($cfg['forwardCookies'])) $t['forwardCookies'] = true;
		if (!empty($cfg['forwardAuthorization'])) $t['forwardAuthorization'] = true;
		return $t;
	}

	/**
	 * Whether an answer head declines the page: any 5xx, "X-Exp-SSR: pass", or
	 * an X-Accel-Redirect (nginx's way of handing a request back).
	 * @method declines
	 * @static
	 * @param {string} $head the status line and headers
	 * @return {boolean}
	 */
	static function declines($head)
	{
		if (!preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#', $head, $m)) return true;
		if ((int) $m[1] >= 500) return true;
		if (preg_match('/^x-exp-ssr:[ \t]*pass[ \t]*\r?$/im', $head)) return true;
		return (bool) preg_match('/^x-accel-redirect:/im', $head);
	}

	/**
	 * Ask the service. The caller has let go of the client (true from
	 * handleRequest()); $fallback gives it back to the server, which serves the
	 * request itself.
	 * @method relay
	 * @static
	 * @param {resource} $client
	 * @param {array} $parsed
	 * @param {array} $t target()'s result
	 * @param {callable} $fallback
	 */
	static function relay($client, $parsed, $t, $fallback)
	{
		$key = (int) $client;
		$errno = $errstr = null;
		// Never a blocking connect: this runs in the event loop every client shares.
		$up = @stream_socket_client($t['address'], $errno, $errstr, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
		if (!is_resource($up)) {
			self::fellBack($t, "unreachable: $errstr");
			$fallback();
			return;
		}
		$direct = (string) Q_WebServer_Pool::peerAddressOf($client, false);
		$meta = @stream_get_meta_data($client);
		$tls = !empty($meta['crypto']);
		$proto = class_exists('Q_WebServer_Proxy', false) ? Q_WebServer_Proxy::clientProto($direct, $parsed['headers'], $tls)
			: ($tls ? 'https' : 'http');
		stream_set_blocking($up, false);
		self::$pending[$key] = array(
			'client' => $client, 'up' => $up, 'fallback' => $fallback, 't' => $t, 'head' => '', 'w' => array(),
			'toUp' => self::requestText($parsed, $direct, $proto, $t), 'connected' => false,
			'started' => microtime(true),
		);
		self::$pending[$key]['w']['upW'] = Q_Evented::onWritable($up, function () use ($key) { self::write($key); });
		self::$pending[$key]['w']['upR'] = Q_Evented::onReadable($up, function () use ($key) { self::read($key); });
		$connect = min(2.0, (float) $t['timeout']);
		self::$pending[$key]['w']['c'] = Q_Evented::delay($connect, function () use ($key, $connect) {
			if (isset(self::$pending[$key])) {
				unset(self::$pending[$key]['w']['c']);
				if (!self::$pending[$key]['connected']) self::giveBack($key, "no connection within $connect s");
			}
		});
		self::$pending[$key]['w']['t'] = Q_Evented::delay((float) $t['timeout'], function () use ($key) {
			if (isset(self::$pending[$key])) {
				unset(self::$pending[$key]['w']['t']);
				self::giveBack($key, 'no answer within ' . self::$pending[$key]['t']['timeout'] . ' s');
			}
		});
	}

	/**
	 * The request as the service gets it: Q_WebServer_Upstream::requestText()
	 * (hop-by-hop headers dropped, X-Forwarded-For/-Proto/-Host set by this
	 * server) of the request with Cookie and Authorization taken out unless the
	 * host forwards them, headers the Connection header names taken out, an
	 * X-Forwarded-For chain kept only from a trusted proxy, X-Real-IP and
	 * Forwarded never passed on, and a request id that is safe to log.
	 * @method requestText
	 * @static
	 * @param {array} $parsed
	 * @param {string} $direct the peer address
	 * @param {string} $proto
	 * @param {array} $t target()'s result
	 * @return {string}
	 */
	static function requestText($parsed, $direct, $proto, $t)
	{
		$drop = array('x-real-ip' => 1, 'forwarded' => 1, 'x-request-id' => 1);
		if (empty($t['forwardCookies'])) $drop['cookie'] = 1;
		if (empty($t['forwardAuthorization'])) $drop['authorization'] = 1;
		foreach (explode(',', strtolower((string) ($parsed['headers']['connection'] ?? ''))) as $tok) {
			if (($tok = trim($tok)) !== '' and $tok !== 'close' and $tok !== 'keep-alive') $drop[$tok] = 1;
		}
		if (!(class_exists('Q_WebServer_Proxy') and Q_WebServer_Proxy::isTrusted($direct))) $drop['x-forwarded-for'] = 1;
		$lines = isset($parsed['rawHeaders']) && $parsed['rawHeaders'] ? (array) $parsed['rawHeaders'] : array();
		if (!$lines) {
			foreach ((array) ($parsed['headers'] ?? array()) as $k => $v) {
				if (is_string($k) and $k !== '' and $k[0] !== '_' and is_scalar($v)) $lines[] = "$k: $v";
			}
		}
		$keep = array();
		foreach ($lines as $line) {
			$c = strpos($line, ':');
			if ($c === false) continue;
			if (isset($drop[strtolower(trim(substr($line, 0, $c)))])) continue;
			$keep[] = $line;
		}
		$parsed['rawHeaders'] = $keep ? $keep : array('Host: ' . ($parsed['headers']['host'] ?? ''));
		$rid = trim((string) ($parsed['headers']['x-request-id'] ?? ''));
		if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $rid)) $rid = bin2hex(random_bytes(16));
		return Q_WebServer_Upstream::requestText($parsed, $direct, $proto, array('X-Request-Id: ' . $rid));
	}

	static function write($key)
	{
		if (!isset(self::$pending[$key])) return;
		$r =& self::$pending[$key];
		if (!$r['connected']) {
			// Writable after an asynchronous connect: connected, or refused (no peer name then).
			if (@stream_socket_get_name($r['up'], true) === false and strncmp($r['t']['address'], 'unix:', 5) !== 0) {
				self::giveBack($key, 'connection refused');
				return;
			}
			$r['connected'] = true;
		}
		if ($r['toUp'] !== '') {
			$n = @fwrite($r['up'], $r['toUp']);
			if ($n === false or ($n === 0 and feof($r['up']))) { self::giveBack($key, 'write failed'); return; }
			$r['toUp'] = (string) substr($r['toUp'], $n);
		}
		if ($r['toUp'] === '' and isset($r['w']['upW'])) {
			Q_Evented::cancel($r['w']['upW']);
			unset($r['w']['upW']);
		}
	}

	static function read($key)
	{
		if (!isset(self::$pending[$key])) return;
		$r =& self::$pending[$key];
		$chunk = @fread($r['up'], 65536);
		if ($chunk === false or ($chunk === '' and feof($r['up']))) {
			self::giveBack($key, 'closed before its answer head');
			return;
		}
		$r['head'] .= $chunk;
		$end = strpos($r['head'], "\r\n\r\n");
		if ($end === false) {
			if (strlen($r['head']) > 65536) self::giveBack($key, 'answer head over 64 KB');
			return;
		}
		if (self::declines(substr($r['head'], 0, $end))) {
			self::giveBack($key, 'declined: ' . strtok($r['head'], "\r\n"));
			return;
		}
		// The service answers: from here it is a plain relay (Q_WebServer_Upstream), what was read sent first.
		$client = $r['client'];
		$up = $r['up'];
		$bytes = $r['head'];
		$started = $r['started'];
		foreach ($r['w'] as $id) Q_Evented::cancel($id);
		unset(self::$pending[$key]);
		self::$served++;
		stream_set_blocking($client, false);
		Q_WebServer_Upstream::$relays[$key] = array(
			'client' => $client, 'up' => $up, 'toUp' => '', 'toClient' => $bytes, 'upDone' => false,
			'started' => $started, 'got' => true, 'w' => array(),
		);
		Q_WebServer_Upstream::$relays[$key]['w']['upR'] = Q_Evented::onReadable($up, function () use ($key) {
			Q_WebServer_Upstream::fromUpstream($key);
		});
		Q_WebServer_Upstream::pump($key);
	}

	/** The service did not answer the page: everything of the relay closed, the request back to the server. */
	static function giveBack($key, $why)
	{
		if (!isset(self::$pending[$key])) return;
		$r = self::$pending[$key];
		foreach ($r['w'] as $id) Q_Evented::cancel($id);
		if (is_resource($r['up'])) @fclose($r['up']);
		unset(self::$pending[$key]);
		self::fellBack($r['t'], $why);
		($r['fallback'])();
	}

	/** @var string why the last request was served here instead (for the tests and the panel) */
	static $lastReason = '';

	private static function fellBack($t, $why)
	{
		self::$fellBack++;
		self::$lastReason = "node {$t['address']} for {$t['host']}: $why; served here";
	}
}
