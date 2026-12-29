<?php

/**
 * The body of one request, from its first byte until the request is over.
 *
 * Every body the server holds counts against one total for the whole server
 * process, so that many bodies at once are refused with an answer instead of
 * ending the process at its memory limit. The count is given back when the
 * object goes away: the request that holds it was answered, refused or cut.
 *
 * Q.webserver.body.totalMemory: bytes all bodies together may take in memory
 * (default a quarter of PHP's memory_limit, 256M without one).
 *
 * @class Q_WebServer_Body
 */
class Q_WebServer_Body
{
	/** Bytes of all bodies held in memory now. */
	static $memoryInUse = 0;

	/** Bytes received so far. */
	public $size = 0;

	protected $data = '';
	protected $counted = 0;

	/** Limits, read once: see limit(). */
	protected static $limits = null;

	/**
	 * @method limit
	 * @static
	 * @param {string} $name
	 * @return {integer} bytes
	 */
	static function limit($name)
	{
		if (self::$limits === null) {
			$memory = self::bytes(ini_get('memory_limit'));
			$auto = $memory > 0 ? max(8388608, (int) ($memory / 4)) : 268435456;
			self::$limits = array(
				'totalMemory' => self::configured('totalMemory', $auto),
			);
		}
		return self::$limits[$name];
	}

	/** Forget the limits, to read them again. */
	static function reset()
	{
		self::$limits = null;
	}

	protected static function configured($name, $default)
	{
		$v = class_exists('Q_Config', false) ? Q_Config::get('Q', 'webserver', 'body', $name, null) : null;
		if (!is_scalar($v) or $v === '' or is_bool($v)) return $default;
		return max(0, self::bytes($v));
	}

	/** "8M" -> 8388608, as php.ini writes sizes. */
	static function bytes($v)
	{
		$v = trim((string) $v);
		$n = (float) $v;
		switch (strtolower(substr($v, -1))) {
		case 'g': $n *= 1024;   // no break
		case 'm': $n *= 1024;   // no break
		case 'k': $n *= 1024;
		}
		return (int) $n;
	}

	/**
	 * Whether a body of this many bytes could ever be taken, however quiet
	 * the server is.
	 * @method fits
	 * @static
	 * @param {integer} $size
	 * @return {boolean}
	 */
	static function fits($size)
	{
		return $size <= self::limit('totalMemory');
	}

	/**
	 * Whether there is room for $size more bytes now.
	 * @method room
	 * @static
	 * @param {integer} $size
	 * @return {boolean}
	 */
	static function room($size)
	{
		return self::$memoryInUse + $size <= self::limit('totalMemory');
	}

	/**
	 * Add what has arrived.
	 * @method append
	 * @param {string} $bytes
	 * @return {boolean} false when there is no room for it
	 */
	function append($bytes)
	{
		$n = strlen($bytes);
		if (!self::room($n)) return false;
		$this->data .= $bytes;
		$this->size += $n;
		$this->counted += $n;
		self::$memoryInUse += $n;
		return true;
	}

	/** The whole body. */
	function contents()
	{
		return $this->data;
	}

	/** Let go of the bytes and their share of the total. */
	function release()
	{
		self::$memoryInUse -= $this->counted;
		$this->counted = 0;
		$this->data = '';
	}

	function __destruct()
	{
		$this->release();
	}
}
