<?php

/**
 * The body of one request, from its first byte until the request is over.
 *
 * Every body the server holds counts against one total for the whole server
 * process, so that many bodies at once are refused with an answer instead of
 * ending the process at its memory limit. The count is given back when the
 * object goes away: the request that holds it was answered, refused or cut.
 *
 * Settings:
 *   Q.webserver.body.totalMemory  all bodies together (a quarter of PHP's
 *     memory_limit, 256M without one). A quarter of it is kept for small
 *     bodies, so a sign-in form is taken however many large uploads are on
 *     their way.
 *   Q.webserver.timeout.read      seconds a sender may be silent (30)
 *   Q.webserver.timeout.body      seconds any body may take (300) ...
 *   Q.webserver.body.minRate      ... and one more for each so many bytes of
 *     it that have arrived (32K; 0: no upper time)
 *
 * @class Q_WebServer_Body
 */
class Q_WebServer_Body
{
	/** A body up to this size is small: see room(). */
	const SMALL = 65536;

	/** Bytes of all bodies held in memory now. */
	static $memoryInUse = 0;

	/** Bytes received so far. */
	public $size = 0;

	protected $data = '';
	protected $counted = 0;
	protected $started;
	protected $last;

	/** Limits, read once: see limit(). */
	protected static $limits = null;

	/**
	 * @method limit
	 * @static
	 * @param {string} $name
	 * @return {integer|float} bytes, or seconds
	 */
	static function limit($name)
	{
		if (self::$limits === null) {
			$memory = self::bytes(ini_get('memory_limit'));
			$auto = $memory > 0 ? max(8388608, (int) ($memory / 4)) : 268435456;
			self::$limits = array(
				'totalMemory' => self::bytes(self::configured('body', 'totalMemory', $auto)),
				'minRate' => self::bytes(self::configured('body', 'minRate', 32768)),
				'silence' => (float) self::configured('timeout', 'read', 30),
				'time' => (float) self::configured('timeout', 'body', 300),
			);
		}
		return self::$limits[$name];
	}

	protected static function configured($group, $name, $default)
	{
		$v = class_exists('Q_Config', false) ? Q_Config::get('Q', 'webserver', $group, $name, null) : null;
		return (is_scalar($v) and $v !== '' and !is_bool($v)) ? $v : $default;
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
		return (int) max(-1, $n);
	}

	/**
	 * What to answer a body with that says it will be $size bytes, before any
	 * of it is kept: 0 to take it, 413 when it could never fit, however quiet
	 * the server is, 503 when there is no room for it now.
	 *
	 * @method judge
	 * @static
	 * @param {integer} $size the whole body, as far as it is known
	 * @param {integer} $more how much of that is still to come
	 * @return {integer}
	 */
	static function judge($size, $more)
	{
		if ($size > self::share($size)) return 413;
		return self::room($more, $size) ? 0 : 503;
	}

	/** What bodies of this size may take together. */
	protected static function share($size)
	{
		$limit = self::limit('totalMemory');
		return $size > self::SMALL ? $limit - (int) ($limit / 4) : $limit;
	}

	/** Whether there is room for $more bytes of a body of $size. */
	protected static function room($more, $size)
	{
		return self::$memoryInUse + $more <= self::share($size);
	}

	function __construct()
	{
		$this->started = $this->last = microtime(true);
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
		if (!self::room($n, $this->size + $n)) return false;
		$this->data .= $bytes;
		$this->size += $n;
		$this->counted += $n;
		self::$memoryInUse += $n;
		$this->last = microtime(true);
		return true;
	}

	/**
	 * How long the sender still has, in seconds: until it has been silent for
	 * too long, or has taken too long in all for what has arrived. Without the
	 * second a byte now and then kept a body, and its share, for ever.
	 *
	 * @method timeLeft
	 * @param {float} [$now]
	 * @return {float} 0 or less: its time is up
	 */
	function timeLeft($now = null)
	{
		if ($now === null) $now = microtime(true);
		$left = $this->last + self::limit('silence') - $now;
		$rate = self::limit('minRate');
		if ($rate > 0) {
			$left = min($left, $this->started + self::limit('time') + $this->size / $rate - $now);
		}
		return $left;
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
