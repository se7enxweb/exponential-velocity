<?php

/**
 * @module Q
 */

/**
 * Answers on their way to HTTP/1.1 clients, sent by the process that serves
 * every connection.
 *
 * That process may never wait for one client. What a socket does not take at
 * once stays here and goes out as the client reads it, while everybody else is
 * served. Until it has gone, nothing further is read from that connection.
 *
 * Only the process that called begin() sends this way. A process forked for
 * one request has nothing else to do and waits (Q_WebServer::writeAll()).
 *
 * @class Q_WebServer_Outbox
 */
class Q_WebServer_Outbox
{
	/** How much one fwrite() is given. */
	const PIECE = 262144;

	/** How many of them one client may have before the others get their turn. */
	const PIECES = 1;

	/** The same for a client whose answer waits in a file, once memory is short. TLS needs 16 KB. */
	const SMALL_PIECE = 32768;

	/** What one client's answers may take in memory here; more goes to a temporary file. */
	const MEMORY_EACH = 4194304;

	/** What all of them may take at most (see limit()). */
	const MEMORY_ALL = 67108864;

	/** The process whose connections these are; 0: none, everything is written at once. */
	protected static $pid = 0;

	/**
	 * What waits, by connection: client; parts, each a string ('s', sent up
	 * to 'at') or a file ('f', with 'left' bytes to go); when the client last
	 * took something; whether to close it, or what to do, once all has gone.
	 */
	protected static $queues = array();

	/** Bytes waiting in memory. */
	protected static $held = 0;

	/** What limit() found. */
	protected static $limit = null;

	/** Clients closed before they had everything, and when that was last said. */
	protected static $cut = 0;
	protected static $cutSaid = 0;

	/** From here on this process serves many connections. */
	static function begin()
	{
		self::$pid = getmypid();
	}

	/** Whether this process is the one that must not wait. */
	static function active()
	{
		return self::$pid !== 0 and self::$pid === getmypid();
	}

	/**
	 * Send a string, after whatever waits for this client already.
	 * @method send
	 * @static
	 * @param {resource} $client
	 * @param {string} $data
	 * @return {boolean} false when the client is gone
	 */
	static function send($client, $data)
	{
		if (!is_resource($client)) return false;
		if ($data === '') return true;
		return self::add($client, array('s' => $data, 'at' => 0));
	}

	/**
	 * Send the first $size bytes of an open file from where it stands. The
	 * handle is closed here.
	 * @method sendFile
	 * @static
	 * @param {resource} $client
	 * @param {resource} $file
	 * @param {integer} $size
	 * @return {boolean} false when the client is gone
	 */
	static function sendFile($client, $file, $size)
	{
		if (!is_resource($client)) {
			fclose($file);
			return false;
		}
		if ($size <= 0) {
			fclose($file);
			return true;
		}
		return self::add($client, array('f' => $file, 'left' => $size));
	}

	/** Whether something waits for this client (a stream or its number). */
	static function waits($client)
	{
		return isset(self::$queues[(int) $client]);
	}

	/** Whether anything waits for anybody. */
	static function busy()
	{
		return (bool) self::$queues;
	}

	/** What waits, by connection. */
	static function connections()
	{
		return self::$queues;
	}

	/** How many bytes wait for this client. */
	static function size($client)
	{
		$n = 0;
		foreach (self::$queues[(int) $client]['parts'] ?? array() as $part) {
			$n += isset($part['s']) ? strlen($part['s']) - $part['at'] : $part['left'];
		}
		return $n;
	}

	/**
	 * Close a connection, once what waits for it has gone.
	 * @method close
	 * @static
	 * @param {resource} $client
	 */
	static function close($client)
	{
		if (!is_resource($client)) return;
		$key = (int) $client;
		if (isset(self::$queues[$key]) and self::active()) {
			self::$queues[$key]['close'] = true;
			self::$queues[$key]['then'] = null;
			return;
		}
		@fclose($client);
	}

	/**
	 * Call something once all that waits for this client has gone; never when
	 * the client leaves before that.
	 * @method then
	 * @static
	 * @param {resource} $client one that waits() is true for
	 * @param {callable} $callback
	 */
	static function then($client, $callback)
	{
		self::$queues[(int) $client]['then'] = $callback;
	}

