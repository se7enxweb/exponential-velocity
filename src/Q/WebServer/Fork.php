<?php
/**
 * Cross-platform fork abstraction.
 *
 * Linux/macOS: uses pcntl_fork() (native COW).
 * Windows:     a best-effort FFI shim (src/fork_shim.c, RtlCloneUserProcess
 *              COW), attached to a release only when it builds. The worker
 *              pool does not use it (Q_WebServer_Pool::mode): Windows workers
 *              are the portable pool.
 * Fallback:    returns false if neither is available.
 *
 * Usage:
 *   $pid = Q_WebServer_Fork::start(function () { ... });
 *   if ($pid > 0)        -- running, $pid = child PID
 *   else                 -- fork failed or unavailable
 *
 * fork() itself is for processes that become something else: a worker, the
 * zygote, another server. What they run belongs in only().
 */
class Q_WebServer_Fork
{
	private static $ffi = null;
	private static $method = null; // 'pcntl', 'ffi', or null

	/**
	 * Detect the best available fork method.
	 * Call once at startup to cache the result.
	 */
	static function init()
	{
		if (self::$method !== null) return self::$method;

		// Prefer native pcntl (Linux, macOS, FreeBSD)
		if (function_exists('pcntl_fork')) {
			self::$method = 'pcntl';
			return 'pcntl';
		}

		// Try FFI with qbix_fork.dll (Windows)
		if (PHP_OS_FAMILY === 'Windows' && extension_loaded('ffi')) {
			try {
				// Look for the DLL next to the server binary, or in the current dir
				$dllPaths = array();
				if (defined('QBIX_SERVER_DIR')) {
					$dllPaths[] = QBIX_SERVER_DIR . '\\qbix_fork.dll';
					$dllPaths[] = QBIX_SERVER_DIR . '\\bin\\qbix_fork.dll';
				}
				$dllPaths[] = 'qbix_fork.dll';
				$dllPaths[] = dirname(PHP_BINARY) . '\\qbix_fork.dll';

				$dllPath = null;
				foreach ($dllPaths as $p) {
					if (is_file($p)) { $dllPath = $p; break; }
				}

				if ($dllPath) {
					self::$ffi = \FFI::cdef("
						int qbix_fork(void);
						int qbix_fork_available(void);
						int qbix_getpid(void);
						int qbix_waitpid(int pid, int timeout_ms);
					", $dllPath);

					if (self::$ffi->qbix_fork_available()) {
						self::$method = 'ffi';
						return 'ffi';
					}
				}
			} catch (\Throwable $e) {
				// FFI failed — fall through
			}
		}

		self::$method = false;
		return false;
	}

	/**
	 * Fork the current process. Returns:
	 *   > 0  in parent (child PID)
	 *     0  in child
	 *    -1  fork failed
	 *  false fork not available on this platform
	 */
	static function fork()
	{
		if (self::$method === null) self::init();

		switch (self::$method) {
			case 'pcntl':
				return pcntl_fork();
			case 'ffi':
				return self::$ffi->qbix_fork();
			default:
				return false;
		}
	}

	/**
	 * Run $work in a process of its own, forked from the server, and end it.
	 *
	 * Every process the server forks beside its event loop starts here. What
	 * such a process inherits is not its own: other visitors' connections,
	 * the answers waiting for them, the listeners, the workers' sockets. It
	 * lets go of all that first. And it must never get back into the event
	 * loop, where it would go on as a second server; see only().
	 *
	 * @method start
	 * @static
	 * @param {callable} $work may return an exit status
	 * @param {array} [$options]
	 *   "keep": streams the process goes on using;
	 *   "name": what it is, for the log;
	 *   "drop": true to give up root first, for the application's own code;
	 *   "quiet": true to end without shutdown functions and destructors
	 * @return {integer|false} as fork(), in the server only
	 */
	static function start($work, $options = array())
	{
		// Lines still in memory are written once, here, not again by the child.
		if (class_exists('Q_WebServer_Log', false)) Q_WebServer_Log::flush();
		$pid = self::fork();
		if ($pid !== 0) return $pid;
		self::$started = true;
		self::only(function () use ($work, $options) {
			if (function_exists('pcntl_signal')) {
				// The server's handlers would stop the server's things. Not
				// SIG_IGN, which a program started from here would inherit.
				if (function_exists('pcntl_async_signals')) pcntl_async_signals(false);
				foreach (array(SIGTERM, SIGINT, SIGHUP) as $signal) pcntl_signal($signal, function () {});
				pcntl_signal(SIGCHLD, SIG_DFL);
			}
			$keep = $options['keep'] ?? array();
			foreach (Q_WebServer::allPools() as $pool) {
				if (method_exists($pool, 'detachInChild')) $pool->detachInChild();
			}
			Q_WebServer::closeInheritedDescriptors();
			Q_WebServer_Pool::closeInheritedSockets($keep);
			if (!empty($options['drop']) and class_exists('Q_WebServer_RunAs')) {
				Q_WebServer_RunAs::dropOrExit($options['name'] ?? 'child');
			}
			return $work();
		}, $options['name'] ?? 'child', !empty($options['quiet']));
	}

	/**
	 * Do $work and end this process, whatever happens in it: an exception
	 * ends here, and so does an exit() that throws (Q_WebServer_Compat).
	 * Never returns.
	 * @method only
	 * @static
	 * @param {callable} $work
	 * @param {string} [$name]
	 * @param {boolean} [$quiet] see start()
	 */
	static function only($work, $name = 'child', $quiet = false)
	{
		$status = 1;
		self::$failed = true;
		try {
			try {
				$status = (int) $work();
			} catch (\Q_WebServer_ExitSignal $e) {
				$status = $e->status;
			} catch (\Throwable $e) {
				fwrite(STDERR, date('H:i:s') . " $name failed: " . $e->getMessage() . "\n");
				if (class_exists('Q_WebServer_ErrorReport', false)) Q_WebServer_ErrorReport::log($e, $name);
			}
			self::$failed = $status !== 0;
			if (!$quiet) exit($status);
		} finally {
			// Reached when nothing above has ended the process.
			self::end();
		}
	}

	/** Whether this process came from start(). */
	static $started = false;

	/** Whether the work of this process went wrong. */
	private static $failed = false;

	/**
	 * End at once, by a signal: no shutdown functions, no destructors. With
	 * SIGUSR2 when all went well (see endedWell()), else with SIGKILL.
	 */
	static function end()
	{
		if (function_exists('posix_kill')) {
			$last = error_get_last();
			$fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;
			if (!self::$failed and !($last and ($last['type'] & $fatal))) {
				pcntl_signal(SIGUSR2, SIG_DFL);
				posix_kill(getmypid(), SIGUSR2);
			}
			posix_kill(getmypid(), SIGKILL);
		}
		exit(self::$failed ? 1 : 0);
	}

	/** Whether a wait status is that of a process whose work went well. */
	static function endedWell($status)
	{
		if (!function_exists('pcntl_wifexited')) return $status === 0;
		return pcntl_wifexited($status) ? pcntl_wexitstatus($status) === 0
			: (pcntl_wifsignaled($status) and pcntl_wtermsig($status) === SIGUSR2);
	}

	/**
	 * Whether fork (with COW) is available.
	 */
	static function available()
	{
		if (self::$method === null) self::init();
		return self::$method !== false;
	}

	/**
	 * Human-readable description of the fork method.
	 */
	static function method()
	{
		if (self::$method === null) self::init();
		switch (self::$method) {
			case 'pcntl': return 'pcntl_fork (native COW)';
			case 'ffi':   return 'qbix_fork.dll (Windows COW via RtlCloneUserProcess)';
			default:      return 'none (using php-cgi fallback)';
		}
	}

	/**
	 * Wait for a child process (non-blocking if $block = false).
	 */
	static function waitpid($pid, &$status, $options = 0)
	{
		if (self::$method === 'pcntl') {
			return pcntl_waitpid($pid, $status, $options);
		}
		if (self::$method === 'ffi') {
			$timeout = ($options & 1) ? 0 : 5000; // WNOHANG = 1
			$result = self::$ffi->qbix_waitpid($pid, $timeout);
			if ($result >= 0) {
				$status = $result;
				return $pid;
			}
			if ($result === -2) return 0; // still running (WNOHANG)
			return -1;
		}
		return -1;
	}

	/**
	 * Get current process ID.
	 */
	static function getpid()
	{
		if (self::$method === 'ffi') {
			return self::$ffi->qbix_getpid();
		}
		return getmypid();
	}
}
