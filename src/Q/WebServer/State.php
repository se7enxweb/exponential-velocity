<?php

/**
 * Per-request state for a LONG-RUNNING server.
 *
 * A classic PHP SAPI ends the process after each request, so nothing needs to
 * swap the request body back or reset accumulated response state. A forking
 * server does. That is why these methods exist — and why they must NOT live on
 * Q_Request / Q_Response, which the Platform also defines. In --app mode the
 * Platform's versions win and have none of them, so every call was a fatal.
 *
 * Where the Platform offers an equivalent we defer to it; the rest is ours.
 *
 * @class Q_WebServer_State
 */
class Q_WebServer_State
{
	protected static $savedInput = null;
	protected static $headers = array();
	// The same headers as PHP's headers_list() reports them: one entry per
	// header() call that is still in force, in the order they were sent.
	// $headers above joins header('X: a', false) and header('X: b', false)
	// into one "a, b" value for the response; PHP keeps two lines, and code
	// reading headers_list() expects two entries.
	protected static $headerLines = array();
	// Set-Cookie lines sent with header(), each its own: a cookie can never be
	// folded into one line with another (RFC 6265 3), the way repeated headers
	// are joined with ", " below.
	protected static $rawCookies = array();
	protected static $code = 200;
	protected static $streaming = false;

	protected static $inputRegistered = false;

	/**
	 * Swap in the raw body for this request.
	 *
	 * A forking server reads the request off the socket itself, so the real
	 * php://input stream is already consumed and stays empty for the rest of the
	 * process. We therefore register Q_PhpInputStream over the `php` wrapper so
	 * file_get_contents('php://input') returns THIS request's body — the same
	 * trick as capturing header() output, applied to the input side.
	 */
	static function setInput($body)
	{
		self::$savedInput = isset($GLOBALS['HTTP_RAW_POST_DATA'])
			? $GLOBALS['HTTP_RAW_POST_DATA'] : null;
		$GLOBALS['HTTP_RAW_POST_DATA'] = $body;

		// Q_PhpInputStream lives in src/Q.php, which --app mode deliberately
		// does NOT load (the Platform's Q wins). Without it the wrapper was
		// never registered there, so file_get_contents('php://input') returned
		// empty for every request under --app while working standalone.
		// Q_WebServer_PhpInput is webserver-owned and loads in BOTH modes.
		$streamClass = class_exists('Q_PhpInputStream', false)
			? 'Q_PhpInputStream'
			: 'Q_WebServer_PhpInput';
		if (!self::$inputRegistered) {
			@stream_wrapper_unregister('php');
			stream_wrapper_register('php', $streamClass);
			self::$inputRegistered = true;
		}
		$streamClass::$data = $body;

		// Let the Platform re-parse the input if it knows how.
		if (method_exists('Q_Request', 'handleInput')) {
			try { Q_Request::handleInput(); } catch (Exception $e) { /* non-fatal */ }
		}
	}

	/** Restore the native php:// wrapper and the previous input. */
	static function restoreInput()
	{
		if (self::$inputRegistered) {
			stream_wrapper_unregister('php');
			stream_wrapper_restore('php');
			self::$inputRegistered = false;
		}
		if (self::$savedInput === null) {
			unset($GLOBALS['HTTP_RAW_POST_DATA']);
		} else {
			$GLOBALS['HTTP_RAW_POST_DATA'] = self::$savedInput;
		}
		self::$savedInput = null;
	}

	/**
	 * PHP's settings as they are now, which a request may change and the
	 * source transform does not follow: the level of errors, time zone,
	 * directory, umask, locale, character set, libxml's errors and $_ENV.
	 * @method phpSettings
	 * @static
	 * @return {callable} puts them back
	 */
	static function phpSettings()
	{
		$reporting = error_reporting();
		$zone = date_default_timezone_get();
		$dir = getcwd();
		$umask = umask();
		$locale = setlocale(LC_ALL, 0);
		$charset = function_exists('mb_internal_encoding') ? mb_internal_encoding() : null;
		$xml = function_exists('libxml_use_internal_errors') ? libxml_use_internal_errors() : null;
		$env = $_ENV;
		return function () use ($reporting, $zone, $dir, $umask, $locale, $charset, $xml, $env) {
			error_reporting($reporting);
			date_default_timezone_set($zone);
			if ($dir !== false) @chdir($dir);
			umask($umask);
			if ($locale !== false and setlocale(LC_ALL, 0) !== $locale) setlocale(LC_ALL, $locale);
			if ($charset !== null) mb_internal_encoding($charset);
			if ($xml !== null) {
				libxml_clear_errors();
				libxml_use_internal_errors($xml);
			}
			$_ENV = $env;
		};
	}