	/** What all answers waiting here may take in memory: an eighth of PHP's memory_limit, at most 64 MB. */
	protected static function limit()
	{
		if (self::$limit === null) {
			$m = trim((string) ini_get('memory_limit'));
			$units = array('k' => 1024, 'm' => 1048576, 'g' => 1073741824);
			$bytes = (int) $m * ($units[strtolower(substr($m, -1))] ?? 1);
			self::$limit = $bytes > 0 ? min(self::MEMORY_ALL, (int) ($bytes / 8)) : self::MEMORY_ALL;
		}
		return self::$limit;
	}

	/** @ignore */
	protected static function add($client, $part)
	{
		$key = (int) $client;
		if (isset(self::$queues[$key]) and isset($part['s']) and self::join($key, $part['s'])) return self::settle($key);
		if (isset($part['s'])) self::$held += strlen($part['s']);
		if (isset(self::$queues[$key])) {
			self::$queues[$key]['parts'][] = $part;
			return self::settle($key);
		}
		stream_set_blocking($client, false);
		self::$queues[$key] = array('client' => $client, 'parts' => array($part),
			'moved' => microtime(true), 'close' => false, 'then' => null, 'w' => null, 't' => null);
		return self::pump($key);
	}

	/**
	 * Put a string behind the last part, where that is one of ours: an answer
	 * that comes in many pieces is not to become as many parts, and files.
	 * @return {boolean} false: it has to be a part of its own
	 */
	protected static function join($key, $data)
	{
		$parts =& self::$queues[$key]['parts'];
		$last = count($parts) - 1;
		if (isset($parts[$last]['s'])) {
			$parts[$last]['s'] .= $data;
			self::$held += strlen($data);
			return true;
		}
		if (empty($parts[$last]['own'])) return false;
		$file = $parts[$last]['f'];
		$at = ftell($file);
		fseek($file, 0, SEEK_END);
		$end = ftell($file);
		$ok = @fwrite($file, $data) === strlen($data);
		if (!$ok) ftruncate($file, $end);
		else $parts[$last]['left'] += strlen($data);
		fseek($file, $at);
		return $ok;
	}

	/**
	 * Send what the client takes now.
	 * @return {boolean} false when it is gone
	 */
	protected static function pump($key)
	{
		if (!isset(self::$queues[$key])) return false;
		$q =& self::$queues[$key];
		if (!is_resource($q['client'])) return self::drop($key);
		for ($i = 0; $i < self::PIECES and $q['parts']; ++$i) {
			if (isset($q['parts'][0]['f'])) {
				$file =& $q['parts'][0];
				$piece = (string) stream_get_contents($file['f'],
					min(self::$held > self::limit() / 2 ? self::SMALL_PIECE : self::PIECE, $file['left']));
				// Shorter than was announced: the client must not take what
				// comes next for the rest of it.
				if ($piece === '') return self::drop($key);
				$file['left'] -= strlen($piece);
				if ($file['left'] <= 0) {
					fclose($file['f']);
					array_shift($q['parts']);
				}
				unset($file);
				array_unshift($q['parts'], array('s' => $piece, 'at' => 0));
				self::$held += strlen($piece);
				unset($piece);
			}
			$part =& $q['parts'][0];
			$size = strlen($part['s']);
			$n = @fwrite($q['client'], ($part['at'] === 0 and $size <= self::PIECE)
				? $part['s'] : substr($part['s'], $part['at'], self::PIECE));
			if ($n === false) return self::drop($key);
			if ($n === 0) {
				unset($part);
				// A TLS connection that ended says so only here.
				$meta = stream_get_meta_data($q['client']);
				if (!empty($meta['crypto']) and !empty($meta['eof'])) return self::drop($key);
				break;
			}
			$q['moved'] = microtime(true);
			$part['at'] += $n;
			$done = $part['at'] >= $size;
			unset($part);
			if ($done) {
				self::$held -= $size;
				array_shift($q['parts']);
			}
		}
		if (!$q['parts']) {
			$then = $q['then'];
			$close = $q['close'];
			$client = $q['client'];
			unset($q);
			self::forget($key);
			if ($close) @fclose($client);
			elseif ($then) call_user_func($then);
			return true;
		}
		if ($q['w'] === null) {
			$q['w'] = Q_Evented::onWritable($q['client'], function () use ($key) { self::pump($key); });
			self::watch($key);
		}
		unset($q);
		return self::settle($key);
	}

