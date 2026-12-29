<?php

/**
 * Entry scripts that run in a fresh PHP process of their own, not in the warm
 * worker.
 *
 * A persistent worker includes the script it is handed into a process that
 * already holds the application: the warm-up loaded its classes and functions
 * and every earlier request left its globals and statics to be put back. That
 * is what makes the front controller fast, and it is right for every script
 * written to be run that way. An application's other entry scripts were often
 * not: Exponential's SOAP and WebDAV servers (index_soap.php, index_webdav.php
 * and their old names soap.php and webdav.php) declare functions at the top
 * level that the kernel the warm-up loaded declares too, so in a warm worker
 * the script ends at its first line with "Cannot redeclare function", every
 * time. Under PHP-FPM each request starts from nothing and they work.
 *
 * The scripts listed here are run as PHP-FPM would run them: by php-cgi of the
 * same build as the server (the binary next to PHP_BINARY), as the worker's
 * own user, in the script's directory, with the CGI variables the request
 * calls for (SCRIPT_FILENAME, SCRIPT_NAME, PATH_INFO, PHP_SELF, REQUEST_URI,
 * the HTTP_* headers, CONTENT_TYPE and CONTENT_LENGTH), the body on standard
 * input (php://input for a SOAP POST or a WebDAV PUT), and the server's own
 * settings that decide what a script may do (open_basedir, memory_limit, the
 * error log, the session store ...). Every method is passed on as it came:
 * POST, PUT, DELETE, OPTIONS and WebDAV's PROPFIND, PROPPATCH, MKCOL, COPY,
 * MOVE, LOCK and UNLOCK. Its status, headers (each Set-Cookie its own line)
 * and body are the response.
 *
 * Why php-cgi and not a fork of the worker, or a FastCGI request to the site's
 * PHP-FPM: a fork inherits everything the worker holds, which is the very
 * thing that breaks these scripts; a PHP-FPM pool is not there for every site
 * Velocity serves (the reason it serves them), and when it is it may be
 * another PHP version, user or set of settings. php-cgi is part of every PHP
 * build, runs nothing but the one script, and is started from the worker, so
 * the server's event loop never waits for it and a site whose pool runs as
 * its own user runs it as that user.
 *
 *   "Q": { "webserver": {
 *     "scripts": ["/index.php", "/index_soap.php", "/index_webdav.php"],
 *     "freshProcess": {
 *       "scripts": ["/index_soap.php", "/soap.php", "/index_webdav.php", "/webdav.php"],
 *       "binary": "/opt/plesk/php/8.4/bin/php-cgi",   (optional; the default is found)
 *       "timeout": 120,                               (optional; requestTimeout less a second)
 *       "ini": ["upload_tmp_dir"]                     (optional; settings passed on besides the usual)
 *     }
 *   } }
 *
 * A listed script still has to be allowed to run at all: Q.webserver.scripts
 * (when set) decides that, before this class is asked.
 *
 * @class Q_WebServer_FreshProcess
 * @static
 */
class Q_WebServer_FreshProcess
{
	/** Settings of the server passed on to the script's process, besides those in freshProcess.ini. */
	static $ini = array(
		'open_basedir', 'memory_limit', 'error_reporting', 'display_errors', 'display_startup_errors',
		'log_errors', 'error_log', 'default_charset', 'date.timezone', 'include_path',
		'session.save_handler', 'session.save_path', 'session.name', 'session.gc_maxlifetime',
		'upload_max_filesize', 'post_max_size', 'max_input_vars', 'max_input_time', 'upload_tmp_dir',
		'sys_temp_dir', 'disable_functions', 'expose_php', 'short_open_tag', 'output_buffering',
		'zend.exception_ignore_args', 'mbstring.language', 'pcre.jit',
	);

	/** @var string|false|null the php-cgi found, false when there is none */
	static $binary = null;

	/** @var array script paths already warned about (no php-cgi) */
	private static $warned = array();

