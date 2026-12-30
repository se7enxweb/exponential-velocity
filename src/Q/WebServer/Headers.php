<?php
/**
 * @module Q
 */

/**
 * HTTP response header processing for Q_WebServer.
 *
 * Handles special headers that control server behavior
 * (like nginx does), plus compression negotiation:
 *
 * - X-Accel-Redirect: serve a file from an internal path
 *   instead of sending the PHP response body. PHP checks
 *   permissions, sets Content-Type, then the server does
 *   the efficient file I/O. The header is stripped from
 *   the client response.
 *
 * - X-Accel-Buffering: yes/no — controls output buffering
 *
 * - X-Accel-Expires: override Cache-Control for the proxy
 *
 * - Content-Encoding: gzip/br negotiation based on
 *   Accept-Encoding and content type. For static files,
 *   checks for pre-compressed .gz/.br siblings first.
 *
 * @class Q_WebServer_Headers
 */
class Q_WebServer_Headers
{
	/**
	 * Headers that are server directives — never sent to client.
	 * @property $internalHeaders
	 * @static
	 */
	static $internalHeaders = array(
		'x-accel-redirect',
		'x-accel-buffering',
		'x-accel-charset',
	);

	/**
	 * Content types eligible for compression.
	 * @property $compressibleTypes
	 * @static
	 */
	static $compressibleTypes = array(
		'text/html', 'text/css', 'text/plain', 'text/xml',
		'text/csv', 'text/yaml',
		'application/javascript', 'application/json',
		'application/xml', 'application/rss+xml',
		'application/atom+xml', 'image/svg+xml',
	);

	/**
	 * Minimum body size to bother compressing.
	 * @property $compressMinSize
	 * @static
	 */
	static $compressMinSize = 1024;