	/**
	 * Keep what waits in memory within its bounds: beyond them, the last part
	 * of this queue goes to a temporary file.
	 * @return {boolean} false when there was no room anywhere and the client was let go
	 */
	protected static function settle($key)
	{
		$parts =& self::$queues[$key]['parts'];
		$last = count($parts) - 1;
		if (!isset($parts[$last]['s'])) return true;
		$size = strlen($parts[$last]['s']);
		if (self::$held <= self::limit() and $size - $parts[$last]['at'] <= self::MEMORY_EACH) return true;
		// The next bytes stay: TLS wants to see the same ones again.
		$from = $parts[$last]['at'] + self::SMALL_PIECE;
		if ($from >= $size) return true;
		$file = @tmpfile();
		if ($file and DIRECTORY_SEPARATOR === '/') @unlink(stream_get_meta_data($file)['uri']);
		for ($at = $from; $file and $at < $size; $at += self::PIECE) {
			$piece = substr($parts[$last]['s'], $at, self::PIECE);
			if (@fwrite($file, $piece) !== strlen($piece)) {
				fclose($file);
				$file = null;
			}
		}
		if (!$file) return self::$held <= 2 * self::limit() ? true : self::cut($key, 'no room for its answer');
		rewind($file);
		$parts[$last] = array('s' => substr($parts[$last]['s'], $parts[$last]['at'], self::SMALL_PIECE), 'at' => 0);
		$parts[] = array('f' => $file, 'left' => $size - $from, 'own' => true);
		self::$held += self::SMALL_PIECE - $size;
		return true;
	}

	/** Q.webserver.timeout.send: how long a client may take nothing at all. */
	protected static function watch($key)
	{
		$limit = max(1, (float) Q_Config::get('Q', 'webserver', 'timeout', 'send', 60));
		self::$queues[$key]['t'] = Q_Evented::delay($limit, function () use ($key, $limit) {
			if (!isset(self::$queues[$key])) return;
			self::$queues[$key]['t'] = null;
			// A socket is called writable only when a good part of its buffer
			// is free. Try: a client that reads slowly has taken something.
			if (!self::pump($key) or !isset(self::$queues[$key])) return;
			if (microtime(true) - self::$queues[$key]['moved'] >= $limit) self::cut($key, "it took nothing for {$limit}s");
			else self::watch($key);
		});
	}

	/** Close a connection with part of an answer unsent, and say so. */
	protected static function cut($key, $why)
	{
		++self::$cut;
		if (microtime(true) - self::$cutSaid >= 10) {
			fwrite(STDERR, sprintf("  %d connection(s) closed before the client had its whole answer; the last: %s\n",
				self::$cut, $why));
			self::$cut = 0;
			self::$cutSaid = microtime(true);
		}
		return self::drop($key);
	}

	/** The client is gone, or its time is over. */
	protected static function drop($key)
	{
		$client = self::$queues[$key]['client'];
		self::forget($key);
		Q_WebServer::closeClient($key);
		if (is_resource($client)) @fclose($client);
		// Nobody is left to read what a process still writes for it.
		if (isset(Q_WebServer_Upstream::$relays[$key]['done'])) Q_WebServer_Upstream::finish($key);
		return false;
	}

	/** @ignore */
	protected static function forget($key)
	{
		$q = self::$queues[$key];
		unset(self::$queues[$key]);
		if ($q['w'] !== null) Q_Evented::cancel($q['w']);
		if ($q['t'] !== null) Q_Evented::cancel($q['t']);
		foreach ($q['parts'] as $part) {
			if (isset($part['s'])) self::$held -= strlen($part['s']);
			elseif (is_resource($part['f'])) fclose($part['f']);
		}
	}

	/** The server ends: close what is left. */
	static function dropAll()
	{
		if (self::$queues) {
			fwrite(STDERR, sprintf("  stopping: %d connection(s) closed before the client had its whole answer\n",
				count(self::$queues)));
		}
		foreach (array_keys(self::$queues) as $key) self::drop($key);
	}

	/**
	 * In a process forked to stay: these connections are the server's.
	 * @return {integer} how many there were
	 */
	static function release()
	{
		$n = 0;
		foreach (self::$queues as $q) {
			if (is_resource($q['client'])) {
				Q_WebServer::releaseInherited($q['client']);
				++$n;
			}
		}
		self::$queues = array();
		self::$held = self::$pid = 0;
		return $n;
	}
}