	/** Reset accumulated response state between requests. */
	static function clear()
	{
		self::clearHeaders();
		self::$code = 200;
		self::$streaming = false;
		if (method_exists('Q_Response', 'clearAllCookies')) {
			try { Q_Response::clearAllCookies(); } catch (Exception $e) { /* non-fatal */ }
		}
	}

	/**
	 * Enable or check streaming mode (SSE, chunked transfer).
	 * When streaming is on, the webserver writes output to the client socket
	 * incrementally instead of buffering the full response.
	 *
	 * Triggers: calling setStreaming(true), or setting Content-Type to
	 * text/event-stream, or setting X-Accel-Buffering: no.
	 *
	 * @param bool|null $enable  true to enable, false to disable, null to query
	 * @return bool current streaming state
	 */
	static function setStreaming($enable = null)
	{
		if ($enable !== null) {
			self::$streaming = (bool) $enable;
		}
		return self::$streaming;
	}

	/** Check if streaming should be active based on headers. */
	static function isStreaming()
	{
		if (self::$streaming) return true;
		// Auto-detect from headers. A header's name is case-insensitive, and
		// header('content-type: text/event-stream') is stored under the name
		// as the script wrote it, so the lookup is too.
		foreach (self::$headers as $name => $value) {
			$lower = strtolower($name);
			if ($lower === 'content-type'
				and stripos((string) $value, 'text/event-stream') !== false) return true;
			if ($lower === 'x-accel-buffering'
				and strtolower(trim((string) $value)) === 'no') return true;
		}
		return false;
	}

	/** Set a header by name/value (what Q_Response::setHeader() did). */
	static function setHeader($name, $value, $replace = true)
	{
		if (strcasecmp($name, 'Set-Cookie') === 0) {
			self::rawCookie($value, $replace);
			return;
		}
		self::store($name, $value, $replace);
	}

	/**
	 * Keep one header. Header names are case-insensitive, as PHP's header()
	 * treats them: "Content-type: ...;charset=iso-8859-1" replaces an earlier
	 * "Content-Type: text/html; charset=" (Exponential Basic sends both), and
	 * the name is written as the last call spelled it. A map keyed by the
	 * exact spelling sent both, the empty charset first (2026-12-01).
	 */
	private static function store($name, $value, $replace)
	{
		$have = self::keyOf($name);
		if ($have === null) {
			self::$headers[$name] = $value;
		} elseif ($replace) {
			unset(self::$headers[$have]);
			self::$headers[$name] = $value;
		} else {
			self::$headers[$have] .= ', ' . $value;
		}
		if ($replace) {
			self::dropLines($name);
		}
		self::$headerLines[] = array($name, $value);
	}

	/** Forget the headers_list() entries of one name, whatever its case. */
	private static function dropLines($name)
	{
		foreach (self::$headerLines as $i => $line) {
			if (strcasecmp($line[0], (string) $name) === 0) {
				unset(self::$headerLines[$i]);
			}
		}
		self::$headerLines = array_values(self::$headerLines);
	}

	/**
	 * Remove one header, as PHP's header_remove($name): every value sent
	 * under that name, whatever its letter case, so it is not sent at all.
	 * Set-Cookie takes the cookies with it, those sent with header() and
	 * those set with setcookie(), as PHP's own list holds both.
	 *
	 * Writing "Name:" with header() is not the same thing: that keeps the
	 * header and sends it with an empty value, which is how header_remove()
	 * used to be done here and why a removed Last-Modified still went out as
	 * "last-modified:" (2026-12-12).
	 */
	static function removeHeader($name)
	{
		$name = trim((string) $name);
		if (strcasecmp($name, 'Set-Cookie') === 0) {
			self::$rawCookies = array();
			self::forgetPlatformCookies();
			return;
		}
		while (($have = self::keyOf($name)) !== null) {
			unset(self::$headers[$have]);
		}
		self::dropLines($name);
	}

	/**
	 * Remove every header, as PHP's header_remove() with no name: the
	 * headers, the Set-Cookie lines and the setcookie() cookies. The status
	 * code stays, as it does under PHP.
	 */
	static function removeAllHeaders()
	{
		self::clearHeaders();
		self::forgetPlatformCookies();
	}

	/** Drop the cookies queued with setcookie() (Q_Response's list). */
	private static function forgetPlatformCookies()
	{
		if (method_exists('Q_Response', 'clearAllCookies')) {
			try { Q_Response::clearAllCookies(); return; } catch (Exception $e) { /* fall through */ }
		}
		if (property_exists('Q_Response', 'cookies') and is_array(Q_Response::$cookies)) {
			Q_Response::$cookies = array();
		}
	}