	/**
	 * Whether a script is to run in a fresh process: its path under the
	 * document root (as the request named it, "/index_soap.php") is listed in
	 * Q.webserver.freshProcess.scripts.
	 * @method wants
	 * @static
	 * @param {string} $scriptName The script's path under the document root
	 * @return {boolean}
	 */
	static function wants($scriptName)
	{
		$list = Q_Config::get('Q', 'webserver', 'freshProcess', 'scripts', null);
		if (!is_array($list) or !$list) return false;
		$name = '/' . ltrim(str_replace('\\', '/', (string) $scriptName), '/');
		foreach ($list as $script) {
			if (!is_string($script) or $script === '') continue;
			if ('/' . ltrim(str_replace('\\', '/', $script), '/') === $name) return true;
		}
		return false;
	}

	/**
	 * The php-cgi to run scripts with: Q.webserver.freshProcess.binary, else the
	 * one beside the PHP running the server (same version, same extensions).
	 * Never a php-cgi from PATH, which may be another PHP altogether.
	 * @method binary
	 * @static
	 * @return {string|false}
	 */
	static function binary()
	{
		if (self::$binary !== null) return self::$binary;
		$configured = Q_Config::get('Q', 'webserver', 'freshProcess', 'binary', null);
		if (is_string($configured) and $configured !== '') {
			return self::$binary = self::usable($configured) ? $configured : false;
		}
		$dir = dirname((string) PHP_BINARY);
		$names = array('php-cgi', 'php-cgi' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-cgi', 'php-cgi.exe');
		foreach ($names as $n) {
			$candidate = $dir . DIRECTORY_SEPARATOR . $n;
			if (self::usable($candidate)) return self::$binary = $candidate;
		}
		return self::$binary = false;
	}

	/**
	 * Whether a path is a php-cgi that runs. Under open_basedir (a server
	 * started with the site's own, as vcc starts it) the binary's directory
	 * cannot be looked at, so is_file() says no for a binary that is there;
	 * running it is not restricted by open_basedir, so it is asked to say
	 * what it is instead.
	 * @method usable
	 * @static
	 * @param {string} $path
	 * @return {boolean}
	 */
	static function usable($path)
	{
		if (@is_file($path) and @is_executable($path)) return true;
		if ((string) ini_get('open_basedir') === '') return false;
		$pipes = array();
		$p = @proc_open(array($path, '-n', '-v'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		if (!is_resource($p)) return false;
		$out = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		return proc_close($p) === 0 and stripos($out, '(cgi') !== false;
	}

	/**
	 * The command line: the binary and the server's settings as -d options.
	 * @method command
	 * @static
	 * @param {string} $binary
	 * @param {integer} $timeout
	 * @return {array}
	 */
	static function command($binary, $timeout)
	{
		$cmd = array($binary);
		$names = self::$ini;
		$extra = Q_Config::get('Q', 'webserver', 'freshProcess', 'ini', array());
		if (is_array($extra)) {
			foreach ($extra as $n) if (is_string($n) and $n !== '') $names[] = $n;
		}
		foreach (array_unique($names) as $name) {
			$value = ini_get($name);
			if ($value === false) continue;   // not a setting of this build
			if (preg_match('/[\r\n\0]/', (string) $value)) continue;
			$cmd[] = '-d';
			$cmd[] = $name . '=' . $value;
		}
		// The script's own limit, as PHP-FPM's request_terminate_timeout would be.
		$cmd[] = '-d';
		$cmd[] = 'max_execution_time=' . max(1, (int) $timeout);
		// One script, then the process ends: an opcode cache would be built for
		// nothing (and its JIT warns about extensions such as uopz each time).
		$cmd[] = '-d';
		$cmd[] = 'opcache.enable=0';
		return $cmd;
	}

	/**
	 * The CGI environment of one request.
	 *
	 * $req is the request as the server hands it to a worker: method, uri,
	 * query, headers, body, scriptFilename, scriptName, pathInfo,
	 * documentRoot, serverPort, remoteAddr, remotePort, https, forwardedHttps.
	 * @method environment
	 * @static
	 * @param {array} $req
	 * @return {array}
	 */
	static function environment(array $req)
	{
		$headers = is_array($req['headers'] ?? null) ? $req['headers'] : array();
		$host = (string) ($headers['host'] ?? 'localhost');
		if ($host !== '' and $host[0] === '[') {
			$end = strpos($host, ']');
			$serverName = $end !== false ? substr($host, 0, $end + 1) : $host;
		} else {
			$colon = strrpos($host, ':');
			$serverName = $colon !== false ? substr($host, 0, $colon) : $host;
		}
		$https = !empty($req['https']) || !empty($req['forwardedHttps']);
		$docRoot = rtrim((string) ($req['documentRoot'] ?? ''), '/\\');
		$scriptName = (string) ($req['scriptName'] ?? ('/' . basename((string) $req['scriptFilename'])));
		$pathInfo = (string) ($req['pathInfo'] ?? '');
		$body = (string) ($req['body'] ?? '');
		$now = microtime(true);
		$env = array(
			'REDIRECT_STATUS'    => '200',
			'GATEWAY_INTERFACE'  => 'CGI/1.1',
			'SERVER_SOFTWARE'    => 'QbixServer/' . (class_exists('Q_WebServer', false) ? Q_WebServer::version() : ''),
			'SERVER_PROTOCOL'    => 'HTTP/1.1',
			'SERVER_NAME'        => $serverName,
			'SERVER_PORT'        => (string) ($req['serverPort'] ?? ($https ? '443' : '80')),
			'REQUEST_METHOD'     => (string) $req['method'],
			'REQUEST_URI'        => (string) $req['uri'],
			'QUERY_STRING'       => (string) ($req['query'] ?? ''),
			'SCRIPT_FILENAME'    => (string) $req['scriptFilename'],
			'SCRIPT_NAME'        => $scriptName,
			'PHP_SELF'           => $scriptName . $pathInfo,
			'DOCUMENT_ROOT'      => $docRoot,
			'DOCUMENT_URI'       => $scriptName . $pathInfo,
			'REMOTE_ADDR'        => (string) ($req['remoteAddr'] ?? '127.0.0.1'),
			'REMOTE_PORT'        => (string) ($req['remotePort'] ?? 0),
			'REQUEST_SCHEME'     => $https ? 'https' : 'http',
			'REQUEST_TIME'       => (string) (int) $now,
			'REQUEST_TIME_FLOAT' => sprintf('%.4F', $now),
		);
		if ($https) $env['HTTPS'] = 'on';
		if ($pathInfo !== '') {
			$env['PATH_INFO'] = $pathInfo;
			$env['PATH_TRANSLATED'] = $docRoot . $pathInfo;
		}
		foreach ($headers as $k => $v) {
			if (!is_string($k) or !preg_match('/^[A-Za-z0-9-]+$/', $k)) continue;
			if (is_array($v)) $v = implode(', ', $v);
			$v = (string) $v;
			if (preg_match('/[\r\n\0]/', $v)) continue;
			$key = strtoupper(str_replace('-', '_', $k));
			// httpoxy: a Proxy header is never HTTP_PROXY, which HTTP clients read as their proxy.
			if ($key === 'PROXY') continue;
			if ($key === 'CONTENT_TYPE' or $key === 'CONTENT_LENGTH') continue;
			$env['HTTP_' . $key] = $v;
		}
		if (isset($headers['content-type'])) $env['CONTENT_TYPE'] = (string) $headers['content-type'];
		// The body as it is now: a chunked request has no Content-Length, and
		// the server has decoded it already.
		$size = strlen($body);
		if (!empty($req['bodyStream'])) $size = (int) (fstat($req['bodyStream'])['size'] ?? 0);
		if ($size > 0 or isset($headers['content-length'])) $env['CONTENT_LENGTH'] = (string) $size;
		$auth = (string) ($headers['authorization'] ?? '');
		if (stripos($auth, 'Basic ') === 0) {
			$decoded = base64_decode(substr($auth, 6), true);
			if ($decoded !== false and strpos($decoded, ':') !== false) {
				list($user, $pass) = explode(':', $decoded, 2);
				$env['PHP_AUTH_USER'] = $user;
				$env['PHP_AUTH_PW'] = $pass;
				$env['AUTH_TYPE'] = 'Basic';
			}
		}
		foreach (array('PATH', 'HOME', 'LANG', 'TMPDIR', 'TEMP', 'TMP', 'SYSTEMROOT', 'PHPRC', 'PHP_INI_SCAN_DIR') as $name) {
			$v = getenv($name);
			if ($v !== false) $env[$name] = $v;
		}
		return $env;
	}

	/**
	 * Run one request's script in a fresh process. Returns the response as a
	 * worker returns it: status, body, headers, cookies; null when there is
	 * no php-cgi to run it with (the caller runs it as before).
	 * @method run
	 * @static
	 * @param {array} $req as a worker is sent it; 'bodyStream' is the body when it is in a file,
	 *  'answerFile' says that a large answer may be returned as 'file' (Q_WebServer_Spool::release())
	 * @return {array|null}
	 */
	static function run(array $req)
	{
		$binary = self::binary();
		if ($binary === false) {
			$s = (string) ($req['scriptName'] ?? '');
			if (!isset(self::$warned[$s])) {
				self::$warned[$s] = true;
				error_log("Q.webserver.freshProcess: no php-cgi beside " . PHP_BINARY
					. " (set Q.webserver.freshProcess.binary); $s runs in the worker");
			}
			return null;
		}
		$timeout = self::timeout();
		$cmd = self::command($binary, $timeout);
		$env = self::environment($req);
		$cwd = dirname((string) $req['scriptFilename']);
		if (!is_dir($cwd)) $cwd = null;
		$pipes = array();
		// A large body is in a file (Q_WebServer_Body), which becomes the
		// script's standard input as it is.
		$file = $req['bodyStream'] ?? null;
		if ($file) rewind($file);
		$proc = @proc_open($cmd, array(0 => $file ?: array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
			$pipes, $cwd, $env);
		if (!is_resource($proc)) {
			error_log('Q.webserver.freshProcess: could not start ' . $binary);
			return self::answer(502, 'Bad Gateway');
		}
		$body = (string) ($req['body'] ?? '');
		$out = '';
		$rest = null;    // the body, for a caller that can take a file
		$err = '';
		foreach ($pipes as $p) stream_set_blocking($p, false);
		$in = $pipes[0] ?? null;
		if ($in and $body === '') { fclose($in); $in = null; }
		$written = 0;
		$deadline = microtime(true) + $timeout;
		$open = array(1 => $pipes[1], 2 => $pipes[2]);
		$timedOut = false;
		// Written and read together: a script that answers before it has read
		// all of a large body would otherwise wait on us while we wait on it.
		while ($open) {
			$left = $deadline - microtime(true);
			if ($left <= 0) { $timedOut = true; break; }
			$r = array_values($open);
			$w = $in ? array($in) : null;
			$e = null;
			$n = @stream_select($r, $w, $e, (int) $left, (int) (($left - (int) $left) * 1000000));
			if ($n === false) break;
			if ($n === 0) continue;
			if ($w) {
				$chunk = @fwrite($in, substr($body, $written, 65536));
				if ($chunk === false) { fclose($in); $in = null; }
				else {
					$written += $chunk;
					if ($written >= strlen($body)) { fclose($in); $in = null; }
				}
			}
			foreach ($r as $p) {
				$data = fread($p, 65536);
				if ($p === $pipes[1]) {
					if ($rest) $rest->add((string) $data);
					else {
						$out .= (string) $data;
						if (!empty($req['answerFile']) and strlen($out) > 1048576 and ($end = self::headEnd($out))) {
							$rest = new Q_WebServer_Spool();
							$rest->add((string) substr($out, $end));
							$out = substr($out, 0, $end);
						}
					}
				}
				else if (strlen($err) < 65536) $err .= (string) $data;
				if (($data === '' or $data === false) and feof($p)) {
					fclose($p);
					foreach ($open as $k => $q) if ($q === $p) unset($open[$k]);
				}
			}
		}
		if ($in) @fclose($in);
		foreach ($open as $p) @fclose($p);
		if ($timedOut) {
			@proc_terminate($proc, 9);
			proc_close($proc);
			error_log('Q.webserver.freshProcess: ' . ($req['scriptName'] ?? '') . " ran past {$timeout}s and was stopped");
			return self::answer(504, 'Gateway Timeout');
		}
		$exit = proc_close($proc);
		if (trim($err) !== '') {
			error_log('Q.webserver.freshProcess: ' . ($req['scriptName'] ?? '') . ': ' . trim(substr($err, 0, 4000)));
		}
		if ($out === '') {
			return self::answer($exit === 0 ? 200 : 500, $exit === 0 ? '' : 'Internal Server Error');
		}
		$answer = self::parse($out);
		if ($rest and $rest->lost) {
			error_log('no room on the disk for the answer of ' . ($req['scriptName'] ?? '') . ' (Q.webserver.body.keepFree)');
			return self::answer(503, 'Service Unavailable');
		}
		if ($rest and $rest->inFile()) $answer['file'] = $rest->release();
		elseif ($rest) $answer['body'] = $rest->text();
		return $answer;
	}

	/** Where the body of a CGI response begins; 0 when its headers have not ended. */
	private static function headEnd($out)
	{
		$end = strpos($out, "\r\n\r\n");
		$lf = strpos($out, "\n\n");
		if ($end === false or ($lf !== false and $lf < $end)) return $lf === false ? 0 : $lf + 2;
		return $end + 4;
	}

	/**
	 * How long a script may run: freshProcess.timeout, else a second less
	 * than Q.webserver.requestTimeout (the server stops waiting for the worker
	 * then), else 300.
	 * @method timeout
	 * @static
	 * @return {integer}
	 */
	static function timeout()
	{
		$t = (int) Q_Config::get('Q', 'webserver', 'freshProcess', 'timeout', 0);
		if ($t > 0) return $t;
		$request = (int) Q_Config::get('Q', 'webserver', 'requestTimeout', 30);
		return $request > 1 ? $request - 1 : 300;
	}

	/**
	 * A CGI response (headers, a blank line, the body) as a worker's answer.
	 * "Status:" gives the status; a Location without one is 302, as in
	 * PHP-FPM; each Set-Cookie is kept as its own line; other repeated headers
	 * are joined with ", ".
	 * @method parse
	 * @static
	 * @param {string} $out
	 * @return {array}
	 */
	static function parse($out)
	{
		$end = strpos($out, "\r\n\r\n");
		$sep = 4;
		$lf = strpos($out, "\n\n");
		if ($end === false or ($lf !== false and $lf < $end)) { $end = $lf; $sep = 2; }
		if ($end === false) {
			return array('status' => 200, 'body' => $out, 'headers' => array(), 'cookies' => array());
		}
		$status = 200;
		$headers = array();
		$cookies = array();
		$hasStatus = false;
		foreach (explode("\n", substr($out, 0, $end)) as $line) {
			$line = rtrim($line, "\r");
			$colon = strpos($line, ':');
			if ($colon === false) continue;
			$name = trim(substr($line, 0, $colon));
			$value = trim(substr($line, $colon + 1));
			if ($name === '' or !preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name)) continue;
			$lower = strtolower($name);
			if ($lower === 'status') {
				$status = (int) $value ?: 200;
				$hasStatus = true;
				continue;
			}
			if ($lower === 'set-cookie') { $cookies[] = $value; continue; }
			$found = null;
			foreach ($headers as $k => $v) if (strtolower($k) === $lower) { $found = $k; break; }
			if ($found !== null) $headers[$found] .= ', ' . $value;
			else $headers[$name] = $value;
			if ($lower === 'location' and !$hasStatus and $status === 200) $status = 302;
		}
		return array('status' => $status, 'body' => (string) substr($out, $end + $sep),
			'headers' => $headers, 'cookies' => $cookies);
	}

	/** A short answer of the server's own. */
	private static function answer($status, $text)
	{
		return array('status' => $status, 'body' => $text,
			'headers' => array('Content-Type' => 'text/plain; charset=utf-8'), 'cookies' => array());
	}
}
