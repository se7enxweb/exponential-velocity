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

	const NAME = '/^qbix-answer-(\d+)-(\d+)-[0-9a-f]{24}$/';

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
		foreach (self::$later as $i => $old) if (@unlink($old)) unset(self::$later[$i]);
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