	/**
	 * The headers as PHP's headers_list() gives them: "Name: value", one
	 * entry per header still in force (two for header('X: a', false) and
	 * header('X: b', false)), then one per cookie.
	 */
	static function headersList()
	{
		$result = array();
		foreach (self::$headerLines as $line) {
			$result[] = $line[0] . ': ' . $line[1];
		}
		foreach (self::cookieHeaders() as $cookie) {
			$result[] = 'Set-Cookie: ' . $cookie;
		}
		return $result;
	}

	/** The key a header is kept under, whatever its case; null if it is not set. */
	private static function keyOf($name)
	{
		if (isset(self::$headers[$name])) return $name;
		foreach (self::$headers as $k => $v) {
			if (strcasecmp((string) $k, (string) $name) === 0) return $k;
		}
		return null;
	}

	/** Read one header back. */
	static function getHeader($name)
	{
		$k = self::keyOf($name);
		return $k === null ? null : self::$headers[$k];
	}

	/** Drop all accumulated headers. */
	static function clearHeaders()
	{
		self::$headers = array();
		self::$headerLines = array();
		self::$rawCookies = array();
	}

	/** Record a header emitted during this request. */
	static function header($header, $replace = true, $code = 0)
	{
		// A status line ("HTTP/1.1 201 Created") sets the code, it is not a
		// header. PHP's own header() works this way; splitting it on ':' would
		// emit a bogus header named after the whole line.
		if (strncasecmp($header, 'HTTP/', 5) === 0) {
			if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
				self::$code = (int) $m[1];
			}
			return;
		}
		$parts = explode(':', $header, 2);
		$name = trim($parts[0]);
		$value = isset($parts[1]) ? trim($parts[1]) : '';
		// Two Set-Cookie headers joined into one line with ", " are read by the
		// browser as one cookie whose attributes run into the second: the second
		// cookie is never set. A script that sends a cookie it deletes and one
		// it sets (header('Set-Cookie: a=; Max-Age=0', false), then
		// header('Set-Cookie: b=...', false)) lost the second one, every time.
		if (strcasecmp($name, 'Set-Cookie') === 0) {
			self::rawCookie($value, $replace);
			if ($code) { self::$code = $code; }
			return;
		}
		self::store($name, $value, $replace);
		// As PHP's header(): a WWW-Authenticate challenge makes the answer a
		// 401, unless the call names its own code.
		if (!$code && strcasecmp($name, 'WWW-Authenticate') === 0) {
			self::$code = 401;
		}
		if ($code) { self::$code = $code; }
	}

	/** Headers accumulated for this request. */
	static function getHeaders()
	{
		return self::$headers;
	}

	/**
	 * Keep one Set-Cookie line sent with header(). As PHP's header(): replace
	 * (the default) drops the Set-Cookie lines sent before it, false adds one.
	 */
	static function rawCookie($value, $replace = true)
	{
		$value = (string) $value;
		if ($replace) {
			self::$rawCookies = array();
		}
		if ($value !== '' && !preg_match('/[\r\n]/', $value)) {
			self::$rawCookies[] = $value;
		}
	}

	/** The Set-Cookie lines sent with header(), in order. */
	static function rawCookies()
	{
		return self::$rawCookies;
	}

	/** Cookie headers: those sent with header() first, then the Platform's (setcookie()). */
	static function cookieHeaders()
	{
		// Build the Set-Cookie strings HERE, from Q_Response::$cookies.
		//
		// That property is public static in BOTH the Platform's Q_Response and
		// this repo's shim, with the same tuple layout, so reading it is safe
		// in either mode. Calling a method instead is not: cookieHeaders()
		// exists only on the shim (fatal under --app), and sendCookieHeaders()
		// only invokes native setcookie() -- a no-op under CLI -- and returns
		// nothing, so it yields no headers at all.
		if (!property_exists('Q_Response', 'cookies')) {
			return self::$rawCookies;
		}
		$cookies = Q_Response::$cookies;
		if (!is_array($cookies)) {
			return self::$rawCookies;
		}
		$headers = self::$rawCookies;
		foreach ($cookies as $name => $args) {
			if (!is_array($args)) continue;
			$value    = $args[0] ?? '';
			$expires  = $args[1] ?? 0;
			$path     = $args[2] ?? '/';
			$domain   = $args[3] ?? '';
			$secure   = $args[4] ?? false;
			$httponly = $args[5] ?? false;
			$samesite = $args[6] ?? null;

			$parts = array(urlencode($name) . '=' . urlencode($value));
			if ($expires) {
				$parts[] = 'Expires=' . gmdate('D, d M Y H:i:s T', $expires);
				$parts[] = 'Max-Age=' . max(0, $expires - time());
			}
			$parts[] = 'Path=' . ($path ?: '/');
			if ($domain)   $parts[] = 'Domain=' . ($domain === true ? '' : $domain);
			if ($secure)   $parts[] = 'Secure';
			if ($httponly) $parts[] = 'HttpOnly';
			if ($samesite) $parts[] = 'SameSite=' . $samesite;
			$headers[] = implode('; ', $parts);
		}
		return $headers;
	}

	/**
	 * Set the code WITHOUT forwarding to Q_Response::code().
	 * responseCode() forwards, so callers reached from Q_Response::code()
	 * must use this instead or the two would call each other forever.
	 */
	static function setCode($code)
	{
		self::$code = (int) $code;
	}

	/** Get the response status code. */
	static function getStatusCode()
	{
		return self::$code;
	}

	/** Get or set the response code. Defers to the Platform's code() if present. */
	static function responseCode($code = null)
	{
		if ($code !== null) {
			self::$code = $code;
			if (method_exists('Q_Response', 'code')) {
				try { Q_Response::code($code); } catch (Exception $e) { /* non-fatal */ }
			}
		}
		return self::$code;
	}

	/** @var array|null what $_SERVER held of this process itself when the server started */
	protected static $processVariables = null;

	/**
	 * What $_SERVER holds of the process itself, in every request the same:
	 * as it was before any code of the project ran, and a name in the
	 * project's .env with the value it has there. The server asks for it
	 * first when it starts, which is when it is remembered.
	 *
	 * @method processVariables
	 * @static
	 * @return {array}
	 */
	static function processVariables()
	{
		static $names = array('PATH' => 1, 'HOME' => 1, 'LANG' => 1, 'USER' => 1, 'SHELL' => 1, 'TERM' => 1,
			'SHLVL' => 1, '_' => 1, 'argv' => 1, 'argc' => 1);
		if (self::$processVariables === null) self::$processVariables = array_intersect_key($_SERVER, $names);
		$variables = self::$processVariables;
		foreach (array_intersect_key(self::$environmentFile, $names) as $name => $values) $variables[$name] = $values[0];
		return $variables;
	}

	/** @var array name => array(value in the project's .env, value the process was given or false) */
	protected static $environmentFile = array();

	/**
	 * Set the variables of the project's .env. They win over the same names
	 * in the environment the process was given, which is remembered.
	 *
	 * @method environmentFile
	 * @static
	 * @param {array} $variables name => value
	 */
	static function environmentFile(array $variables)
	{
		foreach ($variables as $name => $value) self::$environmentFile[$name] = array($value, getenv($name));
		self::withoutEnvironmentFile(false);
	}

	/**
	 * The environment the process was given, without the project's .env: for
	 * a server that starts itself again, or a worker that is a program of its
	 * own. Both read the file again, and must not take its old values for
	 * given ones.
	 *
	 * @method givenEnvironment
	 * @static
	 * @return {array}
	 */
	static function givenEnvironment()
	{
		$env = getenv();
		if (!is_array($env)) $env = array();
		foreach (self::$environmentFile as $name => $values) {
			if (!isset($env[$name]) or $env[$name] !== $values[0]) continue;
			if ($values[1] === false) unset($env[$name]); else $env[$name] = $values[1];
		}
		return $env;
	}

	/**
	 * Take what came from the project's .env out of the environment for an
	 * application that reads its files itself, or put it back. A variable
	 * that has another value by now was set for this request and stays.
	 *
	 * @method withoutEnvironmentFile
	 * @static
	 * @param {boolean} $without
	 */
	static function withoutEnvironmentFile($without)
	{
		foreach (self::$environmentFile as $name => $values) {
			list($value, $given) = $values;
			if (!$without) {
				$_ENV[$name] = $_SERVER[$name] = $value;
				putenv("$name=$value");
				continue;
			}
			if (getenv($name) === $value) putenv($given === false ? $name : "$name=$given");
			if (isset($_ENV[$name]) and $_ENV[$name] === $value) {
				if ($given === false) unset($_ENV[$name]); else $_ENV[$name] = $given;
			}
			if (isset($_SERVER[$name]) and $_SERVER[$name] === $value) {
				if ($given === false) unset($_SERVER[$name]); else $_SERVER[$name] = $given;
			}
		}
	}
}