		/**
	 * Write every byte of $data to $client, or fail.
	 *
	 * Delegates to Q_WebServer::send(), which has everything sent whatever
	 * the socket takes at once. This file was the one that
	 * never called it: it used bare fwrite() and discarded the count, so the
	 * tail of a large response was dropped while Content-Length had already
	 * promised it, and on TLS the half-written record left the framing out of
	 * step and the client reported SSL_ERROR_BAD_MAC_READ.
	 *
	 * @method writeAll
	 * @static
	 * @param {resource} $client
	 * @param {string} $data
	 * @return {boolean}
	 */
	static function writeAll($client, $data)
	{
		if (!is_resource($client)) return false;
		return Q_WebServer::send($client, $data);
	}

/**
	 * Process a response from PHP (worker pool or in-process).
	 * Handles X-Accel-Redirect and compression. Returns the
	 * final response to send to the client.
	 *
	 * @method processResponse
	 * @static
	 * @param {resource} $client Socket to write to
	 * @param {array} $response [status, body, headers] from PHP
	 * @param {array} $requestHeaders Original request headers
	 *  (needed for Accept-Encoding)
	 * @return {boolean} true if response was fully handled
	 */
	static function processResponse($client, $response, $requestHeaders)
	{
		$status = $response['status'] ?? 200;
		$body = $response['body'] ?? '';
		$headers = $response['headers'] ?? array();
		// HSTS on HTTPS responses only, for a domain that asks for it or from
		// Q.webserver.hsts, and Q.webserver.headers. A script's response,
		// unless the caller marked it as the server's own (_server: an image
		// variant, say).
		if (is_array($headers)) {
			Q_WebServer_ResponseHeaders::apply($headers, $requestHeaders['host'] ?? '', Q_WebServer::streamIsTls($client),
				empty($response['_server']));
		}

		// RFC 9110 §9.3.2: a HEAD response is identical to GET except that it
		// MUST NOT send a body. Static files already honoured this, but PHP
		// script responses came through here with the body intact, so HEAD on
		// any .php returned the whole page. Content-Length is left as-is --
		// the spec requires it to describe what GET *would* have returned.
		$reqMethod = strtoupper($response['_method'] ?? $requestHeaders['_method'] ?? '');
		// The body is dropped only when the response is written, so
		// Content-Length (computed from it) still says what GET returns.
		$isHead = $reqMethod === 'HEAD';
		if ($isHead) $requestHeaders['_method'] = 'HEAD';

		// ── X-Accel-Redirect ─────────────────────────────
		// PHP script says "serve this internal file instead"
		$accelPath = null;
		foreach ($headers as $k => $v) {
			if (strtolower($k) === 'x-accel-redirect') {
				$accelPath = $v;
			}
		}

		if ($accelPath) {
			$passthrough = Q_Config::get(
				'Q', 'webserver', 'accel', 'passthrough', false
			);

			if ($passthrough) {
				// Pass the header through to the reverse proxy.
				// Keep X-Accel-* headers, strip other internals.
				$headers = self::stripInternalExceptAccel($headers);
			} else {
				// Standalone: serve the file ourselves.
				$headers = self::stripInternal($headers);

				$fsPath = self::resolveAccelPath($accelPath);
				if ($fsPath && is_file($fsPath)) {
					self::serveAccelFile($client, $fsPath, $headers, $requestHeaders);
					return true;
				}

				Q_WebServer::sendResponse($client, 404, 'X-Accel-Redirect: file not found');
				return true;
			}
		} else {
			// No X-Accel-Redirect — strip internal headers normally
			$headers = self::stripInternal($headers);
		}

		// ── Content-Type ─────────────────────────────────
		// A script that never calls header() leaves us with no Content-Type:
		// headers_list() is a no-op under CLI and Q_WebServer_State only holds
		// what the script set itself. mod_php/fpm fall back to PHP's
		// default_mimetype here, and without it browsers download the response
		// instead of rendering it. 204 and 304 carry no body, so they keep none.
		$ct = '';
		foreach ($headers as $k => $v) {
			if (strtolower($k) === 'content-type') $ct = $v;
		}
		if ($ct === '' && $status != 204 && $status != 304) {
			$mime = (string) ini_get('default_mimetype');
			if ($mime === '') $mime = 'text/html';
			$charset = (string) ini_get('default_charset');
			$ct = $charset === '' ? $mime : $mime . '; charset=' . $charset;
			$headers['Content-Type'] = $ct;
		}

		// ── Compression ──────────────────────────────────
		$body = self::maybeCompress($body, $ct, $requestHeaders, $headers);

		// ── Send response ────────────────────────────────
		$source = $response['_source'] ?? null;
		$headers['Content-Length'] = $source ? $response['_length'] : strlen($body);

		// Keep-alive: persistent workers can reuse the connection.
		// Forked children always close (the child exits after writing).
		// Check _keepAlive from the parsed request, or default to close
		// for safety (child processes, CGI mode).
		$keepAlive = $requestHeaders['_keepAlive'] ?? false;
		$headers['Connection'] = $keepAlive ? 'keep-alive' : 'close';

		// Cookies set by the script. A pooled response carries them, because
		// they were built in the worker and this process has none of its own;
		// the in-process paths still read the local state.
		// Every cookie this response sends, in one list.
		//
		// A script may send one with header('Set-Cookie: ...'), or with
		// setcookie()/setrawcookie(), or with both -- all of that is ordinary
		// PHP, and the two arrive by different routes. $headers is associative
		// and cannot hold duplicates, so they are gathered here and written as
		// their own lines below.
		//
		// Assigning the carried cookies over $headers['Set-Cookie'] overwrote a
		// raw one, and the later pass that stripped every Set-Cookie line out of
		// the finished block and re-added only the carried list dropped it
		// again. Each route worked alone, so a script had to use both before
		// anything looked wrong.
		$cookieHeaders = array();
		foreach ($headers as $k => $v) {
			if (strcasecmp($k, 'Set-Cookie') === 0) {
				$cookieHeaders[] = $v;
				unset($headers[$k]);
			}
		}

		// A pooled response carries the script's cookies, because they were
		// built in the worker and this process has none of its own; the
		// in-process paths still read the local state.
		if (isset($response['cookies']) and is_array($response['cookies'])) {
			$cookieHeaders = array_merge($cookieHeaders, $response['cookies']);
		} else if (class_exists('Q_Response', false)) {
			$cookieHeaders = array_merge($cookieHeaders,
				Q_WebServer_State::cookieHeaders());
		}

		static $reasons = array(
			200=>'OK', 201=>'Created', 204=>'No Content',
			301=>'Moved Permanently', 302=>'Found', 304=>'Not Modified',
			400=>'Bad Request', 401=>'Unauthorized', 403=>'Forbidden',
			404=>'Not Found', 405=>'Method Not Allowed',
			413=>'Payload Too Large', 500=>'Internal Server Error',
			502=>'Bad Gateway', 503=>'Service Unavailable',
		);

		// Calling an unknown status "OK" is worse than saying nothing: a
		// 418 or a 422 went out as "HTTP/1.1 418 OK". The reason phrase
		// carries no meaning for a client, so an unknown one is left empty
		// rather than stated wrongly.
		$reason = $reasons[$status] ?? '';
		$out = "HTTP/1.1 $status $reason\r\n";
		$out .= Q_WebServer::headerLines($headers);
		// One line per cookie. The header array is associative and cannot
		// hold duplicates, which is why they are gathered into a list above
		// rather than merged back into it.
		$cookieHeaders = array_unique($cookieHeaders);
		foreach ($cookieHeaders as $ch) {
			if (preg_match('/[\r\n]/', (string) $ch)) continue;
			$out .= "Set-Cookie: $ch\r\n";
		}
		if ($source and !$isHead) {
			Q_WebServer_Outbox::send($client, $out . "\r\n");
			Q_WebServer_Outbox::sendFile($client, $source, $response['_length']);
			return true;
		}
		self::writeAll($client, $out . "\r\n" . ($isHead ? '' : $body));
		return true;
	}

