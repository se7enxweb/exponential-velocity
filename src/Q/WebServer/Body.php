<?php

/**
 * The body of one request, from its first byte until the request is over.
 *
 * A small body stays in memory. A larger one goes to a file while it arrives,
 * and the worker is given the file, so the server process never holds it.
 * Every body counts against a total for the whole server process -- one for
 * memory, one for files -- so that many at once are refused with an answer
 * instead of ending the process at its memory limit or filling the disk.
 *
 * The count, and the file, are given back when the object goes away: the
 * request that holds it was answered, refused or cut. What a server that was
 * killed leaves behind, the next one removes when it starts (sweep()).
 *
 * In a parsed request $parsed['_body'] is this object, and $parsed['body'] the
 * text -- '' for a body in a file. Code that needs the text calls load()
 * first; code that can read a stream asks streamOf().
 *
 * Settings:
 *   Q.webserver.body.inMemory     the largest body kept in memory (1M)
 *   Q.webserver.body.totalMemory  all bodies in memory together (a quarter of
 *     PHP's memory_limit, 256M without one). A quarter of it is kept for small
 *     bodies, so a sign-in form is taken however many large uploads are on
 *     their way.
 *   Q.webserver.body.totalDisk    all bodies in files together (10G; 0: none
 *     goes to a file)
 *   Q.webserver.body.keepFree     what stays free on that disk (512M)
 *   Q.webserver.body.dir          where the files go (upload_tmp_dir, or the
 *     system's temporary directory); each server makes a directory there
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

	/** Bytes of all bodies held in memory now, and in files. */
	static $memoryInUse = 0;
	static $diskInUse = 0;

	/** Bytes received so far. */
	public $size = 0;

	protected $data = '';
	protected $counted = 0;     // in $memoryInUse
	protected $path = null;     // the file, once there is one
	protected $handle = null;
	protected $onDisk = 0;      // in $diskInUse
	protected $pid;             // the process this body belongs to
	protected $started;
	protected $last;

	/** Limits, read once: see limit(). */
	protected static $limits = null;
	/** This server's directory for bodies: array(path, pid); false: none can be had. */
	protected static $home = null;
	/** The disk's free bytes: array(free, $diskInUse then, when) */
	protected static $free = null;
	/** Whether PHP's temporary files are on the same disk; null: not asked yet. */
	protected static $twice = null;
	/** Every open file of a body, by object id: see closeAll(). */
	protected static $handles = array();

	/** The body in a file of the request this process runs, for php://input; null: not in one. */
	static $input = null;
	static $inputSize = 0;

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
				'inMemory' => self::bytes(self::configured('body', 'inMemory', 1048576)),
				'totalDisk' => self::bytes(self::configured('body', 'totalDisk', 10737418240)),
				'keepFree' => self::bytes(self::configured('body', 'keepFree', 536870912)),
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
		$memory = self::share($size);
		if ($size <= self::limit('inMemory') and self::room($more, $size)) return 0;
		$disk = self::limit('totalDisk') > 0 && self::home() ? self::limit('totalDisk') : 0;
		if ($size > max($memory, $disk)) return 413;
		return (self::roomOnDisk($more) or self::room($more, $size)) ? 0 : 503;
	}

	/** What bodies of this size may take together. */
	protected static function share($size)
	{
		$limit = self::limit('totalMemory');
		return $size > self::SMALL ? $limit - (int) ($limit / 4) : $limit;
	}

	/** Whether there is room in memory for $more bytes of a body of $size. */
	protected static function room($more, $size)
	{
		return self::$memoryInUse + $more <= self::share($size);
	}

	/** Whether there is room for $more bytes in files. */
	protected static function roomOnDisk($more)
	{
		if (self::$diskInUse + $more > self::limit('totalDisk') or !($home = self::home())) return false;
		// Asked again now and then: other programs write to the disk too.
		if (self::$free === null or self::$diskInUse - self::$free[1] > 67108864
			or microtime(true) - self::$free[2] > 1) {
			$free = @disk_free_space($home);
			self::$free = array($free === false ? INF : $free, self::$diskInUse, microtime(true));
		}
		$left = self::$free[0] - max(0, self::$diskInUse - self::$free[1]);
		// An uploaded file is written a second time, by the worker, for
		// $_FILES. On the same disk that needs its room as well.
		if (self::$twice === null) {
			$one = @stat($home);
			$other = @stat(sys_get_temp_dir());
			self::$twice = (!$one or !$other or $one['dev'] === $other['dev']);
		}
		if (self::$twice) $left -= self::$diskInUse + $more;
		return $left - $more >= self::limit('keepFree');
	}

	/**
	 * Whether this process can take $bytes of a request into its memory and
	 * work with them: they are there up to three times while a form is put
	 * together. Without a memory_limit, body.totalMemory is the bound.
	 * @method fits
	 * @static
	 * @param {integer} $bytes
	 * @param {integer} [$held] how many of them it has already
	 * @return {boolean}
	 */
	static function fits($bytes, $held = 0)
	{
		$limit = self::bytes(ini_get('memory_limit'));
		if ($limit <= 0) return $bytes <= self::limit('totalMemory');
		return memory_get_usage() - $held + 3 * $bytes <= $limit;
	}

	/** Where the server's directories for bodies are made. */
	protected static function base()
	{
		$dir = (string) self::configured('body', 'dir', '');
		if ($dir === '') $dir = (string) ini_get('upload_tmp_dir');
		if ($dir === '') $dir = sys_get_temp_dir();
		return rtrim($dir, '/\\');
	}

	/**
	 * This server's own directory, made on first use. Nobody else can list it
	 * or write there. A server running as root, whose workers are another
	 * user, lets them pass through to the one file they are told the name of.
	 * @method home
	 * @static
	 * @return {string|false}
	 */
	protected static function home()
	{
		if (self::$home === null) {
			self::$home = false;
			$mode = (function_exists('posix_geteuid') and posix_geteuid() === 0) ? 0711 : 0700;
			for ($i = 0; $i < 3; ++$i) {
				$dir = self::base() . DIRECTORY_SEPARATOR . 'qbix-bodies-' . getmypid() . '-'
					. self::startOf(getmypid()) . '-' . bin2hex(random_bytes(6));
				if (!@mkdir($dir, $mode)) continue;
				@chmod($dir, $mode);
				self::$home = array($dir, getmypid());
				register_shutdown_function(array(__CLASS__, 'removeHome'));
				break;
			}
			if (!self::$home) {
				error_log('Q.webserver.body: no directory can be made in ' . self::base()
					. '; large request bodies are kept in memory, within body.totalMemory');
			}
		}
		return self::$home ? self::$home[0] : false;
	}

	/** At the end of the server: its directory goes. */
	static function removeHome()
	{
		if (!self::$home or self::$home[1] !== getmypid()) return;
		self::removeDir(self::$home[0]);
		self::$home = null;
	}

	/** Remove a directory of bodies: the files named as toFile() names them, then itself. */
	protected static function removeDir($dir)
	{
		foreach ((array) @scandir($dir) as $f) {
			if (preg_match('/^[0-9a-f]{32}$/', (string) $f)) @unlink($dir . DIRECTORY_SEPARATOR . $f);
		}
		return @rmdir($dir);
	}

	/**
	 * Remove what servers that are gone left behind: only directories named
	 * as home() names them, of this same user, whose process no longer runs.
	 * Called when a server starts.
	 * @method sweep
	 * @static
	 * @return {integer} directories removed
	 */
	static function sweep()
	{
		$n = 0;
		$me = function_exists('posix_geteuid') ? posix_geteuid() : null;
		foreach ((array) @scandir(self::base()) as $name) {
			if (!preg_match('/^qbix-bodies-(\d+)-(\d+)-[0-9a-f]{12}$/', (string) $name, $m)) continue;
			$dir = self::base() . DIRECTORY_SEPARATOR . $name;
			if (is_link($dir) or !is_dir($dir)) continue;
			if ($me !== null and @fileowner($dir) !== $me) continue;
			$pid = (int) $m[1];
			// This process's own number, on a directory it did not make: a
			// server of the same number was here before (in a container it
			// always has the same one).
			if ($pid === getmypid() ? (self::$home and self::$home[0] === $dir) : self::alive($pid, (int) $m[2])) continue;
			if (self::removeDir($dir)) ++$n;
		}
		return $n;
	}

	/** When a process started, in the kernel's ticks since boot; 0 where that cannot be read. */
	protected static function startOf($pid)
	{
		$s = @file_get_contents("/proc/$pid/stat");
		// The name, in brackets, may hold spaces: count from its end.
		return $s ? (int) (explode(' ', substr($s, strrpos($s, ')') + 2))[19] ?? 0) : 0;
	}

	/** Whether the process that made a directory still runs. A number is given again: its start tells the two apart. */
	protected static function alive($pid, $start)
	{
		$now = self::startOf($pid);
		if ($start and $now and $start !== $now) return false;
		if (!function_exists('posix_kill')) return true;   // cannot tell: leave it
		return posix_kill($pid, 0) or posix_get_last_error() === 1;   // EPERM: another user's
	}

	/**
	 * In a process that was forked to stay: close the files of the bodies that
	 * were arriving at that moment. They are the server's; held open here, a
	 * file it has removed would keep its place on the disk.
	 */
	static function closeAll()
	{
		foreach (self::$handles as $h) if (is_resource($h)) @fclose($h);
		self::$handles = array();
	}

	function __construct()
	{
		$this->pid = getmypid();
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
		$size = $this->size + $n;
		if ($this->path === null
			and ($size > self::limit('inMemory') or !self::room($n, $size))
			and self::roomOnDisk($size)) {
			$this->toFile();
		}
		if ($this->path !== null) {
			if (!self::roomOnDisk($n) or @fwrite($this->handle, $bytes) !== $n) return false;
			$this->onDisk += $n;
			self::$diskInUse += $n;
		} else {
			if (!self::room($n, $size)) return false;
			$this->data .= $bytes;
			$this->counted += $n;
			self::$memoryInUse += $n;
		}
		$this->size = $size;
		$this->last = microtime(true);
		return true;
	}

	/** Move to a file. When none can be written the body stays where it is. */
	protected function toFile()
	{
		$path = self::home() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
		$mask = umask(0077);
		$h = @fopen($path, 'x+b');
		umask($mask);
		if (!$h) return;
		stream_set_write_buffer($h, 0);
		if ($this->size and @fwrite($h, $this->data) !== $this->size) {
			fclose($h);
			@unlink($path);
			return;
		}
		$this->path = $path;
		$this->handle = self::$handles[spl_object_id($this)] = $h;
		$this->data = '';
		self::$memoryInUse -= $this->counted;
		$this->counted = 0;
		$this->onDisk = $this->size;
		self::$diskInUse += $this->size;
	}

	/** Whether the body is in a file. */
	function inFile()
	{
		return $this->path !== null;
	}

	/**
	 * The file, for another process to open.
	 * @method path
	 * @param {integer|null} [$uid] who will open it, when that is another user
	 *   than the server's; only a server running as root can give it away
	 * @return {string|null}
	 */
	function path($uid = null)
	{
		if ($this->path !== null and $uid !== null and $uid > 0
			and function_exists('posix_geteuid') and posix_geteuid() === 0) {
			// Only this server can write in the directory, so the name is
			// certain to be the file it made.
			@chown($this->path, $uid);
		}
		return $this->path;
	}

	/** The body in a file as a stream, from its beginning; null when it is in memory. */
	function stream()
	{
		if (!is_resource($this->handle)) return null;
		rewind($this->handle);
		return $this->handle;
	}

	/**
	 * The body of a parsed request as a stream when it is in a file, else null.
	 * @method streamOf
	 * @static
	 */
	static function streamOf($parsed)
	{
		$b = $parsed['_body'] ?? null;
		return $b instanceof self ? $b->stream() : null;
	}

	/**
	 * The body of a parsed request as standard input for a program: what
	 * proc_open() takes for descriptor 0 when it is in a file, else null.
	 * A handle of its own, so the program reads from the beginning whatever
	 * else has read from it; opened here, because proc_open() given a name
	 * loses the file again where a "file" wrapper written in PHP is in use.
	 * @method inputOf
	 * @static
	 */
	static function inputOf($parsed)
	{
		$b = $parsed['_body'] ?? null;
		return ($b instanceof self and $b->inFile()) ? (@fopen($b->path, 'rb') ?: null) : null;
	}

	/** Its length, wherever it is. */
	static function sizeOf($parsed)
	{
		$b = $parsed['_body'] ?? null;
		return ($b instanceof self and $b->inFile()) ? $b->size : strlen((string) ($parsed['body'] ?? ''));
	}

	/**
	 * Put the text of a parsed request's body where code that needs it looks
	 * for it, $parsed['body'], from the file if it is in one -- as far as the
	 * total for memory allows.
	 *
	 * @method load
	 * @static
	 * @param {array} &$parsed
	 * @return {boolean} false: too large to be held, to be answered 413
	 */
	static function load(&$parsed)
	{
		$b = $parsed['_body'] ?? null;
		if (!($b instanceof self) or !$b->inFile()) return true;
		$h = $b->stream();
		if (!$h) return false;
		if ($b->pid !== getmypid()) {
			// A child forked to run this request: the file stays the server's.
			if ($b->size > self::share($b->size)) return false;
			$parsed['body'] = (string) stream_get_contents($h);
			return true;
		}
		if (!self::room($b->size, $b->size)) return false;
		$data = (string) stream_get_contents($h);
		$b->release();
		$b->data = $parsed['body'] = $data;
		$b->counted = strlen($data);
		self::$memoryInUse += $b->counted;
		return true;
	}

	/**
	 * The body of the request this process is about to run, for php://input.
	 * @method setInput
	 * @static
	 * @param {resource|null} $stream null: it is not in a file
	 */
	static function setInput($stream)
	{
		self::$input = $stream;
		$stat = $stream ? fstat($stream) : null;
		self::$inputSize = $stat ? (int) $stat['size'] : 0;
	}

	/** Read from it: each php://input that is open keeps a position of its own. */
	static function readInput($pos, $count)
	{
		if (!is_resource(self::$input) or fseek(self::$input, $pos) !== 0) return '';
		return (string) fread(self::$input, $count);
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

	/** The body when it is in memory; '' for one in a file. */
	function contents()
	{
		return $this->data;
	}

	/** Let go of the bytes, the file and their share of the totals. */
	function release()
	{
		if ($this->pid !== getmypid()) return;   // a forked child holds a copy, not the body
		if (is_resource($this->handle)) @fclose($this->handle);
		unset(self::$handles[spl_object_id($this)]);
		$this->handle = null;
		if ($this->path !== null) @unlink($this->path);
		$this->path = null;
		self::$memoryInUse -= $this->counted;
		self::$diskInUse -= $this->onDisk;
		$this->counted = $this->onDisk = 0;
		$this->data = '';
	}

	function __destruct()
	{
		$this->release();
	}
}
