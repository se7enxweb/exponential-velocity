<?php

/**
 * A large answer of a worker, in a file on its way to the client.
 *
 * What a script prints is collected and handed to the server when the script
 * is over. Past LIMIT bytes that is done with a file: the worker writes it
 * (Q_WebServer_Capture), tells the server its name, and is free for the next
 * request; the server sends it at the speed of the client, a piece at a time,
 * and neither of the two ever has the answer in its memory.
 *
 * The server trusts the worker with nothing but the name's random part: the
 * directory is its own idea, the name has one form, and what it opened must be
 * a regular file of the worker's own user and of the size stated. A server
 * running as root would otherwise read, or remove, for a worker what the
 * worker's user may not.
 *
 * @class Q_WebServer_AnswerFile
 * @static
 */
class Q_WebServer_AnswerFile
{
	/** Answers up to this many bytes are handed over in memory. */
	const LIMIT = 4194304;

	/** What is read from the file and given to one fwrite(). */
	const PIECE = 262144;

	const NAME = '/^qbix-answer-(\d+)-(\d+)-[0-9a-f]{24}$/';

	/** Answers being sent over HTTP/1.1, by socket. */
	protected static $sending = array();

	/**
	 * A new file, for the worker to write to.
	 * @method create
	 * @static
	 * @return {array|null} its handle and its name; null when there can be none
	 */
	static function create()
	{
		$pid = getmypid();
		$name = "qbix-answer-$pid-" . Q_WebServer_Body::startOf($pid) . '-' . bin2hex(random_bytes(12));
		$path = self::path($name);
		$mask = umask(0077);
		$h = @fopen($path, 'x+b');
		umask($mask);
		return $h ? array($h, $name) : null;
	}

	/** Whether the disk has room for $more bytes: Q.webserver.body.keepFree stays free. */
	static function room($more)
	{
		$free = @disk_free_space(Q_WebServer_Body::base());
		return $free === false or $free - $more >= Q_WebServer_Body::limit('keepFree');
	}

	static function path($name)
	{
		return Q_WebServer_Body::base() . DIRECTORY_SEPARATOR . $name;
	}

	/**
	 * Open the file a worker named, and remove its name: from here on it goes
	 * when the handle does.
	 * @method take
	 * @static
	 * @param {string} $name
	 * @param {integer} $size
	 * @param {integer|null} $uid the worker's user; null where there is none to compare
	 * @return {resource|null}
	 */
	static function take($name, $size, $uid = null)
	{
		if (!is_string($name) or !preg_match(self::NAME, $name)) return null;
		$path = self::path($name);
		// "n": a pipe of that name must not hold the server up.
		$h = @fopen($path, DIRECTORY_SEPARATOR === '/' ? 'rbn' : 'rb');
		if (!$h) return null;
		$s = fstat($h);
		if (!$s or ($s['mode'] & 0170000) !== 0100000 or $s['size'] !== $size
			or ($uid !== null and $s['uid'] !== $uid)) {
			fclose($h);
			return null;
		}
		if (!@unlink($path)) self::$later[] = $path;   // Windows: not while it is open
		return $h;
	}

	/** Files whose name could not be removed yet. */
	protected static $later = array();

	/**
	 * Send an answer over HTTP/1.1 without holding up anybody else, then close
	 * the connection.
	 * @method send
	 * @static
	 * @param {resource} $client
	 * @param {string} $head the status line and the headers, with the empty line
	 * @param {resource} $file
	 * @param {integer} $size
	 */
	static function send($client, $head, $file, $size)
	{
		$key = (int) $client;
		stream_set_blocking($client, false);
		self::$sending[$key] = array('client' => $client, 'file' => $file, 'left' => $size,
			'out' => $head, 'at' => 0, 'moved' => microtime(true), 'w' => null, 't' => null);
		self::$sending[$key]['w'] = Q_Evented::onWritable($client, function () use ($key) { self::pump($key); });
		self::watch($key);
	}

	/** Q.webserver.timeout.send: how long a client may take nothing at all. */
	protected static function watch($key)
	{
		$limit = max(1, (float) Q_Config::get('Q', 'webserver', 'timeout', 'send', 60));
		self::$sending[$key]['t'] = Q_Evented::delay($limit, function () use ($key, $limit) {
			if (!isset(self::$sending[$key])) return;
			self::$sending[$key]['t'] = null;
			if (microtime(true) - self::$sending[$key]['moved'] >= $limit) self::finish($key);
			else self::watch($key);
		});
	}

	protected static function pump($key)
	{
		if (!isset(self::$sending[$key])) return;
		$s =& self::$sending[$key];
		if ($s['at'] >= strlen($s['out'])) {
			$s['at'] = 0;
			$s['out'] = $s['left'] > 0 ? (string) fread($s['file'], min(self::PIECE, $s['left'])) : '';
			$s['left'] -= strlen($s['out']);
			if ($s['out'] === '') { self::finish($key); return; }
		}
		$n = @fwrite($s['client'], $s['at'] ? substr($s['out'], $s['at']) : $s['out']);
		if ($n === false or ($n === 0 and feof($s['client']))) { self::finish($key); return; }
		if ($n > 0) $s['moved'] = microtime(true);
		$s['at'] += $n;
		if ($s['at'] >= strlen($s['out']) and $s['left'] <= 0) self::finish($key);
	}

	protected static function finish($key)
	{
		$s = self::$sending[$key];
		unset(self::$sending[$key]);
		if ($s['w'] !== null) Q_Evented::cancel($s['w']);
		if ($s['t'] !== null) Q_Evented::cancel($s['t']);
		if (is_resource($s['file'])) fclose($s['file']);
		if (is_resource($s['client'])) {
			@stream_socket_shutdown($s['client'], STREAM_SHUT_WR);
			@fclose($s['client']);
		}
		foreach (self::$later as $i => $path) if (@unlink($path)) unset(self::$later[$i]);
	}

	/** Whether any answer is still being sent. */
	static function busy()
	{
		return (bool) self::$sending;
	}

	/** In a process forked to stay: these connections and files are the server's. */
	static function closeAll()
	{
		foreach (self::$sending as $s) {
			if (is_resource($s['file'])) @fclose($s['file']);
			if (is_resource($s['client'])) Q_WebServer::releaseInherited($s['client']);
		}
		self::$sending = array();
	}

	/**
	 * Remove what workers that are gone left behind: those of one that just
	 * ended, or, when a server starts, of all that no longer run.
	 * @method sweep
	 * @static
	 * @param {integer|null} $pid
	 */
	static function sweep($pid = null)
	{
		foreach ((array) @scandir(Q_WebServer_Body::base()) as $name) {
			if (!preg_match(self::NAME, (string) $name, $m)) continue;
			if ($pid !== null ? (int) $m[1] !== $pid : Q_WebServer_Body::alive((int) $m[1], (int) $m[2])) continue;
			@unlink(self::path($name));
		}
	}
}