	/**
	 * A file's date and size as they are now. The file wrapper remembers
	 * both, and this process has no end of a request at which it forgets: a
	 * file replaced meanwhile went out with the length and ETag of the old one.
	 * @method fileFacts
	 * @static
	 * @param {string} $path
	 * @return {array} of two: mtime, size
	 */
	static function fileFacts($path)
	{
		if (class_exists('Q_WebServer_CompatFileWrapper', false) and Q_WebServer_CompatFileWrapper::$installed
			and ($is = Q_WebServer_CompatFileWrapper::statNow($path))) return array($is['mtime'], $is['size']);
		clearstatcache(true, $path);
		return array((int) @filemtime($path), (int) @filesize($path));
	}

	/**
	 * Whether the client already has what would be sent: 304 is the answer to
	 * a GET or HEAD then. One comparison for files, images and stored pages,
	 * over HTTP/1.1 and HTTP/2 (RFC 9110, 13.1 and 13.2.2).
	 *
	 * If-None-Match decides alone where it is sent: "*", or a list of tags of
	 * which one is ours. Weak comparison, so W/"x" and "x" are the same.
	 * Otherwise If-Modified-Since, if it is a date.
	 *
	 * @method isUnchanged
	 * @static
	 * @param {array} $requestHeaders lowercased names
	 * @param {string|null} $etag
	 * @param {integer|false|null} $modified a time; false or null when there is none
	 * @return {boolean}
	 */
	static function isUnchanged($requestHeaders, $etag, $modified = null)
	{
		$tags = trim((string) ($requestHeaders['if-none-match'] ?? ''));
		if ($tags !== '') {
			if ($tags === '*') return true;
			$etag = (string) $etag;
			if ($etag === '') return false;
			if ($tags === $etag) return true;
			$plain = function ($tag) {
				return trim(strncasecmp($tag, 'W/', 2) === 0 ? substr($tag, 2) : $tag, '"');
			};
			// A comma may be part of a tag. One without quotes is not valid,
			// but applications send them, and clients send them back.
			if (!preg_match_all('~(?:W/)?"[^"]*"|[^\s,"]+~i', $tags, $all)) return false;
			return in_array($plain($etag), array_map($plain, $all[0]), true);
		}
		$since = trim((string) ($requestHeaders['if-modified-since'] ?? ''));
		if ($since === '' or $modified === null or $modified === false) return false;
		// strtotime() also reads words such as "tomorrow".
		if (!preg_match('/\d:\d\d:\d\d/', $since)) return false;
		$since = strtotime($since);
		return $since !== false and $modified <= $since;
	}

	/**
	 * Serve a file via X-Accel-Redirect, applying compression
	 * if appropriate. Merges headers the PHP script set
	 * (Content-Type, Cache-Control, etc.) with file serving headers.
	 *
	 * @method serveAccelFile
	 * @static
	 */
	static function serveAccelFile($client, $fsPath, $phpHeaders, $requestHeaders)
	{
		$isHead = strtoupper($requestHeaders['_method'] ?? '') === 'HEAD';
		list($mtime, $size) = self::fileFacts($fsPath);
		$ext = strtolower(pathinfo($fsPath, PATHINFO_EXTENSION));

		// Start with headers from PHP, fill in defaults
		$headers = $phpHeaders;
		if (!self::hasHeader($headers, 'Content-Type')) {
			$headers['Content-Type'] = Q_WebServer::mimeType($ext);
		}
		if (!self::hasHeader($headers, 'Cache-Control')) {
			$headers['Cache-Control'] = Q_WebServer::staticCacheControl();
		}
		// An SVG runs nothing and loads nothing when opened directly.
		foreach (Q_WebServer_ResponseHeaders::forFile($ext) as $name => $value) {
			if (!self::hasHeader($headers, $name)) $headers[$name] = $value;
		}

		// ETag / Last-Modified
		$etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
		$headers['ETag'] = $etag;
		$headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

		// Check for pre-compressed version
		$compressed = self::findPreCompressed($fsPath, $requestHeaders);
		if ($compressed) {
			$headers['Content-Encoding'] = $compressed['encoding'];
			$headers['Content-Length'] = $compressed['size'];
			$headers['Vary'] = 'Accept-Encoding';
			$headers['Connection'] = 'close';

			$out = "HTTP/1.1 200 OK\r\n";
			$out .= Q_WebServer::headerLines($headers);
			self::writeAll($client, $out . "\r\n");

			if ($isHead) return;
			Q_WebServer::sendFile($client, $compressed['path'], $compressed['size']);
			return;
		}

		// Check if we should compress on-the-fly
		$ct = '';
		foreach ($headers as $k => $v) {
			if (strtolower($k) === 'content-type') $ct = $v;
		}
		$shouldCompress = self::shouldCompress($ct, $size, $requestHeaders);

		if ($shouldCompress && $size < 5242880) { // < 5MB: read + compress + send
			$body = file_get_contents($fsPath);
			$body = self::maybeCompress($body, $ct, $requestHeaders, $headers);
			$headers['Content-Length'] = strlen($body);
			$headers['Connection'] = 'close';

			$out = "HTTP/1.1 200 OK\r\n";
			$out .= Q_WebServer::headerLines($headers);
			self::writeAll($client, $out . "\r\n" . ($isHead ? '' : $body));
			return;
		}

		// No compression — stream directly
		$headers['Content-Length'] = $size;
		$headers['Connection'] = 'close';

		$out = "HTTP/1.1 200 OK\r\n";
		$out .= Q_WebServer::headerLines($headers);
		self::writeAll($client, $out . "\r\n");

		if ($isHead) return;
		Q_WebServer::sendFile($client, $fsPath, $size);
	}

	/**
	 * Check for pre-compressed .gz or .br sibling files
	 * (like nginx gzip_static / brotli_static).
	 *
	 * @method findPreCompressed
	 * @static
	 * @param {string} $fsPath Original file path
	 * @param {array} $requestHeaders
	 * @return {array|null} [path, encoding, size] or null
	 */
	static function findPreCompressed($fsPath, $requestHeaders)
	{
		$accept = (string) ($requestHeaders['accept-encoding'] ?? '');

		// Prefer brotli over gzip; a coding refused with q=0 is not offered.
		if (self::acceptsCoding($accept, 'br')) {
			$brPath = $fsPath . '.br';
			if (file_exists($brPath)) {
				list($mtime, $size) = self::fileFacts($brPath);
				// Only use if not older than original
				if ($mtime >= self::fileFacts($fsPath)[0]) {
					return array(
						'path' => $brPath,
						'encoding' => 'br',
						'size' => $size
					);
				}
			}
		}

		if (self::acceptsCoding($accept, 'gzip')) {
			$gzPath = $fsPath . '.gz';
			if (file_exists($gzPath)) {
				list($mtime, $size) = self::fileFacts($gzPath);
				if ($mtime >= self::fileFacts($fsPath)[0]) {
					return array(
						'path' => $gzPath,
						'encoding' => 'gzip',
						'size' => $size
					);
				}
			}
		}

		return null;
	}

	/**
	 * Maybe compress a response body (gzip on-the-fly).
	 * Modifies $headers by reference to add Content-Encoding + Vary.
	 *
	 * @method maybeCompress
	 * @static
	 * @param {string} $body
	 * @param {string} $contentType
	 * @param {array} $requestHeaders
	 * @param {array} &$headers Response headers (modified)
	 * @return {string} Possibly compressed body
	 */
	static function maybeCompress($body, $contentType, $requestHeaders, &$headers)
	{
		// A body that already declares an encoding has been compressed once and
		// must not be compressed again: the client decodes exactly one layer,
		// per the single Content-Encoding it was told about, and is left
		// holding gzip.
		//
		// Reachable since the response cache began storing the wire form, so a
		// hit now arrives already encoded. It was latent before that -- any
		// handler that set the header itself would have met it.
		foreach ($headers as $k => $v) {
			if (strcasecmp($k, 'Content-Encoding') === 0 and $v !== '') {
				return $body;
			}
		}

		if (!self::shouldCompress($contentType, strlen($body), $requestHeaders)) {
			return $body;
		}

		$accept = (string) ($requestHeaders['accept-encoding'] ?? '');
		$encoded = self::encode($body, $accept);
		if ($encoded === null) return $body;
		$headers['Content-Encoding'] = $encoded[0];
		self::addVary($headers, 'Accept-Encoding');
		return $encoded[1];
	}

	/**
	 * Encode a body in the best coding the client accepts: brotli when the
	 * extension is loaded and asked for, else gzip.
	 *
	 * @method encode
	 * @static
	 * @param {string} $body
	 * @param {string} $accept the request's Accept-Encoding
	 * @return {array|null} array(coding, bytes), or null when nothing smaller could be made
	 */
	static function encode($body, $accept)
	{
		if (function_exists('brotli_compress') and self::acceptsCoding($accept, 'br')) {
			$br = @brotli_compress($body, 5, defined('BROTLI_TEXT') ? BROTLI_TEXT : 1);
			if (is_string($br) and strlen($br) < strlen($body)) return array('br', $br);
		}
		if (function_exists('gzencode') and self::acceptsCoding($accept, 'gzip')) {
			$gz = @gzencode($body, 6);
			if (is_string($gz) and strlen($gz) < strlen($body)) return array('gzip', $gz);
		}
		return null;
	}

	/**
	 * Whether an Accept-Encoding value accepts a coding: named, or covered
	 * by "*", and not refused with q=0.
	 *
	 * @method acceptsCoding
	 * @static
	 * @param {string} $accept
	 * @param {string} $coding
	 * @return {boolean}
	 */
	static function acceptsCoding($accept, $coding)
	{
		$star = null;
		foreach (explode(',', strtolower((string) $accept)) as $part) {
			$bits = explode(';', $part);
			$name = trim($bits[0]);
			$q = 1.0;
			foreach (array_slice($bits, 1) as $param) {
				$kv = explode('=', $param, 2);
				if (trim($kv[0]) === 'q' and isset($kv[1])) $q = (float) trim($kv[1]);
			}
			if ($name === $coding) return $q > 0;
			if ($name === '*') $star = $q > 0;
		}
		return $star === true;
	}

	/**
	 * Add a field name to Vary, keeping what is there.
	 *
	 * @method addVary
	 * @static
	 * @param {array} &$headers
	 * @param {string} $field
	 */
	static function addVary(&$headers, $field)
	{
		foreach ($headers as $k => $v) {
			if (strcasecmp($k, 'Vary') !== 0) continue;
			foreach (explode(',', (string) $v) as $have) {
				if (strcasecmp(trim($have), $field) === 0 or trim($have) === '*') return;
			}
			$headers[$k] = trim((string) $v) === '' ? $field : $v . ', ' . $field;
			return;
		}
		$headers['Vary'] = $field;
	}

	/**
	 * Check whether a response should be compressed.
	 *
	 * @method shouldCompress
	 * @static
	 * @param {string} $contentType
	 * @param {integer} $bodySize
	 * @param {array} $requestHeaders
	 * @return {boolean}
	 */
	static function shouldCompress($contentType, $bodySize, $requestHeaders)
	{
		if ($bodySize < self::$compressMinSize) return false;
		if (empty($requestHeaders['accept-encoding'])) return false;

		// Check content type (strip charset parameter)
		$baseType = strtolower(strtok($contentType, ';'));
		return in_array($baseType, self::$compressibleTypes);
	}

	/**
	 * Resolve an X-Accel-Redirect path to a filesystem path.
	 *
	 * Supports two patterns:
	 *   /Q/internal/...  → maps to configured internal directory
	 *   /absolute/path   → maps relative to document root
	 *
	 * Config: Q.webserver.accel.mappings = { "/Q/internal": "/path/on/disk" }
	 *
	 * @method resolveAccelPath
	 * @static
	 * @param {string} $accelPath The X-Accel-Redirect value
	 * @return {string|null} Filesystem path or null
	 */
	static function resolveAccelPath($accelPath)
	{
		// 1. Check configured mappings first (absolute path overrides)
		$mappings = Q_Config::get('Q', 'webserver', 'accel', 'mappings', array());
		foreach ($mappings as $prefix => $diskPath) {
			if (strpos($accelPath, $prefix) === 0) {
				$relative = substr($accelPath, strlen($prefix));
				$fsPath = rtrim($diskPath, DS) . DS
					. ltrim(str_replace('/', DS, $relative), DS);
				$real = realpath($fsPath);
				if ($real && strpos($real, realpath($diskPath)) === 0) {
					return $real;
				}
				return null;
			}
		}

		// 2. Default: resolve relative to APP_DIR (project root).
		//    By convention, private files live in files/ (sibling of web/).
		//    X-Accel-Redirect: /files/private/doc.pdf
		//    → APP_DIR/files/private/doc.pdf
		if (defined('APP_DIR')) {
			$fsPath = APP_DIR . DS . ltrim(str_replace('/', DS, $accelPath), DS);
			$real = realpath($fsPath);
			if ($real && strpos($real, realpath(APP_DIR)) === 0) {
				// Ensure we're NOT serving from web/ — that defeats the purpose
				if (isset(Q_WebServer::$rootDir)) {
					$webRoot = realpath(rtrim(Q_WebServer::$rootDir, DS));
					if ($webRoot && strpos($real, $webRoot) === 0) {
						return null; // don't serve public files via accel
					}
				}
				return $real;
			}
		}

		return null;
	}

	/**
	 * Strip internal/server-directive headers from a response.
	 *
	 * @method stripInternal
	 * @static
	 * @param {array} $headers
	 * @return {array} Cleaned headers
	 */
	static function stripInternal($headers)
	{
		$result = array();
		foreach ($headers as $k => $v) {
			if (!in_array(strtolower($k), self::$internalHeaders)) {
				$result[$k] = $v;
			}
		}
		return $result;
	}

	/**
	 * Strip internal headers but preserve X-Accel-* for passthrough
	 * to a reverse proxy (nginx, CDN) that handles file serving.
	 */
	static function stripInternalExceptAccel($headers)
	{
		$result = array();
		foreach ($headers as $k => $v) {
			$lower = strtolower($k);
			if (strpos($lower, 'x-accel-') === 0) {
				$result[$k] = $v; // keep X-Accel-* for the proxy
			} elseif (!in_array($lower, self::$internalHeaders)) {
				$result[$k] = $v;
			}
		}
		return $result;
	}

	/**
	 * Check if a header exists (case-insensitive).
	 */
	static function hasHeader($headers, $name)
	{
		$lower = strtolower($name);
		foreach ($headers as $k => $v) {
			if (strtolower($k) === $lower) return true;
		}
		return false;
	}
}
