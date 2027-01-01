<?php
/**
 * @module Q
 */

/**
 * Pre-fork worker pool for PHP script execution.
 *
 * Each worker handles ONE request, then exits. The parent
 * maintains N idle workers at all times. When one finishes,
 * a replacement is forked immediately.
 *
 * Why one-request-per-process:
 *   PHP has no way to fully reset static state — Foo::$bar,
 *   DB connections, registered shutdown functions, output
 *   buffers all persist. The only clean reset is process exit.
 *
 * Why this is fast:
 *   fork() on Linux uses copy-on-write. The child inherits
 *   all loaded classes, opcache, config — everything the
 *   parent loaded during bootstrap — without copying memory.
 *   Cost: ~0.5ms per fork.
 *
 * Important: the parent must NOT open DB connections or
 * stateful resources before forking. Q's DB connections are
 * lazy (opened on first query), so this is natural.
 *
 *   Parent (event loop, Q.inc.php loaded)
 *     ├── Worker 0 [idle, waiting on socketpair]
 *     ├── Worker 1 [busy, processing request]  → exits → replacement forked
 *     ├── Worker 2 [idle]
 *     └── Worker 3 [idle]
 *
 * @class Q_WebServer_Pool
 */
class Q_WebServer_Pool
{
	public $targetSize;

	/**
	 * Spare workers to keep when the pool is dynamic; 0 for a static pool
	 * that forks all $targetSize workers at start (the default).
	 *
	 * Every worker costs its own memory from the moment it is forked -- on an
	 * Exponential install ~10 MB of real RAM each, idle or not, because the
	 * kernel copies that much of the warmed parent at fork. A pool of 590
	 * workers that serves a few dozen requests at a time was paying for 550
	 * that did nothing. A dynamic pool forks $spareWorkers at start, forks
	 * more on demand up to $targetSize, and retires the ones above the spare
	 * count once they have been idle for $idleTimeout seconds.
	 *
	 * @property $spareWorkers
	 * @type integer
	 */
	public $spareWorkers = 0;

	/** Seconds an extra worker may sit idle before it is retired (dynamic pool). */
	public $idleTimeout = 60;

	/**
	 * Workers that were told to go but had not exited yet when asked, by pid.
	 * A worker is reaped without waiting (WNOHANG) so the event loop never
	 * blocks on it; one that is still on its way out would otherwise stay a
	 * zombie for the life of the server. A timer retries these.
	 */
	protected $unreaped = array();

	/**
	 * Reap a worker that has been told to exit, now if it already has,
	 * otherwise later.
	 */
	protected function reap($pid)
	{
		if ($pid <= 0) return;
		$r = Q_WebServer_Fork::waitpid($pid, $st, 1);
		if ($r === 0) $this->unreaped[$pid] = true;
	}

	/**
	 * Retry the workers that had not exited when first reaped.
	 * @method reapPending
	 * @return {integer} how many are still outstanding
	 */
	function reapPending()
	{
		foreach (array_keys($this->unreaped) as $pid) {
			$r = Q_WebServer_Fork::waitpid($pid, $st, 1);
			if ($r !== 0) unset($this->unreaped[$pid]);   // reaped, or not ours any more
		}
		return count($this->unreaped);
	}

	/**
	 * The pool size Q.webserver.workers asks for, or 0 for "choose
	 * automatically". Read for every kind of pool, forked or portable, when
	 * --workers is not given.
	 *
	 * @method configuredWorkers
	 * @static
	 * @param {mixed} $value the configured value
	 * @return {integer} a positive count, or 0 when unset or not a count
	 */
	static function configuredWorkers($value)
	{
		if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
			return max(0, (int) $value);
		}
		if (is_float($value) && $value >= 1) return (int) $value;
		return 0;
	}

	/**
	 * Whether a worker process is gone, without waiting. Reaps it if not yet.
	 *
	 * "Gone" is anything but "still running" (0). The server's SIGCHLD
	 * handler reaps every child with waitpid(-1) -- pool workers included --
	 * so by the time the pool asks about a dead worker the answer is usually
	 * -1 (no such child), not its pid. Testing for the pid alone therefore
	 * called a dead worker alive, and a request was sent to it.
	 *
	 * @method hasExited
	 * @static
	 * @param {integer} $pid
	 * @return {boolean}
	 */
	static function hasExited($pid)
	{
		if ($pid <= 0) return true;
		return Q_WebServer_Fork::waitpid($pid, $st, 1) !== 0;
	}

	/**
	 * In a freshly forked worker: the signals that end it, made safe to
	 * deliver at any moment.
	 *
	 * A worker used to die wherever a signal found it: SIGTERM and SIGALRM
	 * had their default action (a zygote's worker), or a handler inherited
	 * from the server that nothing ever dispatched (a worker the server
	 * forked itself, which then ignored SIGTERM until the SIGKILL that
	 * followed it). Either way the end came at an arbitrary instruction, and
	 * a process that is killed while it holds a lock in memory it shares
	 * with the server never releases it. APCu's lock is such a lock: the
	 * server and every worker map the same segment, and its read-write lock
	 * is not robust. A worker killed inside apcu_store() -- the request
	 * timeout's SIGKILL, set_time_limit()'s SIGALRM -- left the lock held for
	 * ever, and the next apcu_fetch() anywhere blocked in futex_do_wait: the
	 * server stopped accepting connections, kept its port, and a graceful
	 * stop waited on it for ever.
	 *
	 * Now SIGTERM, SIGINT and SIGALRM run a handler, dispatched as soon as
	 * the worker is back in PHP code -- by definition outside any extension's
	 * C function, so outside APCu's lock -- and a blocking call is
	 * interrupted to get there. The handler ends the process at once, as the
	 * signal's default action would, without running the application's
	 * shutdown functions; inside the callback of apcu_entry(), the one place
	 * PHP code runs while APCu holds its lock, it exits instead, which
	 * unwinds through apcu_entry() and so releases the lock first.
	 *
	 * A worker that does not reach PHP code -- stuck in a database call,
	 * say -- holds no APCu lock either, and the SIGKILL that follows the
	 * signal after a grace period (killOverdue(), shutdown()) is safe there.
	 *
	 * @method workerSignals
	 * @static
	 */
	static function workerSignals()
	{
		if (!function_exists('pcntl_signal')) return;
		pcntl_signal(SIGCHLD, SIG_DFL);
		pcntl_signal(SIGHUP, SIG_DFL);
		$end = function ($signal) {
			foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
				if (($frame['function'] ?? '') === 'apcu_entry' and empty($frame['class'])) {
					exit(128 + (int) $signal);
				}
			}
			if (function_exists('posix_kill') and defined('SIGKILL')) {
				posix_kill(getmypid(), SIGKILL);
			}
			exit(128 + (int) $signal);
		};
		// Not restarting the interrupted call: a worker blocked in a read or
		// a sleep returns to PHP code, where the handler runs.
		foreach (array('SIGTERM', 'SIGINT', 'SIGALRM') as $name) {
			if (defined($name)) pcntl_signal(constant($name), $end, false);
		}
		if (function_exists('pcntl_async_signals')) pcntl_async_signals(true);
	}

	/**
	 * In a freshly forked worker: close every socket stream except $keep.
	 *
	 * Only sockets. Files the parent has open (logs, a warm-up's handles)
	 * are harmless to share and may be in use; STDIN/STDOUT/STDERR are
	 * files or pipes and are kept regardless.
	 *
	 * @method closeInheritedSockets
	 * @static
	 * @param {resource} $keep the worker's end of its pair
	 * @return {integer} how many were closed
	 */
	static function closeInheritedSockets($keep)
	{
		if (!function_exists('get_resources')) return 0;
		$keepIds = array();
		foreach (is_array($keep) ? $keep : array($keep) as $k) $keepIds[(int) $k] = true;
		$std = array();
		foreach (array('STDIN', 'STDOUT', 'STDERR') as $c) {
			if (defined($c)) $std[(int) constant($c)] = true;
		}
		$closed = 0;
		foreach (get_resources('stream') as $id => $res) {
			if (isset($keepIds[$id]) or isset($std[$id])) continue;
			$meta = @stream_get_meta_data($res);
			$type = strtolower((string) ($meta['stream_type'] ?? ''));
			if (strpos($type, 'socket') === false) continue;
			// Never fclose() a TLS stream here: that writes close_notify onto
			// the parent's live connection. See Q_WebServer::releaseInherited().
			if (method_exists('Q_WebServer', 'releaseInherited')) {
				if (Q_WebServer::releaseInherited($res)) ++$closed;
				continue;
			}
			$meta2 = @stream_get_meta_data($res);
			if (!empty($meta2['crypto'])) continue;
			@fclose($res);
			++$closed;
		}
		return $closed;
	}

	/** Times a request may go back on the queue because its worker was dead. */
	const MAX_REQUEUES = 3;

	/** Script path each busy worker was sent, so its request can be re-sent. */
	protected $workerScripts = array();

	/**
	 * Whether a request whose worker died without answering may be run again
	 * on another worker: only methods that change nothing, only once, only a
	 * short one, and never a stream.
	 *
	 * A GET is idempotent by definition, not by what an application does with
	 * it. One that held its worker for twenty seconds -- a long poll, a
	 * report, an event stream -- has done real work by the time its worker
	 * dies, and running it again does it twice; a stream has usually sent
	 * part of its answer already, which no second run can continue. Only a
	 * request that was lost within Q.webserver.retryWithin seconds (default
	 * 10) of being handed to its worker is retried, which is the case the
	 * retry exists for: a worker that died, was killed or ran out of memory
	 * a moment before the request reached it.
	 *
	 * @method mayRetry
	 * @static
	 * @param {array} $parsed
	 * @param {float} $elapsed seconds since the worker was given the request
	 * @param {boolean} $started whether any of the answer was sent
	 * @return {boolean}
	 */
	static function mayRetry($parsed, $elapsed = 0.0, $started = false)
	{
		if ($started or self::isStreamRequest($parsed)) return false;
		$within = class_exists('Q_Config', false)
			? (float) Q_Config::get('Q', 'webserver', 'retryWithin', 10) : 10.0;
		if ($within >= 0 and $elapsed > $within) return false;
		$method = strtoupper((string) ($parsed['method'] ?? ''));
		return in_array($method, array('GET', 'HEAD', 'OPTIONS'), true)
			and (int) ($parsed['poolRetries'] ?? 0) < 1;
	}

	/**
	 * Whether a request asks for an event stream (Accept: text/event-stream,
	 * which EventSource always sends). Such a request is held to
	 * Q.webserver.streamTimeout rather than requestTimeout from the start,
	 * counts against the stream cap, and is never retried.
	 *
	 * @method isStreamRequest
	 * @static
	 * @param {array} $parsed
	 * @return {boolean}
	 */
	static function isStreamRequest($parsed)
	{
		$accept = (string) ($parsed['headers']['accept'] ?? '');
		return $accept !== '' and stripos($accept, 'text/event-stream') !== false;
	}

	/**
	 * Forget everything held for a worker. One place, so no per-worker array
	 * is missed: the parent lives as long as the server, and an entry left
	 * behind for each worker ever replaced is memory it never gets back.
	 */
	protected function forgetWorker($index)
	{
		if (isset($this->watchers[$index])) {
			Q_Evented::cancel($this->watchers[$index]);
		}
		$this->forgetStream($index);
		unset($this->workers[$index], $this->workerClients[$index],
			$this->workerBuffers[$index], $this->workerFrames[$index], $this->workerRequestHeaders[$index],
			$this->workerRequests[$index], $this->workerResponders[$index],
			$this->workerStarted[$index], $this->workerScripts[$index],
			$this->watchers[$index]);
	}

	protected $workers = array();       // index => [pid, socket, busy]
	protected $workerClients = array(); // index => HTTP client socket
	protected $workerBuffers = array(); // index => partial response data
	protected $watchers = array();      // index => Q_Evented watcher id
	protected $pending = array();       // queued [client, parsed, scriptPath, responder]

	/**
	 * Q.webserver.maxQueue: how many requests may wait for a worker (0 = no
	 * limit). Past it a request is answered 503 with Retry-After at once.
	 *
	 * The queue had no limit, and every request in it keeps its client's
	 * connection open in the server. Under a crawler asking for slow pages
	 * faster than the workers could render them it grew by the hundreds, and
	 * the descriptors it held pushed new ones past FD_SETSIZE, where the
	 * built-in event loop cannot watch them (Q_Evented_StreamSelect). A
	 * visitor gains nothing from a place in a queue minutes long either:
	 * the proxy in front gives up long before.
	 * @property $maxQueue
	 * @type {integer}
	 */
	public $maxQueue = 256;

	/** Queued requests dropped because their client had gone, since the last report. */
	protected $droppedGone = 0;
	protected $droppedReportedAt = 0.0;
	protected $refusedFull = 0;
	protected $refusedReportedAt = 0.0;
	protected $nextIndex = 0;
	protected static $inputWrapperRegistered = false;

	/**
	 * Whether workers persist between requests, rather than one per request.
	 *
	 * Declared, along with $maxRequests below, because PHP 8.2 deprecates
	 * creating a property by assigning to it. The constructor assigned both,
	 * so every start emitted two deprecation notices -- harmless where they
	 * are only displayed, and fatal where the installation has chosen to treat
	 * a deprecation as an error, which is what stopped the server on FreeBSD
	 * after the banner had already been printed.
	 *
	 * @property $octane
	 * @type {boolean}
	 */
	protected $octane = true;

	/**
	 * How many requests a persistent worker serves before retiring itself.
	 * @property $maxRequests
	 * @type {integer}
	 */
	protected $maxRequests = 1000;

	/**
	 * The zygote: a process forked once the pool has started, before the
	 * server has accepted any connection, that forks every later worker.
	 * array('pid' => int, 'ctl' => Socket) while it serves; null otherwise.
	 *
	 * A worker forked from the server itself inherits every client
	 * connection open at that moment. Plain ones are closed at once; a TLS
	 * stream cannot be (closing it writes close_notify onto the server's own
	 * live connection), so the worker parks it until it exits. Under load
	 * the dynamic pool forks as workers become busy, and each new worker
	 * kept every open connection alive: on alpha a 20-second burst of 355
	 * rendered pages left up to 50 connections in CLOSE-WAIT, held by
	 * workers only, until those workers were retired. Forked from the
	 * zygote, which never held a client connection, a worker inherits none.
	 *
	 * Q.webserver.zygote (on by default; false forks from the server as before); without ext-sockets'
	 * SCM_RIGHTS, or if the zygote fails, workers are forked from the server
	 * as before.
	 *
	 * @property $zygote
	 * @type {array|null}
	 */
	protected $zygote = null;

	/**
	 * Whether this pool may fork its workers from a zygote.
	 * @method zygoteSupported
	 * @static
	 * @return {boolean}
	 */
	static function zygoteSupported()
	{
		return function_exists('socket_create_pair') and function_exists('socket_sendmsg')
			and function_exists('socket_recvmsg') and function_exists('socket_import_stream')
			and function_exists('socket_export_stream') and function_exists('socket_cmsg_space')
			and function_exists('pcntl_fork') and function_exists('posix_kill')
			and defined('SCM_RIGHTS') and defined('AF_UNIX')
			and self::socketPassingWorks();
	}

	/** @var boolean|null the answer of socketPassingWorks(), asked once */
	private static $socketPassingWorks = null;

	/**
	 * Whether a socket passed to another process with SCM_RIGHTS arrives as
	 * that socket. Tried once, by passing one to this very process and
	 * writing through the copy that comes back.
	 *
	 * Before PHP 8.4, socket_recvmsg() hands back a socket that is not the
	 * one that was sent (another inode): everything seems to work -- the send,
	 * the receive, the write -- and nothing ever arrives. With the zygote on,
	 * every worker it forked talked into that dead end and every request after
	 * the first was a 502. It is PHP's to fix, and 8.4 did; this finds out
	 * what the running PHP does, whatever its version says.
	 * @method socketPassingWorks
	 * @static
	 * @return {boolean}
	 */
	static function socketPassingWorks()
	{
		if (self::$socketPassingWorks !== null) return self::$socketPassingWorks;
		$ok = false;
		$ctl = $pair = null;
		// Never allowed to stop the server from starting: whatever goes
		// wrong here -- including PHP handing back a stream where a Socket
		// was sent, which the affected versions also do -- only means "no".
		try {
			// The same path forkWorkerViaZygote() takes: a stream pair, its
			// end sent as a stream resource.
			$family = defined('STREAM_PF_UNIX') ? STREAM_PF_UNIX : STREAM_PF_INET;
			if (@socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $ctl)
			and ($pair = @stream_socket_pair($family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP))) {
				$sent = @socket_sendmsg($ctl[0], array('iov' => array('z'),
					'control' => array(array('level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => array($pair[1])))), 0);
				$msg = array('name' => array(), 'buffer_size' => 8,
					'controllen' => socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1));
				if ($sent !== false and @socket_recvmsg($ctl[1], $msg, 0) !== false) {
					$copy = $msg['control'][0]['data'][0] ?? null;
					$wrote = false;
					if ($copy instanceof \Socket) $wrote = @socket_write($copy, 'z') === 1;
					elseif (is_resource($copy)) $wrote = @fwrite($copy, 'z') === 1;
					if ($wrote) {
						$r = array($pair[0]); $w = $e = null;
						if (@stream_select($r, $w, $e, 0, 200000) > 0) {
							$ok = @fread($pair[0], 1) === 'z';
						}
					}
					if ($copy instanceof \Socket) @socket_close($copy);
					elseif (is_resource($copy)) @fclose($copy);
				}
			}
		} catch (\Throwable $e) {
			$ok = false;
		}
		foreach (array_merge((array) $ctl, (array) $pair) as $s) {
			if ($s instanceof \Socket) @socket_close($s);
			elseif (is_resource($s)) @fclose($s);
		}
		return self::$socketPassingWorks = $ok;
	}

	/**
	 * Whether a process is running: signal 0 reaches it and it is not a
	 * zombie. For a worker the zygote forked, which is not this process's
	 * child, so waitpid() cannot answer (see hasExited()).
	 * @method processAlive
	 * @static
	 * @param {integer} $pid
	 * @return {boolean}
	 */
	static function processAlive($pid)
	{
		if ($pid <= 0 or !function_exists('posix_kill')) return false;
		if (!@posix_kill($pid, 0)) return false;
		// A zombie still answers signal 0. The zygote reaps its children as
		// they exit, but not in the same instant.
		$stat = @file_get_contents('/proc/' . $pid . '/stat');
		if (is_string($stat) and ($p = strrpos($stat, ')')) !== false) {
			$state = substr($stat, $p + 2, 1);
			if ($state === 'Z' or $state === 'X') return false;
		}
		return true;
	}

	/**
	 * Whether a worker is gone, asked the way that works for it: waitpid()
	 * for this process's own children, processAlive() for the zygote's.
	 * @method workerGone
	 * @param {array} $w a worker entry
	 * @return {boolean}
	 */
	protected function workerGone($w)
	{
		$pid = (int) ($w['pid'] ?? 0);
		if ($pid <= 0) return true;
		return empty($w['zygote']) ? self::hasExited($pid) : !self::processAlive($pid);
	}

	/**
	 * Reap a worker told to exit -- unless the zygote forked it, in which
	 * case it is the zygote's to reap.
	 * @method reapWorker
	 * @param {array} $w a worker entry
	 */
	protected function reapWorker($w)
	{
		if (!empty($w['zygote'])) return;
		$this->reap((int) ($w['pid'] ?? 0));
	}

	/**
	 * Who this pool's workers are, when the pool has a user of its own
	 * (Q.webserver.pools): array('name', 'plan' => Q_WebServer_RunAs::planFor(),
	 * 'ini' => array of ini settings applied in each worker after the switch).
	 * Null for the server's own pool, whose workers follow Q_WebServer_RunAs::plan().
	 * @property $identity
	 * @type array|null
	 */
	public $identity = null;

	/**
	 * Whether the one-time preparation of the parent -- the compat layer, the
	 * warm-up and the statics snapshot -- has been done. A server with several
	 * pools does it once, for the first; every pool forks from the same parent.
	 * @property $prepared
	 * @static
	 */
	static $prepared = false;

	/**
	 * @method __construct
	 * @param {integer} [$size=4]
	 * @param {array} [$identity=null] see $identity
	 */
	function __construct($size = null, $identity = null)
	{
		$this->identity = is_array($identity) ? $identity : null;
		// Load Fork abstraction (pcntl on Unix, FFI+dll on Windows)
		$forkFile = dirname(__DIR__) . '/WebServer/Fork.php';
		if (!class_exists('Q_WebServer_Fork', false) && is_file($forkFile)) {
			require_once $forkFile;
		}
		// The response capture buffer. Loaded here, in the parent and before
		// the source transform is installed, so every worker inherits it.
		if (!class_exists('Q_WebServer_Capture', false)) {
			require_once dirname(__DIR__) . '/WebServer/Capture.php';
		}
		if (!$this->canStartWorkers()) {
			throw new Exception(
				"Q_WebServer_Pool requires fork capability. "
				. "Install pcntl, or set Q.webserver.poolMode to \"portable\" "
				. "(workers started with proc_open), or use --workers=0 for php-cgi mode."
			);
		}
		$this->targetSize = $size ?: (int) Q_Config::get(
			'Q', 'webserver', 'workers', 4
		);
		$this->spareWorkers = max(0, min($this->targetSize,
			(int) Q_Config::get('Q', 'webserver', 'spareWorkers', 0)));
		$this->idleTimeout = max(1, (int) Q_Config::get('Q', 'webserver', 'idleWorkerTimeout', 60));
		$this->octane = !Q_Config::get(
			'Q', 'webserver', 'forkPerRequest', false
		);
		$this->maxRequests = (int) Q_Config::get(
			'Q', 'webserver', 'maxRequests', 1000
		);
		// Streaming responses: how long one may run, and how many workers
		// streams may hold at once. See superviseStreams() and dispatch().
		$this->streamTimeout = max(0, (int) Q_Config::get('Q', 'webserver', 'streamTimeout', 300));
		$this->streamShare = min(1.0, max(0.0,
			(float) Q_Config::get('Q', 'webserver', 'streamShare', 0.25)));
		$this->maxStreams = max(0, (int) Q_Config::get('Q', 'webserver', 'maxStreams', 0));
		$this->maxQueue = max(0, (int) Q_Config::get('Q', 'webserver', 'maxQueue', 256));

		// Compat, the warm-up and the statics snapshot: see prepareRuntime().
		$this->prepareParent();

		if (function_exists('pcntl_signal')) {
			pcntl_signal(SIGCHLD, SIG_DFL);
		}
		$initial = $this->spareWorkers > 0 ? $this->spareWorkers : $this->targetSize;
		for ($i = 0; $i < $initial; $i++) {
			$this->forkWorker();
		}
		$this->initialWorkersStarted();
		// Still before the first connection is accepted: the zygote forked
		// now holds no client, and neither will any worker it forks.
		if ($this->forksWorkers() and Q_Config::get('Q', 'webserver', 'zygote', true)) {
			if (self::zygoteSupported()) {
				$this->startZygote();
			} elseif (function_exists('socket_recvmsg') and !self::socketPassingWorks()) {
				fwrite(STDERR, sprintf("  zygote off: PHP %s does not pass sockets between processes intact"
					. " (SCM_RIGHTS); workers are forked from the server\n", PHP_VERSION));
			}
		}
		$pool = $this;
		Q_Evented::repeat(2.0, function () use ($pool) {
			$pool->reapPending();
			// Queued requests whose client has gone: their descriptors are
			// let go now, not when a worker would have rendered a page for
			// no one.
			$pool->prunePending();
			$pool->sweepDeadIdle();
		});
		// Streams: a client that left, and streams past streamTimeout. Every
		// second, so a worker learns of a departed client within about one.
		Q_Evented::repeat(1.0, function () use ($pool) {
			$pool->superviseStreams();
		});
		// Files the warm-up loaded that changed since (WarmupStamp): logged, so a
		// change that needs a restart does not look as if it did nothing.
		Q_Evented::repeat(10.0, function () {
			if (class_exists('Q_WebServer_WarmupStamp', false)) {
				Q_WebServer_WarmupStamp::check();
			}
		});
		if ($this->spareWorkers > 0) {
			Q_Evented::repeat(min(10.0, max(1.0, $this->idleTimeout / 4)), function () use ($pool) {
				$pool->retireIdleExtras();
			});
		}
	}

	/**
	 * Which kind of pool serves PHP: "fork" (workers forked from the server,
	 * the default wherever pcntl_fork() exists), "portable" (workers started
	 * as their own processes with proc_open(), Q_WebServer_PortablePool), or
	 * null when neither can run here.
	 *
	 * Q.webserver.poolMode (default: the QBIX_POOL_MODE environment variable)
	 * chooses: "fork", "portable", or "auto" (the
	 * default), which is fork when it is available and portable otherwise --
	 * on Windows, and on any PHP built without pcntl. Asked for fork where
	 * there is none, the answer is portable, with a warning; asked for
	 * portable, the answer is portable even where fork exists, which is how
	 * the portable pool is run and tested on Linux.
	 * @method mode
	 * @static
	 * @param {string|null} [$wanted] defaults to Q.webserver.poolMode
	 * @return {string|null}
	 */
	static function mode($wanted = null)
	{
		// The environment (QBIX_POOL_MODE) gives the default, so a whole test
		// suite can be run with one mode; the configuration still decides.
		if ($wanted === null) $wanted = Q_Config::get('Q', 'webserver', 'poolMode', getenv('QBIX_POOL_MODE') ?: 'auto');
		$wanted = strtolower(trim((string) $wanted));
		if (!class_exists('Q_WebServer_Fork', false)) require_once __DIR__ . '/Fork.php';
		// Fork means pcntl_fork(). Q_WebServer_Fork's FFI route on Windows is
		// not relied on: cloning a Windows process with open sockets is not
		// something Windows supports, so Windows workers are the portable pool.
		$fork = function_exists('pcntl_fork') && Q_WebServer_Fork::available();
		$portable = function_exists('proc_open') && function_exists('stream_socket_server');
		if ($wanted === 'portable') return $portable ? 'portable' : ($fork ? 'fork' : null);
		if ($wanted === 'fork') {
			if ($fork) return 'fork';
			if ($portable) {
				fwrite(STDERR, "  poolMode fork: no pcntl_fork() in this PHP; workers are started"
					. " as their own processes (portable)\n");
				return 'portable';
			}
			return null;
		}
		if ($wanted !== 'auto' and $wanted !== '') {
			fwrite(STDERR, "  poolMode \"$wanted\" is not fork, portable or auto; using auto\n");
		}
		return $fork ? 'fork' : ($portable ? 'portable' : null);
	}

	/**
	 * Whether this pool can start workers here: a forking pool needs fork.
	 * @method canStartWorkers
	 * @return {boolean}
	 */
	protected function canStartWorkers()
	{
		return Q_WebServer_Fork::available();
	}

	/**
	 * Whether workers are forked from this process -- and so whether a
	 * zygote can fork them instead. A portable pool starts new processes.
	 * @method forksWorkers
	 * @return {boolean}
	 */
	protected function forksWorkers()
	{
		return true;
	}

	/**
	 * Called once the constructor has started the first workers. A forked
	 * worker is ready the moment it exists; a portable one has to boot and
	 * connect first, and its pool waits for that here.
	 * @method initialWorkersStarted
	 */
	protected function initialWorkersStarted()
	{
	}

	/**
	 * Ask a worker to end (SIGTERM), or end it at once ($force, SIGKILL).
	 * @method signalWorker
	 * @param {array} $w a worker entry
	 * @param {boolean} $force
	 * @return {boolean}
	 */
	protected function signalWorker($w, $force)
	{
		$pid = (int) ($w['pid'] ?? 0);
		if ($pid <= 0 or !function_exists('posix_kill')) return false;
		return @posix_kill($pid, $force ? SIGKILL : SIGTERM);
	}

	/**
	 * What the parent does before the first worker exists: the compat layer,
	 * the warm-up and the statics snapshot (see prepareRuntime()). A pool
	 * whose workers are not forked from this process has them do it
	 * themselves instead (Q_WebServer_PortablePool).
	 * @method prepareParent
	 */
	protected function prepareParent()
	{
		self::prepareRuntime($this->octane);
	}

	/**
	 * Make this process what a worker starts from: the compat layer
	 * installed, the warm-up run (Q.webserver.warmup) and, for persistent
	 * workers, the clean statics snapshot taken. A forking pool does it once
	 * in the server, before the fork; a portable worker does it in its own
	 * process, before it takes its first request.
	 * @method prepareRuntime
	 * @static
	 * @param {boolean} $octane whether workers persist between requests
	 */
	static function prepareRuntime($octane)
	{
		// Compat on by default unless explicitly disabled, in either mode.
		// It shims the lifecycle functions for shared-nothing safety, which
		// only a persistent worker needs -- but it also shims header() and
		// setcookie(), which every worker needs. Those are no-ops under the
		// CLI SAPI, so without the shim headers_list() comes back empty and
		// the response goes out with neither Set-Cookie nor Location: the
		// credentials are accepted, the redirect is issued, and the session
		// cookie never reaches the browser.
		// Q_WebServer_Compat::init() returns immediately when compat is
		// configured off, so the decision stays with the config key and is
		// not implied by the fork mode.
		// Once per server, however many pools it has (see $prepared).
		if (!self::$prepared) {
		$compatSet = Q_Config::get('Q', 'compat', 'skipSourceCodeTransform', null);
		if ($compatSet === null) {
			Q_Config::set('Q', 'compat', 'skipSourceCodeTransform', false);
		}
		$compatFile = dirname(__DIR__) . '/WebServer/Compat.php';
		if (!class_exists('Q_WebServer_Compat', false) && is_file($compatFile)) {
			require_once $compatFile;
		}
		if (class_exists('Q_WebServer_Compat', false)) {
			Q_WebServer_Compat::init();
		}

		// Parent-side warm-up, before the snapshot and before the fork.
		//
		// This is the one lever that moves per-worker memory. A worker that
		// bootstraps a heavy framework on its first request builds that state in
		// its own heap -- private to it, paid once per worker. Measured on this
		// installation each warm worker held ~209 MB, so 64 of them was ~13 GB of
		// the same kernel loaded 64 times.
		//
		// Loading it HERE, in the parent, before the children exist, means fork()
		// hands every worker the same pages copy-on-write. They stay shared until
		// a worker writes to them, and a warmed framework is mostly read -- class
		// tables, parsed configuration, type registries -- so the shared fraction
		// is large and the private residue small.
		//
		// The warm-up is a script named by Q.webserver.warmup, run once in an
		// isolated scope. It is off unless configured, because what is safe to
		// load before a fork is application-specific: loading classes and parsing
		// configuration is fork-safe, but a database handle opened here would be
		// shared by every child and corrupt. The script's job is to warm the
		// former and open none of the latter; the app provides it.
		//
		// It has its own key, and must. It was first read from
		// Q.webserver.preload, which already meant something else: an autoloader
		// that Q_WebServer::start() requires before the pool exists -- before
		// Compat::init() above has installed the source transform. The script
		// therefore ran twice, and the first run compiled everything it loaded
		// with no transform at all. A class is compiled once and every forked
		// worker inherits it, so the whole kernel kept its real exit and its real
		// header(): exit ended the worker instead of the request (the AJAX
		// endpoints, which finish with eZExecution::cleanExit(), answered
		// "Worker died"), and header() under the CLI SAPI did nothing. Files a
		// worker loaded for itself were transformed as usual, which is why only
		// some paths broke. Here, after init(), the script's code is compiled
		// through the wrapper like everything else.
		$warmup = Q_Config::get('Q', 'webserver', 'warmup', null);
		if (is_string($warmup) && $warmup !== '' && is_file($warmup)) {
			$before = memory_get_usage(true);
			$obLevel = ob_get_level();
			$__run = static function ($__warmupFile) {
				require $__warmupFile;
			};
			// As the worker user (effective ids only, root comes back after):
			// the caches and compiled files the warm-up writes are then the
			// workers' to replace, not root's. Q.webserver.warmupAsUser false
			// runs it as root, as before.
			if (class_exists('Q_WebServer_RunAs', false) and Q_Config::get('Q', 'webserver', 'warmupAsUser', true) !== false) {
				$__inner = $__run;
				$__run = static function ($f) use ($__inner) { return Q_WebServer_RunAs::asUser(function () use ($__inner, $f) { return $__inner($f); }); };
			}
			// Files the warm-up names as needing a restart when they change: see WarmupStamp.
			if (!class_exists('Q_WebServer_WarmupStamp', false) && is_file(__DIR__ . '/WarmupStamp.php')) {
				require_once __DIR__ . '/WarmupStamp.php';
			}
			// What a failed warm-up has to leave behind: see WarmupGuard.
			$guardFile = __DIR__ . '/WarmupGuard.php';
			if (!class_exists('Q_WebServer_WarmupGuard', false) && is_file($guardFile)) {
				require_once $guardFile;
			}
			$guarded = class_exists('Q_WebServer_WarmupGuard', false);
			if ($guarded) {
				Q_WebServer_WarmupGuard::capture();
			}
			try {
				// The warm-up is application code: in uopz mode the hooks act.
				if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::enter();
				try {
					$__run($warmup);
				} finally {
					if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::leave();
				}
				// The warm-up loads the application's autoloader, which may map
				// this server's classes to the application's own copy of the
				// engine: ours go back in front, and any already loaded from
				// that copy is reported (Q_WebServer_OwnClasses).
				if (class_exists('Q_WebServer_OwnClasses', false)) {
					Q_WebServer_OwnClasses::claim();
					foreach (Q_WebServer_OwnClasses::foreign() as $__class => $__file) {
						fwrite(STDERR, "  warning: $__class was loaded from $__file, not from this server's files"
							. " (the warm-up loaded an application's copy of the engine)\n");
					}
				}
				// The warm-up is a request as far as the file wrapper is
				// concerned: it remembered the stat of every file it included,
				// and those memos are good for that request only. Nothing ended
				// it, so every worker inherited them and compared a file
				// rewritten after start against the warm-up's mtime -- found
				// it unchanged, and ran the old code. In fork-per-request mode
				// that was every request until a restart: a template edit
				// reached Apache at once and this server not at all.
				if (class_exists('Q_WebServer_CompatFileWrapper', false)) {
					Q_WebServer_CompatFileWrapper::forgetStats();
				}
				$grew = (memory_get_usage(true) - $before) / 1048576;
				fwrite(STDERR, sprintf(
					"  warm-up %s warmed %.1f MB in the parent (shared by every worker)\n",
					basename($warmup), $grew));
			} catch (\Throwable $e) {
				// A warm-up that throws must not stop the server from starting --
				// the workers can still warm themselves lazily, the old way.
				//
				// But not from the state it stopped in. It failed halfway
				// through a request, before its own clean-up, and the snapshot
				// below is what every worker restores before each request: kept,
				// every request began as the warm-up's, and was answered with
				// its page whatever it asked for. Put the parent back first.
				$undone = $guarded ? Q_WebServer_WarmupGuard::restore() : null;
				if (class_exists('Q_WebServer_CompatFileWrapper', false)) {
					Q_WebServer_CompatFileWrapper::forgetStats();
				}
				if (class_exists('Q_WebServer_Log', false)) {
					Q_WebServer_Log::error('warm-up ' . basename($warmup)
						. ' failed, workers will warm lazily: ' . $e->getMessage()
						. ($undone ? sprintf(' (undone: %d output buffers, %d globals, statics of %d classes)',
							$undone['buffers'], $undone['globals'], $undone['classes']) : ''));
				}
				fwrite(STDERR, '  warm-up ' . basename($warmup) . ' FAILED, its state was undone and workers warm lazily: '
					. $e->getMessage() . "\n");
			}
			// Either way the warm-up was a request, and nothing else ends it.
			$ended = self::endWarmupRequest($obLevel);
			if ($ended['shutdown'] or $ended['headers'] or $ended['buffers'] or $ended['session']) {
				fwrite(STDERR, sprintf("  warm-up %s ended: %d shutdown functions dropped unrun,"
					. " %d headers, %d output buffers%s\n", basename($warmup), $ended['shutdown'],
					$ended['headers'], $ended['buffers'], $ended['session'] ? ', an open session released' : ''));
			}
		}

		if ($octane) {
			$snapFile = dirname(__DIR__) . '/WebServer/Snapshot.php';
			if (!class_exists('Q_WebServer_Snapshot', false) && is_file($snapFile)) {
				require_once $snapFile;
			}
			if (class_exists('Q_WebServer_Snapshot', false)) {
				$n = Q_WebServer_Snapshot::take();
			}
		}
		self::$prepared = true;
		} // !self::$prepared
	}

	/**
	 * End the parent's warm-up as a worker ends a request, before the statics
	 * snapshot is taken and before any worker is forked.
	 *
	 * Nothing else ends it. What it left was inherited by every worker, and
	 * some of it by every request: the shutdown functions it registered ran
	 * in each worker's first request (in every request with a fresh worker
	 * per request), and the headers it set were in the snapshot each worker
	 * restores before a request. See Q_WebServer_Compat::endWarmup() for the
	 * compat layer's part; the output buffers it left open above $obLevel,
	 * the last error and the Platform's response state are dropped here.
	 *
	 * @method endWarmupRequest
	 * @static
	 * @param {integer} $obLevel ob_get_level() before the warm-up ran
	 * @return {array} 'shutdown', 'headers', 'session' as endWarmup() reports them, and 'buffers'
	 */
	static function endWarmupRequest($obLevel)
	{
		$done = array('shutdown' => 0, 'headers' => 0, 'session' => false, 'buffers' => 0);
		if (class_exists('Q_WebServer_Compat', false)) {
			$done = Q_WebServer_Compat::endWarmup() + $done;
		}
		while (ob_get_level() > $obLevel) {
			if (!@ob_end_clean()) break;
			$done['buffers']++;
		}
		error_clear_last();
		if (class_exists('Q_WebServer_State', false)) {
			Q_WebServer_State::clear();
		}
		if (class_exists('Q_Response', false) && method_exists('Q_Response', 'clear')) {
			try { Q_Response::clear(); } catch (\Throwable $e) { /* non-fatal */ }
		}
		return $done;
	}

	/**
	 * Dynamic pool: retire workers above the spare count that have been idle
	 * for longer than the idle timeout. Longest-idle first. Never touches a
	 * busy worker, and never goes below the spare count.
	 *
	 * @method retireIdleExtras
	 * @return {integer} how many were retired
	 */
	function retireIdleExtras()
	{
		if ($this->spareWorkers <= 0) return 0;
		$now = microtime(true);
		$idle = array();
		foreach ($this->workers as $i => $w) {
			if (empty($w['busy'])) $idle[$i] = $w['idleSince'] ?? $now;
		}
		asort($idle);
		$retired = 0;
		foreach ($idle as $i => $since) {
			if (count($this->workers) <= $this->spareWorkers) break;
			if ($now - $since < $this->idleTimeout) break;
			$this->retire($i);
			$retired++;
		}
		return $retired;
	}

	/**
	 * Take an idle worker out of the pool without forking a replacement.
	 */
	protected function retire($index)
	{
		if (isset($this->watchers[$index])) {
			Q_Evented::cancel($this->watchers[$index]);
			unset($this->watchers[$index]);
		}
		if (isset($this->workers[$index])) {
			$sock = $this->workers[$index]['socket'];
			// Closing its socket ends the worker: its blocking read returns
			// and childRun() leaves the loop.
			if (is_resource($sock)) @fclose($sock);
			$this->reapWorker($this->workers[$index]);
		}
		$this->forgetWorker($index);
	}

	/** The user this pool's workers run as, when the server gives up root for them; else null. */
	protected function workerUid()
	{
		if (!class_exists('Q_WebServer_RunAs', false)) return null;
		$plan = $this->identity !== null ? $this->identity['plan'] : Q_WebServer_RunAs::plan();
		return !empty($plan['switch']) ? (int) $plan['uid'] : null;
	}

	/**
	 * In a freshly forked worker or zygote: become this pool's user (the
	 * server's worker user, or the pool's own), or end the process. Then the
	 * pool's ini settings, so open_basedir and the like hold from the first
	 * line of application code. Each is checked: a setting PHP refuses ends
	 * the process too, rather than serving without it.
	 * @method dropToIdentity
	 * @param {string} $what worker|zygote, for messages
	 */
	protected function dropToIdentity($what)
	{
		if (class_exists('Q_WebServer_Body', false)) Q_WebServer_Body::closeAll();
		if (!class_exists('Q_WebServer_RunAs', false)) return;
		if ($this->identity !== null) {
			Q_WebServer_RunAs::adopt($this->identity['plan']);
			$what .= ' of pool ' . $this->identity['name'];
		}
		Q_WebServer_RunAs::dropOrExit($what);
		if ($this->identity === null) return;
		foreach ((array) ($this->identity['ini'] ?? array()) as $k => $v) {
			if (@ini_set((string) $k, (string) $v) === false and ini_get((string) $k) !== (string) $v) {
				fwrite(STDERR, date('H:i:s') . " $what " . getmypid() . ": ini $k could not be set, not serving\n");
				if (function_exists('posix_kill') and defined('SIGKILL')) posix_kill(getmypid(), SIGKILL);
				exit(78);
			}
		}
	}

	/**
	 * Fork one worker. Child inherits parent's loaded state
	 * via copy-on-write.
	 * @method forkWorker
	 * @return {integer} Worker index
	 */
	protected function forkWorker()
	{
		if ($this->zygote !== null) {
			$index = $this->forkWorkerViaZygote();
			if ($index !== null) return $index;
			// The zygote failed; it is gone and this fork falls through to
			// the server, as before the zygote existed.
		}

		// STREAM_PF_UNIX doesn't exist on Windows — use INET loopback
		$family = defined('STREAM_PF_UNIX') ? STREAM_PF_UNIX : STREAM_PF_INET;
		$pair = stream_socket_pair(
			$family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP
		);
		if (!$pair) throw new Exception("socketpair failed");

		$pid = Q_WebServer_Fork::fork();
		if ($pid === -1 || $pid === false) throw new Exception("fork failed");

		if ($pid === 0) {
			// ── CHILD ──
			//
			// fork() hands the child the parent's entire descriptor table. The
			// worker needs one descriptor -- its half of this pair -- and this
			// used to close exactly one: the other half. Everything else came
			// with it.
			//
			// What it inherited: the listening socket, the TLS listener, the
			// Unix socket, every client connection the parent had open at that
			// instant, and the parent's end of every *other* worker's socket
			// pair. A worker could therefore read another visitor's request,
			// and another worker's replies, on an installation serving one
			// site with one tenant. It also kept the listening socket alive
			// after the parent closed it.
			//
			// Order matters only in that all of it must happen before the
			// worker runs any application code.
			fclose($pair[0]);

			// The parent's end of every worker forked before this one.
			foreach ($this->workers as $other) {
				if (isset($other['socket']) and is_resource($other['socket'])) {
					@fclose($other['socket']);
				}
			}
			$this->workers = array();
			$this->watchers = array();

			// Listeners and client connections live on the server, not here.
			if (method_exists('Q_WebServer', 'closeInheritedDescriptors')) {
				Q_WebServer::closeInheritedDescriptors();
			}

			// And every other socket, whoever held it. The lists above are
			// the ones the server tracks; a worker forked while a request is
			// in flight -- a replacement, or a dynamic pool growing -- also
			// inherited that request's client, the clients of other busy
			// workers and of queued requests, none of which are on them. The
			// visitor then never saw the connection close (the worker held
			// it open, idle, indefinitely), and a worker could write to
			// another visitor's socket. Closing by kind rather than by list
			// cannot miss one that some future path forgets to register.
			self::closeInheritedSockets($pair[1]);

			// Whatever the parent had remembered about files -- from the
			// warm-up, or anything it included since -- describes the moment
			// of the fork, not this worker's first request. Stats are looked
			// up again; kept bytes and transforms are then checked against
			// them, so an entry for a file changed since is not used.
			if (class_exists('Q_WebServer_CompatFileWrapper', false)) {
				Q_WebServer_CompatFileWrapper::forgetStats(true);
				// A worker has request boundaries, so it may also remember
				// which paths exist; see existsAndIsDir().
				Q_WebServer_CompatFileWrapper::rememberExistence(true);
			}

			// Last before any application code: give up root (Q_WebServer_RunAs).
			// The sockets above are closed first, so a worker that cannot
			// switch leaves holding nothing of the server's.
			$this->dropToIdentity('worker');
			self::workerSignals();
			Q_WebServer_Fork::only(function () use ($pair) {
				self::childRun($pair[1], $this->octane, $this->maxRequests);
			}, 'worker');
		}

		// ── PARENT ──
		fclose($pair[1]);
		return $this->registerWorker($pid, $pair[0], false);
	}

	/**
	 * Enter a freshly forked worker in the pool: its end of the pair, idle,
	 * watched but not yet listened to.
	 * @method registerWorker
	 * @param {integer} $pid
	 * @param {resource} $sock the server's end of the worker's pair
	 * @param {boolean} $viaZygote whether the zygote forked it
	 * @return {integer} Worker index
	 */
	protected function registerWorker($pid, $sock, $viaZygote)
	{
		stream_set_blocking($sock, false);

		$index = $this->nextIndex++;
		$this->workers[$index] = array(
			'pid' => $pid, 'socket' => $sock, 'busy' => false,
			'idleSince' => microtime(true), 'zygote' => (bool) $viaZygote
		);

		$pool = $this;
		$this->watchers[$index] = Q_Evented::onReadable(
			$sock,
			function ($s) use ($pool, $index) {
				$pool->onWorkerData($index, $s);
			}
		);
		Q_Evented::disable($this->watchers[$index]);
		return $index;
	}

	// ── Zygote ───────────────────────────────────────────

	/**
	 * Fork the zygote (see $zygote). Called at the end of the constructor,
	 * before the server accepts its first connection.
	 * @method startZygote
	 * @return {boolean} whether it runs
	 */
	protected function startZygote()
	{
		$ctl = array();
		if (!@socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $ctl)) return false;
		$pid = Q_WebServer_Fork::fork();
		if ($pid === -1 || $pid === false) {
			socket_close($ctl[0]);
			socket_close($ctl[1]);
			return false;
		}
		if ($pid === 0) {
			// ── ZYGOTE ──
			// The hygiene a worker gets, so what the zygote passes on is
			// clean: not the server's end of any worker's pair, not the
			// listeners, not any other socket stream.
			socket_close($ctl[0]);
			foreach ($this->workers as $w) {
				if (isset($w['socket']) and is_resource($w['socket'])) @fclose($w['socket']);
			}
			$this->workers = array();
			$this->watchers = array();
			if (method_exists('Q_WebServer', 'closeInheritedDescriptors')) {
				Q_WebServer::closeInheritedDescriptors();
			}
			self::closeInheritedSockets(null);
			// The zygote gives up root itself, so every worker it forks is born
			// as the worker user and never held root at all.
			$this->dropToIdentity('zygote');
			Q_WebServer_Fork::only(function () use ($ctl) {
				self::zygoteMain($ctl[1], $this->octane, $this->maxRequests);
			}, 'zygote');
		}
		socket_close($ctl[1]);
		// A reply is four bytes; never wait long on a zygote that stopped.
		@socket_set_option($ctl[0], SOL_SOCKET, SO_RCVTIMEO, array('sec' => 5, 'usec' => 0));
		$this->zygote = array('pid' => $pid, 'ctl' => $ctl[0]);
		return true;
	}

	/**
	 * The zygote's life: receive a worker's end of a socket pair from the
	 * server, fork a worker onto it, answer with the worker's pid; reap
	 * workers as they exit; leave when the server closes the control socket.
	 * @method zygoteMain
	 * @static
	 * @param {Socket} $ctl
	 * @param {boolean} $octane
	 * @param {integer} $maxReqs
	 */
	protected static function zygoteMain($ctl, $octane, $maxReqs)
	{
		// Named, so `ps` (and a test) can tell it from the workers. Each
		// worker it forks puts the server's own command line back.
		$title = implode(' ', (array) ($_SERVER['argv'] ?? array()));
		if (function_exists('cli_set_process_title')) @cli_set_process_title('qbixserver: zygote');
		if (function_exists('pcntl_async_signals')) pcntl_async_signals(true);
		if (function_exists('pcntl_signal')) {
			// Not restarting the interrupted call ($restart_syscalls false):
			// the zygote spends its life blocked in socket_recvmsg(), and a
			// restarted call keeps the handler waiting for the next message --
			// every worker that exited meanwhile stayed a zombie until then.
			// Interrupted, recvmsg() returns EINTR and the loop goes round.
			pcntl_signal(SIGCHLD, function () {
				while (pcntl_waitpid(-1, $st, WNOHANG) > 0) {}
			}, false);
			pcntl_signal(SIGTERM, function () { exit(0); }, false);
			pcntl_signal(SIGHUP, SIG_IGN);
		}
		$space = socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1);
		// A signal that arrives a moment before recvmsg() is entered does not
		// interrupt it: the worker that exited then stayed a zombie until the
		// next one was forked, on a quiet server for hours. So the wait ends
		// by itself every second, and what has exited is reaped then.
		@socket_set_option($ctl, SOL_SOCKET, SO_RCVTIMEO, array('sec' => 1, 'usec' => 0));
		$again = array(SOCKET_EINTR, SOCKET_EAGAIN, SOCKET_EWOULDBLOCK);
		while (true) {
			while (pcntl_waitpid(-1, $st, WNOHANG) > 0) {}
			$msg = array('name' => array(), 'buffer_size' => 8, 'controllen' => $space);
			$n = @socket_recvmsg($ctl, $msg, 0);
			if ($n === false) {
				// A child exited and SIGCHLD interrupted the call. recvmsg()
				// records EINTR in the global error, not on the socket as
				// most socket calls do -- read only from the socket, the
				// interruption looked like a failure and the zygote left at
				// the first worker's exit.
				if (in_array(socket_last_error(), $again, true) or in_array(socket_last_error($ctl), $again, true)) {
					socket_clear_error();
					socket_clear_error($ctl);
					continue;
				}
				break;
			}
			if ($n === 0) break;   // the server is gone
			$fd = $msg['control'][0]['data'][0] ?? null;
			if ($fd === null) {
				@socket_write($ctl, pack('N', 0));
				continue;
			}
			$pid = Q_WebServer_Fork::fork();
			if ($pid === 0) {
				// ── WORKER, forked from the zygote ──
				socket_close($ctl);
				if ($title !== '' and function_exists('cli_set_process_title')) @cli_set_process_title($title);
				self::workerSignals();
				$stream = is_resource($fd) ? $fd : socket_export_stream($fd);
				if (class_exists('Q_WebServer_CompatFileWrapper', false)) {
					Q_WebServer_CompatFileWrapper::forgetStats(true);
					Q_WebServer_CompatFileWrapper::rememberExistence(true);
				}
				Q_WebServer_Fork::only(function () use ($stream, $octane, $maxReqs) {
					self::childRun($stream, $octane, $maxReqs);
				}, 'worker');
			}
			if (is_resource($fd)) @fclose($fd);
			else socket_close($fd);
			@socket_write($ctl, pack('N', $pid > 0 ? $pid : 0));
		}
		exit(0);
	}

	/**
	 * Fork a worker through the zygote. Null when the zygote failed -- it is
	 * stopped, and the caller forks from the server instead.
	 * @method forkWorkerViaZygote
	 * @return {integer|null} Worker index
	 */
	protected function forkWorkerViaZygote()
	{
		$family = defined('STREAM_PF_UNIX') ? STREAM_PF_UNIX : STREAM_PF_INET;
		$pair = @stream_socket_pair($family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		if (!$pair) return $this->zygoteFailed('socketpair failed');
		// The server takes signals all the time -- SIGCHLD whenever a worker
		// it forked itself exits, every signal the event loop watches -- and
		// any of them interrupts a blocking send or read here. Taken for a
		// failure, one interruption stopped a zygote that was working
		// perfectly: on alpha the first burst after every start. So an
		// interrupted call is retried, within one deadline for the lot.
		$ctl = $this->zygote['ctl'];
		$deadline = microtime(true) + 5.0;
		$interrupted = function () use ($ctl) {
			$e = socket_last_error($ctl) ?: socket_last_error();
			if ($e !== SOCKET_EINTR) return false;
			socket_clear_error($ctl);
			socket_clear_error();
			return true;
		};
		// Sent as the stream it is. Given a Socket object, PHP before 8.4
		// puts the wrong descriptor into the message (the zygote received
		// some other socket and every worker it forked answered nothing); a
		// stream resource arrives intact on 8.1 and later.
		do {
			$sent = @socket_sendmsg($ctl, array(
				'iov' => array('F'),
				'control' => array(array('level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => array($pair[1]))),
			), 0);
		} while ($sent === false and $interrupted() and microtime(true) < $deadline);
		// The zygote holds its own copy now.
		fclose($pair[1]);
		if (!$sent) {
			fclose($pair[0]);
			return $this->zygoteFailed('could not hand a socket to the zygote');
		}
		$reply = '';
		while (strlen($reply) < 4 and microtime(true) < $deadline) {
			$chunk = @socket_read($ctl, 4 - strlen($reply));
			if ($chunk === false) {
				if ($interrupted()) continue;
				break;
			}
			if ($chunk === '') break;   // the zygote is gone
			$reply .= $chunk;
		}
		$pid = strlen($reply) === 4 ? (int) unpack('N', $reply)[1] : 0;
		if ($pid <= 0) {
			fclose($pair[0]);
			return $this->zygoteFailed('the zygote did not fork a worker');
		}
		return $this->registerWorker($pid, $pair[0], true);
	}

	/**
	 * Give up on the zygote: stop it, say why, and fork from the server from
	 * now on.
	 * @method zygoteFailed
	 * @param {string} $why
	 * @return {null}
	 */
	protected function zygoteFailed($why)
	{
		if (class_exists('Q_WebServer_Log', false)) {
			Q_WebServer_Log::error('zygote: ' . $why . '; forking workers from the server from now on');
		}
		$this->stopZygote();
		return null;
	}

	/**
	 * Stop the zygote, if there is one. Its workers keep running: each ends
	 * when its socket pair closes, as any worker does.
	 * @method stopZygote
	 */
	function stopZygote()
	{
		if ($this->zygote === null) return;
		$pid = (int) $this->zygote['pid'];
		@socket_close($this->zygote['ctl']);
		$this->zygote = null;
		if ($pid > 0 and function_exists('posix_kill')) {
			@posix_kill($pid, SIGTERM);
			for ($i = 0; $i < 20; ++$i) {
				if (Q_WebServer_Fork::waitpid($pid, $st, 1) !== 0) return;
				usleep(10000);
			}
			@posix_kill($pid, SIGKILL);
			Q_WebServer_Fork::waitpid($pid, $st, 0);
		}
	}

	// ── Child process ────────────────────────────────────

	/**
	 * Called in a worker after each answer, with how many requests it has
	 * answered. A portable worker reports them to its supervisor ("DONE n").
	 * @property $afterRequest
	 * @type {callable|null}
	 * @static
	 */
	public static $afterRequest = null;

	/**
	 * Called in a worker with a line about each step of a request (frame
	 * read, script run); for tracing a pool on a system nobody can watch
	 * (Q_WebServer_PortablePool, QBIX_POOL_TRACE). Null: nothing is done.
	 * @property $traceHook
	 * @type {callable|null}
	 * @static
	 */
	public static $traceHook = null;

	/**
	 * Serve requests from the server over $socket until it closes or the
	 * worker has served $maxReqs: the worker's life, for a worker that is
	 * not forked (Q_WebServer_PortablePool).
	 * @method serve
	 * @static
	 * @param {resource} $socket
	 * @param {boolean} $octane
	 * @param {integer} $maxReqs
	 */
	static function serve($socket, $octane, $maxReqs)
	{
		self::childRun($socket, $octane, $maxReqs);
	}

	/**
	 * Child: handle requests. In octane mode, loops with snapshot restore
	 * between requests (0.05ms) instead of dying and re-forking (8ms).
	 * In classic mode, handles one request and exits.
	 *
	 * @method childRun
	 * @static
	 * @param {resource} $socket  Unix socket pair to the parent
	 * @param {boolean}  $octane  Whether to loop (true) or die after one (false)
	 * @param {integer}  $maxReqs Maximum requests before voluntary exit (0=unlimited)
	 */
	protected static function childRun($socket, $octane = false, $maxReqs = 0)
	{
		stream_set_blocking($socket, true);
		// An octane worker blocks on readExact() between requests, sometimes
		// for minutes. Without this, PHP's default_socket_timeout (60s) makes
		// that read return '' and the worker exits, so the first request after
		// an idle period gets a 502. There is no deadline on waiting for work.
		stream_set_timeout($socket, 86400);
		$handled = 0;
		$errorRun = 0;
		if (!class_exists('Q_WebServer_State', false)) require_once __DIR__ . '/State.php';
		$putBack = Q_WebServer_State::phpSettings();

		do {
			// Read length-prefixed request
			$hdr = self::readExact($socket, 4);
			if ($hdr === false) break;
			$len = unpack('N', $hdr)[1];
			if ($len > self::maxRequestFrame()) break;
			$json = self::readExact($socket, $len);
			if ($json === false) break;
			$req = json_decode($json, true);
			unset($json);
			if (self::$traceHook !== null) call_user_func(self::$traceHook, 'request frame read, ' . $len . ' bytes, '
				. (is_array($req) ? ($req['method'] ?? '?') . ' ' . ($req['uri'] ?? '?') : 'undecodable'));
			// The body, as the bytes it is, behind the message.
			if (is_array($req) and !empty($req['_raw'])) {
				if ($req['_raw'] > self::maxRequestFrame()) break;
				$bytes = self::readExact($socket, (int) $req['_raw']);
				if ($bytes === false) break;
				$req['body'] = $bytes;
				unset($bytes);
			}
			// Or the file it is in. Opened before anything else: the server
			// removes it when the request is over, and a script may still be
			// reading then.
			Q_WebServer_Body::setInput(null);
			if (is_array($req) and isset($req['_file'])) {
				$in = @fopen($req['_file'], 'rb');
				if (!$in) {
					self::writeMsg($socket, 500, 'Internal Server Error', array('Content-Type' => 'text/plain; charset=utf-8'));
					error_log('The file with the request body cannot be read: ' . $req['_file']);
					if (!$octane) break;
					continue;
				}
				Q_WebServer_Body::setInput($in);
				unset($in, $req['_file']);
			}
			if (is_array($req) and isset($req['_control'])) {
				// A word from the server about a request that has already
				// ended here -- the client of a stream left just as it
				// finished. Nothing to answer.
				continue;
			}
			if (!$req) {
				self::writeMsg($socket, 500, 'Bad message', array());
				if (!$octane) break;
				continue;
			}
			if (!empty($req['requestUndecodable'])) {
				// The parent could not encode this request at all, so there
				// is nothing to run. Say so, rather than running the payload
				// that stands in for it and serving the wrong page.
				self::writeMsg($socket, 400, 'Bad Request', array());
				if (!$octane) break;
				continue;
			}

			// Execute the PHP script. The heap peak is reset first so what
			// is read afterwards is this request's own high-water mark, for
			// the dashboard's live request list. Without the reset (PHP < 8.2)
			// the peak would span the whole process, so nothing is reported.
			$canPeak = function_exists('memory_reset_peak_usage');
			// The socket, for a response that streams (onCaptureFlush()).
			self::$requestSocket = $socket;
			if ($canPeak) memory_reset_peak_usage();
			$resp = self::executeScript($req);
			// A run of server errors: the worker answers this one and is
			// replaced (recycleAfterErrors()). Counted here, in a local, because
			// the statics of this class are put back after every request.
			$errorRun = self::errorRun($errorRun, $resp['status'] ?? 200);
			$errorLimit = self::recycleAfterErrors();
			if (($resp['recycle'] ?? '') === '' and $errorLimit > 0 and $errorRun >= $errorLimit) {
				$resp['recycle'] = sprintf('%d answers in a row were server errors (%d)',
					$errorRun, (int) ($resp['status'] ?? 0));
			}
			if (self::$traceHook !== null) call_user_func(self::$traceHook, 'script ran, status ' . ($resp['status'] ?? '?')
				. ', ' . strlen((string) ($resp['body'] ?? '')) . ' bytes');
			self::$requestSocket = null;
			self::writeMsg($socket, $resp['status'], $resp['body'],
				$resp['headers'], $resp['cookies'] ?? array(),
				$resp['recycle'] ?? '', $canPeak ? memory_get_peak_usage() : 0, $resp['file'] ?? null);
			$handled++;
			if (self::$afterRequest !== null) {
				try { call_user_func(self::$afterRequest, $handled); } catch (\Throwable $e) { /* reporting only */ }
			}
			// From here the worker resets itself; how long that takes goes to
			// the server with the next answer (see findIdle()).
			$resetStarted = hrtime(true);

			if (!$octane) {
				// This worker is about to exit. Compat has taken over
				// register_shutdown_function, so PHP's own shutdown will not
				// fire what the request registered -- and eZ writes its
				// session in one of those callbacks. Without this the session
				// is never stored: the login is accepted, the cookie goes out,
				// and the next request finds nothing behind it, so the user is
				// back at the login form.
				if (class_exists('Q_WebServer_Compat', false)
					and Q_WebServer_Compat::isEnabled()) {
					try {
						Q_WebServer_Compat::shutdown();
					} catch (\Throwable $e) {
						// The response is already on its way; a failure in
						// cleanup must not turn it into a lost request.
					}
				}
				break;
			}

			// ── Octane: reset state for the next request ──

			// Compat layer: fire shutdown callbacks, restore error/exception
			// handlers, unregister request autoloaders, restore env vars,
			// close sessions, clean up uploads — all BEFORE snapshot restore
			// so shutdown callbacks see the request's final state.
			if (class_exists('Q_WebServer_Compat', false)
				&& Q_WebServer_Compat::isEnabled()) {
				Q_WebServer_Compat::shutdown();
				// Re-init for next request (re-registers file:// wrapper)
				Q_WebServer_Compat::init();
			}

			// The file the body was in: the server has removed it, and it keeps
			// its place on the disk until it is closed here too.
			Q_WebServer_Body::setInput(null);

			// Static properties: the snapshot captures the clean state the parent
			// had after preloading. restoreStatics() resets them via
			// ReflectionProperty::setValue — 0.05ms, vs 8ms for fork.
			if (class_exists('Q_WebServer_Snapshot', false)) {
				// Scripts may declare classes that were not there at preload
				// time; track those too, so their request state is cleared
				// like everything else.
				Q_WebServer_Snapshot::updateNewClasses();
				Q_WebServer_Snapshot::restoreStatics();
			}

			// Global variables: remove anything the script added.
			// Keep superglobals and the server's own bookkeeping.
			$keepGlobals = array('_GET','_POST','_COOKIE','_SERVER','_REQUEST',
				'_FILES','_ENV','_SESSION','GLOBALS','argv','argc',
				'_Q_RAW_INPUT',
				// Which files of functions Composer's autoloader has included.
				// They stay included as long as the process lives, and without
				// this record it would include them, and declare them, again.
				'__composer_autoload_files');

			// Applications may keep a global of their own across requests.
			// A registry populated by an include_once is the case that needs
			// it: clearing the global leaves the registry empty while
			// include_once refuses to run the file that would fill it again,
			// so every later request in that worker sees an empty registry
			// and no way to refill it. Naming such a global is narrow and
			// reviewable; keeping globals wholesale is not, because the
			// request-scoped ones still have to be cleared.
			$extraGlobals = Q_Config::get('Q', 'webserver', 'keepGlobals', array());
			if (is_string($extraGlobals)) {
				$extraGlobals = preg_split('/\s*,\s*/', $extraGlobals, -1, PREG_SPLIT_NO_EMPTY);
			}
			if (is_array($extraGlobals) && $extraGlobals) {
				$keepGlobals = array_values(array_unique(
					array_merge($keepGlobals, $extraGlobals)
				));
			}
			foreach (array_keys($GLOBALS) as $gk) {
				if (!in_array($gk, $keepGlobals, true)) {
					unset($GLOBALS[$gk]);
				}
			}

			// Cycles the request left behind. Everything it built is now
			// unreachable, but objects that point at each other are freed
			// only by the cycle collector, and PHP runs that on its own only
			// when its root buffer fills -- raising the threshold each time a
			// run finds little, which in a process that never ends a request
			// means garbage piles up: measured at ~47 KB a request on an
			// Exponential install, flat with a collection here. Collected when
			// there is something to collect, not after every request: see
			// collectCycles().
			self::collectCycles();

			// Q.webserver.trimMemory: hand the memory manager's cached, unused chunks back to the system after each
			// request. A persistent worker keeps every 2 MB chunk its largest request needed; on a host with
			// hundreds of quiet sites that is most of each worker's memory while it waits. See trimMemory().
			self::trimMemory();

			// Superglobals: overwritten by executeScript() on next iteration.
			// Output buffers: the one capture buffer, emptied by Capture::end().
			// Error state: clear it.
			error_clear_last();

			// Response headers: clear Q_WebServer_State's accumulated headers
			// and any native header() calls from the previous request.
			if (class_exists('Q_WebServer_State', false)) {
				Q_WebServer_State::clear();
			}
			// Issue #16: also clear Q_Response accumulated state (scripts,
			// styles, cookies, errors) so they don't leak between requests.
			if (class_exists('Q_Response', false)
				&& method_exists('Q_Response', 'clear')) {
				Q_Response::clear();
			}
			if (function_exists('header_remove')) {
				@header_remove();
			}
			$putBack();

			// DB connections: flush transaction state. A persistent worker that
			// serves request A (which starts a transaction) and then request B
			// would leak A's uncommitted transaction into B. ROLLBACK is safe
			// even if no transaction is active (it's a no-op).
			if (class_exists('Db', false) && method_exists('Db', 'getConnection')) {
				try {
					foreach (Db::getConnections() as $conn) {
						if (method_exists($conn, 'rawQuery')) {
							$conn->rawQuery('ROLLBACK');
						}
					}
				} catch (\Throwable $e) { /* no DB configured — that's fine */ }
			}

			// Voluntary recycling: after N requests, exit so the parent
			// re-forks a clean worker. Safety net for state the snapshot
			// can't reach (C extension internals, accumulated closures).
			self::$lastResetMs = (hrtime(true) - $resetStarted) / 1e6;
			if ($maxReqs > 0 && $handled >= $maxReqs) break;
			// Free now: the server waits for this before it counts on this
			// worker again (workerReady()).
			self::writeReady($socket);

		} while (true);

		fclose($socket);
	}

	/**
	 * Run a page of handlers/ in this worker. An exit() in one never ends the
	 * worker, also with Q.compat.skipSourceCodeTransform: its files get the
	 * source transform, as where the server runs them itself
	 * (Q_WebServer::transformed()). The end of the request takes it off again.
	 */
	private static function runPage(array $page)
	{
		$skip = Q_Config::get('Q', 'compat', 'skipSourceCodeTransform', false);
		if (!$skip) return Q_WebServer::runHandlers(...$page);
		if (!class_exists('Q_WebServer_Compat', false)) require_once __DIR__ . '/Compat.php';
		Q_Config::set('Q', 'compat', 'skipSourceCodeTransform', false);
		try {
			Q_WebServer_Compat::init();
			Q_WebServer_Compat::enter();
			return Q_WebServer::runHandlers(...$page);
		} finally {
			Q_Config::set('Q', 'compat', 'skipSourceCodeTransform', $skip);
		}
	}

	/**
	 * Set up superglobals and include the PHP script.
	 * The script (index.php, action.php, etc.) internally calls
	 * Q_WebController::execute() or Q_ActionController::execute().
	 */
	protected static function executeScript($req)
	{
		// The per-request state holder, loaded before anything asks whether
		// it exists. Clearing it and collecting from it below are both
		// guarded by class_exists(..., false), and setcookie() records into
		// Q_Response without ever loading it -- so on a worker's first
		// request both were skipped and every cookie that request set was
		// dropped. A login answered by a freshly forked worker lost its
		// session cookie.
		if (!class_exists('Q_WebServer_State', false) and is_file(__DIR__ . '/State.php')) {
			require_once __DIR__ . '/State.php';
		}

		// An entry script listed in Q.webserver.freshProcess.scripts runs in a
		// process of its own, as PHP-FPM would run it, and never in this one:
		// it was not written for a process that already holds the application
		// (Exponential's SOAP and WebDAV servers redeclare functions the
		// kernel declares). Nothing of this worker's state is touched.
		if (!class_exists('Q_WebServer_FreshProcess', false) and is_file(__DIR__ . '/FreshProcess.php')) {
			require_once __DIR__ . '/FreshProcess.php';
		}
		if (class_exists('Q_WebServer_FreshProcess', false)
			and Q_WebServer_FreshProcess::wants($req['scriptName'] ?? '')) {
			$fresh = Q_WebServer_FreshProcess::run($req + array('bodyStream' => Q_WebServer_Body::$input, 'answerFile' => true));
			if ($fresh !== null) {
				self::$responseStreamed = false;
				return array('status' => $fresh['status'], 'body' => $fresh['body'],
					'headers' => $fresh['headers'], 'cookies' => $fresh['cookies'],
					'recycle' => '', 'streamed' => false, 'file' => $fresh['file'] ?? null);
			}
		}

		// ── Reset ALL superglobals to prevent cross-request leaks ──
		// $_SERVER: strip all HTTP_* headers and app-injected keys from
		// the previous request, then repopulate from this request only.
		foreach (array_keys($_SERVER) as $k) {
			if (strncmp($k, 'HTTP_', 5) === 0) unset($_SERVER[$k]);
		}
		unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
		// Remove any keys the previous script injected
		$_serverKeep = array('PATH','HOME','LANG','USER','SHELL','TERM',
			'SHLVL','_','SERVER_SOFTWARE','GATEWAY_INTERFACE',
			'REQUEST_SCHEME','HTTPS','PHP_SELF','argv','argc');
		// Of the REQUEST_* keys only those the server sets itself survive:
		// a key a script added under that prefix (a request filter's verdict,
		// for instance) belongs to its request and must not reach the next one.
		$_serverRequestKeys = array('REQUEST_METHOD','REQUEST_URI','REQUEST_SCHEME',
			'REQUEST_TIME','REQUEST_TIME_FLOAT');
		foreach (array_keys($_SERVER) as $k) {
			if (!in_array($k, $_serverKeep, true)
				&& !in_array($k, $_serverRequestKeys, true)
				&& strncmp($k, 'SERVER_', 7) !== 0
				&& strncmp($k, 'SCRIPT_', 7) !== 0
				&& strncmp($k, 'DOCUMENT_', 9) !== 0
				&& strncmp($k, 'REMOTE_', 7) !== 0
				&& strncmp($k, 'QUERY_', 6) !== 0
			) {
				unset($_SERVER[$k]);
			}
		}

		$_SERVER['REQUEST_METHOD'] = $req['method'];
		$_SERVER['REQUEST_URI'] = $req['uri'];
		// When this request started, as every SAPI reports it. A worker kept
		// the values of the process that forked it, so in a persistent worker
		// every request claimed to have started when the server did -- and an
		// application that keys a per-request cache on REQUEST_TIME_FLOAT
		// kept that cache for the worker's whole life, serving one request's
		// data to the next.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
		$_SERVER['REQUEST_TIME'] = (int) $_SERVER['REQUEST_TIME_FLOAT'];
		$_SERVER['QUERY_STRING'] = $req['query'] ?? '';
		$_SERVER['SCRIPT_FILENAME'] = $req['scriptFilename'];
		$_SERVER['SCRIPT_NAME'] = $req['scriptName'] ?? '/index.php';
		$_pathInfo = (string) ($req['pathInfo'] ?? '');
		$_SERVER['PHP_SELF'] = ($req['scriptName'] ?? '/index.php') . $_pathInfo;
		$_SERVER['PATH_INFO'] = $_pathInfo;
		$_SERVER['PATH_TRANSLATED'] = $_pathInfo !== ''
			? rtrim((string) ($req['documentRoot'] ?? ''), '/') . $_pathInfo : $req['scriptFilename'];
		$_SERVER['DOCUMENT_ROOT'] = $req['documentRoot'] ?? '';
		// SERVER_NAME is the host, without the port. SERVER_PORT is the port.
		//
		// Assigning the raw Host header here put "example.com:8080" in a
		// variable every CGI-speaking application expects to be a bare
		// hostname, and applications do arithmetic on it. One of them derived a
		// request path by removing the server name from the front of a URL and
		// was left holding ":8080/admin/setup/info", which it then stored as
		// the page to return to after signing in -- so signing in landed on
		// /admin/%3A8080/admin/setup/info and a 404.
		//
		// Split on the last colon so an IPv6 literal in brackets survives.
		$host = (string) ($req['headers']['host'] ?? 'localhost');
		if ($host === '') {
			$host = 'localhost';
		} else if ($host[0] === '[') {
			$end = strpos($host, ']');
			if ($end !== false) $host = substr($host, 0, $end + 1);
		} else {
			$colon = strrpos($host, ':');
			if ($colon !== false) $host = substr($host, 0, $colon);
		}
		$_SERVER['SERVER_NAME'] = $host;
		$_SERVER['SERVER_PORT'] = $req['serverPort'] ?? '8080';
		$_SERVER['REMOTE_ADDR'] = $req['remoteAddr'] ?? '127.0.0.1';
		$_SERVER['REMOTE_PORT'] = (string) ($req['remotePort'] ?? 0);
		$_SERVER['SERVER_SOFTWARE'] = 'QbixServer/' . Q_WebServer::version();
		$_SERVER['GATEWAY_INTERFACE'] = 'CGI/1.1';
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

		Q_WebServer::headerVariables($req['headers'], $_SERVER);
		if (isset($req['headers']['content-type']))
			$_SERVER['CONTENT_TYPE'] = $req['headers']['content-type'];
		if (isset($req['headers']['content-length']))
			$_SERVER['CONTENT_LENGTH'] = $req['headers']['content-length'];

		// REQUEST_SCHEME / HTTPS: this connection's TLS, or a trusted proxy's
		// forwarded protocol, which the parent has already checked. The
		// header itself is not read here: any client can send it.
		if (!empty($req['https']) || !empty($req['forwardedHttps'])) {
			$_SERVER['HTTPS'] = 'on';
			$_SERVER['REQUEST_SCHEME'] = 'https';
		} else {
			$_SERVER['REQUEST_SCHEME'] = 'http';
			unset($_SERVER['HTTPS']);
		}

		// PHP_AUTH_USER / PHP_AUTH_PW from Authorization header
		$authHeader = $req['headers']['authorization'] ?? '';
		if ($authHeader && stripos($authHeader, 'Basic ') === 0) {
			$decoded = base64_decode(substr($authHeader, 6));
			if ($decoded !== false && strpos($decoded, ':') !== false) {
				list($user, $pass) = explode(':', $decoded, 2);
				$_SERVER['PHP_AUTH_USER'] = $user;
				$_SERVER['PHP_AUTH_PW'] = $pass;
			}
		} else {
			unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
		}

		// Populate getallheaders() / apache_request_headers()
		if (!class_exists('Q_WebServer_GetAllHeaders', false)) {
			$_gah = __DIR__ . '/GetAllHeaders.php';
			if (is_file($_gah)) require_once $_gah;
		}
		if (class_exists('Q_WebServer_GetAllHeaders', false)) {
			Q_WebServer_GetAllHeaders::register();
			Q_WebServer_GetAllHeaders::set(
				$req['headers'] ?? array(),
				$req['rawHeaders'] ?? array()
			);
		}

		// ── Clear and rebuild all input superglobals ──
		$_GET = $_POST = $_REQUEST = $_FILES = array();
		$_COOKIE = array();
		if (!empty($req['query'])) parse_str($req['query'], $_GET);

		// Parse cookies from the Cookie header
		$cookieHeader = $req['headers']['cookie'] ?? '';
		if ($cookieHeader !== '') {
			foreach (explode(';', $cookieHeader) as $c) {
				$c = trim($c);
				if ($c === '') continue;
				$eq = strpos($c, '=');
				if ($eq !== false) {
					$_COOKIE[urldecode(substr($c, 0, $eq))] = urldecode(substr($c, $eq + 1));
				}
			}
		}

		$ct = strtolower($req['headers']['content-type'] ?? '');
		$origCt = $req['headers']['content-type'] ?? '';
		$raw = $req['body'] ?? '';
		$inFile = Q_WebServer_Body::$input;
		if ($inFile and (strpos($ct, 'application/x-www-form-urlencoded') !== false or strpos($ct, 'application/json') !== false)) {
			// Taken apart as a whole, so needed as a whole.
			if (!Q_WebServer_Body::fits(fstat($inFile)['size'])) return array('status' => 413, 'body' => 'Payload Too Large',
				'headers' => array('Content-Type' => 'text/plain; charset=utf-8'), 'recycle' => '', 'streamed' => false);
			rewind($inFile);
			$raw = (string) stream_get_contents($inFile);
			Q_WebServer_Body::setInput($inFile = null);
		}
		if ($inFile and strpos($ct, 'multipart/form-data') !== false) {
			rewind($inFile);
			if (!\Q_WebServer_Multipart::parse($inFile, $origCt, $_POST, $_FILES)) return array('status' => 413, 'body' => 'Payload Too Large',
				'headers' => array('Content-Type' => 'text/plain; charset=utf-8'), 'recycle' => '', 'streamed' => false);
		} elseif (strpos($ct, 'application/x-www-form-urlencoded') !== false) {
			parse_str($raw, $_POST);
		} elseif (strpos($ct, 'application/json') !== false) {
			$_POST = json_decode($raw, true) ?: array();
		} elseif (strpos($ct, 'multipart/form-data') !== false) {
			\Q_WebServer::parseMultipart($origCt, $raw, $_POST, $_FILES);
		}
		$_REQUEST = array_merge($_GET, $_POST);
		if (isset($req['page'])) {
			// What Q_Request::input() gives.
			if ($inFile and Q_WebServer_Body::fits(fstat($inFile)['size'])) {
				rewind($inFile);
				$raw = (string) stream_get_contents($inFile);
			}
			\Q_WebServer_State::setInput($raw);
			if (class_exists('Q_Request') and property_exists('Q_Request', 'input')) Q_Request::$input = $raw;
		}

		// php://input workaround — register a custom stream wrapper
		// so file_get_contents('php://input') works in persistent workers.
		// PHP's built-in php://input is empty in CLI SAPI for included scripts.
		$GLOBALS['_Q_RAW_INPUT'] = $raw;
		if (!self::$inputWrapperRegistered) {
			stream_wrapper_unregister('php');
			stream_wrapper_register('php', 'Q_WebServer_PhpInputStream');
			self::$inputWrapperRegistered = true;
		}

		// Look at the files served so far again before this request runs, not
		// after the last one ended: a file rewritten while the worker sat
		// idle was otherwise served once more from the opcode cache's old
		// compile, which with opcache.revalidate_freq > 0 does not look at the
		// file itself for that long. See CompatFileWrapper::startRequest().
		if (class_exists('Q_WebServer_CompatFileWrapper', false)) {
			Q_WebServer_CompatFileWrapper::startRequest();
		}

		// One capture buffer for the life of the worker, reused per request --
		// see Q_WebServer_Capture for why it is not opened afresh each time.
		Q_WebServer_Capture::$files = true;
		Q_WebServer_Capture::begin();
		// A response may stream: on each flush, once it has asked to (see
		// onCaptureFlush()), what it printed goes to the server at once.
		self::$inRequest = true;
		self::$streamStarted = false;
		self::$aborted = false;
		self::$ignoreAbort = (int) ini_get('ignore_user_abort');
		Q_WebServer_Capture::$onFlush = array(__CLASS__, 'onCaptureFlush');
		$status = 200;
		$headers = array();
		// mod_php and fpm run a script with its own directory as the working
		// directory. A persistent worker has no reason to change directory at
		// all, so it kept the one the server was started in -- and an
		// application resolving a relative path got the server's directory
		// instead of its own. eZ Publish wrote its template cache into the
		// server's tree, read a half-written file back and died on a parse
		// error pointing at a file it had never heard of.
		$prevCwd = getcwd();
		$scriptDir = dirname($req['scriptFilename']);
		if ($scriptDir !== '' and is_dir($scriptDir)) {
			@chdir($scriptDir);
		}

		// The script runs in this function's scope, so whatever it names $e is
		// in scope here too; the failure is kept under a name of our own.
		$__qPoolFailure = null;
		$__qPoolReturned = null;
		// uopz compat mode: the hooks act from here to the end of the script
		// (no-op in wrapper mode). See Q_WebServer_Compat::enter().
		if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::enter();
		try {
			if (isset($req['page'])) $status = self::runPage($req['page']);
			else {
				if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::onceBegin($req['scriptFilename']);
				$__qPoolReturned = include($req['scriptFilename']);
			}
			// Collect headers from native header() (works in fpm, no-op in CLI)
			foreach (headers_list() as $h) {
				if (strpos($h, ':') !== false) {
					list($k, $v) = explode(':', $h, 2);
					// each Set-Cookie its own line (State::rawCookie), never over the one before
					if (strcasecmp(trim($k), 'Set-Cookie') === 0 and class_exists('Q_WebServer_State', false)) {
						if (!in_array(trim($v), \Q_WebServer_State::rawCookies(), true)) \Q_WebServer_State::rawCookie(trim($v), false);
						continue;
					}
					$headers[trim($k)] = trim($v);
				}
			}
			// Also collect headers from Q_WebServer_State (works in CLI/octane)
			if (class_exists('Q_WebServer_State', false)) {
				foreach (\Q_WebServer_State::getHeaders() as $k => $v) {
					$headers[$k] = $v;
				}
			}
			$code = http_response_code();
			if ($code && $code !== 200) $status = $code;

			// Check Q_WebServer_State for status code (CLI SAPI ignores http_response_code)
			if (class_exists('Q_WebServer_State', false)) {
				$stateCode = \Q_WebServer_State::getStatusCode();
				if ($stateCode && $stateCode !== 200) $status = $stateCode;
			}

			// Recover status from the Platform's own error state.
			// Same fix as dispatchToQ: http_response_code() is a no-op under
			// CLI SAPI, so the Platform's 412/424 errors arrive as 200.
			if ($status === 200 and !isset($req['page'])
			and class_exists('Q_Response', false)
			and method_exists('Q_Response', 'getErrors')) {
				try {
					foreach ((array) \Q_Response::getErrors() as $err) {
						if (is_object($err) and !empty($err->httpResponseCode)) {
							$status = (int) $err->httpResponseCode;
							break;
						}
					}
				} catch (\Throwable $ignore) {}
			}
		} catch (\Q_WebServer_ExitSignal $e) {
			// The script called exit or die. That is an ordinary end of a
			// request, not a failure: whatever it printed before stopping is
			// the response, and the headers it set still stand. Only the
			// process must not actually end, because the process is a worker
			// that has other requests to serve.
			foreach (headers_list() as $h) {
				if (strpos($h, ':') !== false) {
					list($k, $v) = explode(':', $h, 2);
					// each Set-Cookie its own line (State::rawCookie), never over the one before
					if (strcasecmp(trim($k), 'Set-Cookie') === 0 and class_exists('Q_WebServer_State', false)) {
						if (!in_array(trim($v), \Q_WebServer_State::rawCookies(), true)) \Q_WebServer_State::rawCookie(trim($v), false);
						continue;
					}
					$headers[trim($k)] = trim($v);
				}
			}
			if (class_exists('Q_WebServer_State', false)) {
				foreach (\Q_WebServer_State::getHeaders() as $k => $v) {
					$headers[$k] = $v;
				}
				$stateCode = \Q_WebServer_State::getStatusCode();
				if ($stateCode and $stateCode !== 200) $status = $stateCode;
			}
			$code = http_response_code();
			if ($code and $code !== 200 and $status === 200) $status = $code;
		} catch (\Throwable $e) {
			$status = 500;
			Q_WebServer_Capture::discard();
			// The log always gets where it happened, the first frames, and
			// every previous exception with its own file and line -- a
			// framework's outer exception is often only "something went wrong
			// while doing X".
			if (class_exists('Q_WebServer_ErrorReport')) {
				Q_WebServer_ErrorReport::log($e, 'worker ' . getmypid());
			} else {
				fwrite(STDERR, sprintf("  worker %d: uncaught %s at %s:%d\n",
					getmypid(), get_class($e), $e->getFile(), $e->getLine()));
			}
			// A connection this worker kept (to a database, a cache) is gone:
			// the worker answers this request and is replaced by a fresh one,
			// which connects again, instead of failing on the dead handle
			// for every request it serves from now on.
			$lost = self::connectionLost($e);
			if ($lost !== '' and self::$retireReason === '') {
				self::$retireReason = 'connection lost: ' . $lost;
			}
			$__qPoolFailure = $e;
		}
		if (class_exists('Q_WebServer_Compat', false)) {
			Q_WebServer_Compat::leave();
			Q_WebServer_Compat::onceEnd();
		}
		if ($__qPoolFailure !== null and self::$streamStarted) {
			// The status line and part of the body are already with the
			// client, so an error page can neither replace them nor follow
			// them: the stream just ends here. The log has the reason.
			Q_WebServer_Capture::discard();
		} elseif ($__qPoolFailure !== null and isset($req['page'])) {
			// As a page is answered in a process forked for it.
			$headers['Content-Type'] = 'application/json';
			echo json_encode(array('error' => Q_WebServer_ErrorReport::body($__qPoolFailure)));
		} elseif ($__qPoolFailure !== null) {
			$e = $__qPoolFailure;
			// PHP hands an uncaught exception to the handler the application
			// registered with set_exception_handler(), and so does this. The
			// worker catches it first -- it must, to keep serving -- and used
			// to answer with the message instead: an application's own error
			// page never ran, and what the visitor saw was the developer's
			// text (for a database that refused the password, its user name).
			$handled = false;
			$debug = class_exists('Q_WebServer_ErrorReport') && Q_WebServer_ErrorReport::debug();
			if (!$debug) {
				$handler = set_exception_handler(null);
				set_exception_handler($handler);
				if (is_callable($handler)) {
					if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::enter();
					try {
						call_user_func($handler, $e);
						$handled = true;
					} catch (\Q_WebServer_ExitSignal $exit) {
						$handled = true;   // handlers end with exit; that is their normal end
					} catch (\Throwable $inner) {
						Q_WebServer_Capture::discard();
						Q_WebServer_ErrorReport::log($inner, 'worker ' . getmypid() . ' (exception handler)');
					}
					if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::leave();
				}
			}
			if ($handled) {
				// Whatever status and headers the handler set, as for a script.
				foreach (headers_list() as $h) {
					if (strpos($h, ':') !== false) {
						list($k, $v) = explode(':', $h, 2);
						// each Set-Cookie its own line (State::rawCookie), never over the one before
						if (strcasecmp(trim($k), 'Set-Cookie') === 0 and class_exists('Q_WebServer_State', false)) {
							if (!in_array(trim($v), \Q_WebServer_State::rawCookies(), true)) \Q_WebServer_State::rawCookie(trim($v), false);
							continue;
						}
						$headers[trim($k)] = trim($v);
					}
				}
				if (class_exists('Q_WebServer_State', false)) {
					foreach (\Q_WebServer_State::getHeaders() as $k => $v) $headers[$k] = $v;
					$stateCode = \Q_WebServer_State::getStatusCode();
					if ($stateCode and $stateCode !== 200) $status = $stateCode;
				}
				if ($status === 200) $status = 500;
			} elseif ($debug) {
				// --debug: what went wrong, where, and how it got there.
				$headers['Content-Type'] = 'text/plain; charset=utf-8';
				echo Q_WebServer_ErrorReport::body($e, true);
			} else {
				// No handler of its own: the server's designed page, and
				// nothing of the message.
				$headers['Content-Type'] = 'text/html; charset=utf-8';
				echo Q_WebServer::renderErrorPage(500);
			}
		}
		// Back to where the worker started, so the next request is not
		// affected by where this one went.
		if ($prevCwd !== false) {
			@chdir($prevCwd);
		}

		// Everything the script printed, including buffers it left open. The
		// hook goes first: a response that has not started streaming by now is
		// answered whole, with its length, even if it asked to stream; one that
		// has gets the rest in its last frame.
		Q_WebServer_Capture::$onFlush = null;
		$body = Q_WebServer_Capture::end();
		$streamed = self::$streamStarted;
		if ($streamed) $body .= Q_WebServer_Capture::text();
		$file = Q_WebServer_Capture::file();
		if ($file === false) {
			error_log('no room on the disk for the answer to ' . ($req['uri'] ?? '') . ' (Q.webserver.body.keepFree)');
			$file = null;
			$status = 503;
			$headers = array('Content-Type' => 'text/html; charset=utf-8', 'Retry-After' => '30');
			$body = Q_WebServer::renderErrorPage(503);
		}
		self::$responseStreamed = $streamed;   // for writeMsg()
		if ($streamed and self::$aborted) $body = '';
		if ($body === '' and $status === 200 and !$streamed and $file === null and is_object($__qPoolReturned)
		and class_exists('Q_WebServer_Compat', false)) {
			Q_WebServer_Compat::notRun($req['scriptFilename']);
		}
		self::$inRequest = false;
		self::$streamStarted = false;
		self::$aborted = false;

		// Health, checked on every request, so that nothing a script or the
		// server itself holds on to can grow without bound. A worker whose
		// output buffers did not come back to one-and-empty, or whose heap is
		// past the ceiling, answers this request and is then replaced by the
		// parent -- which also logs why, so a leak is named the first time it
		// happens instead of being found as a machine out of memory.
		$recycle = '';
		if (self::$retireReason !== '') {
			$recycle = strncmp(self::$retireReason, 'connection lost: ', 17) === 0
				? self::$retireReason : 'asked by the application: ' . self::$retireReason;
			self::$retireReason = '';
		} elseif (!Q_WebServer_Capture::balanced()) {
			$recycle = 'output buffers did not return to the capture buffer'
				. ' (level ' . ob_get_level() . ')';
		} else {
			$ceiling = self::memoryCeiling();
			$heap = memory_get_usage();
			if ($ceiling > 0 and $heap > $ceiling) {
				$recycle = sprintf('heap %.0f MB over the %.0f MB ceiling',
					$heap / 1048576, $ceiling / 1048576);
			}
		}
		// PHP 8.0 does not keep a static property's declared default apart
		// from its value, so the snapshot reads the defaults of classes this
		// request declared from their source (Snapshot::declaredDefault()).
		// Done here, before the answer goes out, so that a worker holding a
		// static it cannot put back is replaced instead of serving the next
		// request with this one's value in it.
		if ($recycle === '' and PHP_VERSION_ID < 80100 and class_exists('Q_WebServer_Snapshot', false)) {
			Q_WebServer_Snapshot::updateNewClasses();
			if ($unknown = Q_WebServer_Snapshot::unknownDefaults()) {
				$recycle = 'PHP 8.0 cannot tell the declared default of ' . $unknown[0]
					. (count($unknown) > 1 ? ' and ' . (count($unknown) - 1) . ' more' : '')
					. ', so this worker could not put it back';
			}
		}

		// Cookies live in Q_Response, which is the worker's memory. The
		// parent used to read its own copy when writing the response and so
		// found nothing: setcookie() reached the client from no script at
		// all. Carry them across with the response.
		$cookies = array();
		if (class_exists('Q_WebServer_State', false)
		and method_exists('Q_WebServer_State', 'cookieHeaders')) {
			$cookies = (array) Q_WebServer_State::cookieHeaders();
		}
		return compact('status', 'body', 'headers', 'cookies', 'recycle', 'streamed', 'file');
	}

	// ── Streaming responses, worker side ─────────────────────────────
	//
	// A pooled worker captures what a script prints and sends it to the
	// server in one message when the script ends. A response that streams --
	// Server-Sent Events above all -- cannot wait for that: it is many small
	// pieces over seconds or minutes, and the client needs each as it is
	// written. So a response that asks to stream (Content-Type
	// text/event-stream, X-Accel-Buffering: no, or
	// Q_WebServer_State::setStreaming(true)) sends its status and headers on
	// its first flush, and then everything it prints on each flush, as frames
	// of their own: {"_stream":"head"}, {"_stream":"data"}, and finally the
	// usual response message marked {"_stream":"end"}. The server writes them
	// to the client as they arrive -- chunked over HTTP/1.1, DATA frames over
	// HTTP/2 -- with no Content-Length and nothing stored in the cache.
	//
	// The server tells the worker when the client has gone with a control
	// frame ({"_control":"abort"}) on the same socket. The worker looks for it
	// at every flush and whenever the script asks connection_aborted(); with
	// ignore_user_abort off, as under fpm, the next flush ends the request.

	/** The socket to the server while a request runs; null between requests. */
	protected static $requestSocket = null;

	/**
	 * How long this worker's last between-request reset took, in ms: sent
	 * with its next answer (_reset), so the server knows for how long after
	 * an answer the worker is not free yet (see findIdle()).
	 */
	protected static $lastResetMs = 0.0;

	/** Whether a request is running in this worker. */
	protected static $inRequest = false;

	/** Whether this request's status and headers have gone out. */
	protected static $streamStarted = false;

	/** Whether the response writeMsg() sends next ends a stream. */
	protected static $responseStreamed = false;

	/** Whether the server said this request's client has gone. */
	protected static $aborted = false;

	/** ignore_user_abort() for this request. */
	protected static $ignoreAbort = 0;

	/**
	 * Whether a request is running in this process as a pooled worker.
	 * @method inRequest
	 * @static
	 * @return {boolean}
	 */
	static function inRequest()
	{
		return self::$inRequest;
	}

	/**
	 * Called by the capture buffer after every flush during a request: once
	 * the response streams, send what was flushed.
	 *
	 * @method onCaptureFlush
	 * @static
	 */
	static function onCaptureFlush()
	{
		if (!self::$inRequest or !self::$requestSocket) return;
		if (self::$aborted) {
			Q_WebServer_Capture::take();   // nobody to send it to
			return;
		}
		if (!self::$streamStarted) {
			if (!class_exists('Q_WebServer_State', false)
				or !Q_WebServer_State::isStreaming()) return;   // answered whole, at the end
			self::$streamStarted = true;
			$head = self::responseHead();
			$head['_stream'] = 'head';
			if (!self::writeFrame(self::$requestSocket, $head)) {
				self::$aborted = true;
				return;
			}
		}
		$data = Q_WebServer_Capture::take();
		if ($data !== '' and !self::writeFrame(self::$requestSocket,
			array('_stream' => 'data', 'body' => $data))) {
			self::$aborted = true;
			return;
		}
		self::pollControl();
	}

	/**
	 * flush() in a pooled request: push what the script printed to the
	 * client if the response streams, then end the request if the client has
	 * gone and the script does not ignore that.
	 *
	 * Only output that is in no buffer of the script's own leaves, as under
	 * fpm: flush() never empties an application's ob_start() buffer.
	 *
	 * @method streamFlush
	 * @static
	 * @throws {Q_WebServer_ExitSignal} when the client is gone and
	 *   ignore_user_abort is off
	 */
	static function streamFlush()
	{
		if (!self::$inRequest) return;
		$level = Q_WebServer_Capture::level();
		if ($level > 0 and ob_get_level() === $level) {
			@ob_flush();
		}
		if (self::$streamStarted) self::pollControl();
		if (self::$aborted and !self::$ignoreAbort) {
			throw new Q_WebServer_ExitSignal(0);
		}
	}

	/**
	 * Whether the client of this request has gone, as connection_aborted().
	 * @method clientAborted
	 * @static
	 * @return {boolean}
	 */
	static function clientAborted()
	{
		if (self::$streamStarted) self::pollControl();
		return self::$aborted;
	}

	/**
	 * ignore_user_abort() for this request.
	 * @method ignoreUserAbort
	 * @static
	 * @param {boolean|null} $enable
	 * @return {integer} the previous setting
	 */
	static function ignoreUserAbort($enable = null)
	{
		$was = self::$ignoreAbort;
		if ($enable !== null) self::$ignoreAbort = $enable ? 1 : 0;
		return $was;
	}

	/**
	 * Read whatever the server has sent about the running request, without
	 * waiting.
	 */
	protected static function pollControl()
	{
		$sock = self::$requestSocket;
		if (!$sock or !is_resource($sock)) return;
		for ($guard = 0; $guard < 8; ++$guard) {
			$r = array($sock);
			$w = $x = null;
			if (@stream_select($r, $w, $x, 0, 0) < 1) return;
			$hdr = self::readExact($sock, 4);
			if ($hdr === false) {
				// The server itself is gone.
				self::$aborted = true;
				return;
			}
			$len = unpack('N', $hdr)[1];
			$json = $len > 0 ? self::readExact($sock, $len) : '';
			if ($json === false) {
				self::$aborted = true;
				return;
			}
			$msg = json_decode((string) $json, true);
			if (is_array($msg) and ($msg['_control'] ?? '') === 'abort') {
				self::$aborted = true;
			}
		}
	}

	/** Status, headers and cookies of the running request, as set so far. */
	protected static function responseHead()
	{
		$status = 200;
		$headers = array();
		foreach (headers_list() as $h) {
			if (strpos($h, ':') !== false) {
				list($k, $v) = explode(':', $h, 2);
				// each Set-Cookie its own line (State::rawCookie), never over the one before
				if (strcasecmp(trim($k), 'Set-Cookie') === 0 and class_exists('Q_WebServer_State', false)) {
					if (!in_array(trim($v), \Q_WebServer_State::rawCookies(), true)) \Q_WebServer_State::rawCookie(trim($v), false);
					continue;
				}
				$headers[trim($k)] = trim($v);
			}
		}
		if (class_exists('Q_WebServer_State', false)) {
			foreach (\Q_WebServer_State::getHeaders() as $k => $v) $headers[$k] = $v;
			$stateCode = \Q_WebServer_State::getStatusCode();
			if ($stateCode and $stateCode !== 200) $status = $stateCode;
		}
		$code = http_response_code();
		if ($code and $code !== 200 and $status === 200) $status = $code;
		$cookies = array();
		if (class_exists('Q_WebServer_State', false)
		and method_exists('Q_WebServer_State', 'cookieHeaders')) {
			$cookies = (array) Q_WebServer_State::cookieHeaders();
		}
		return array('status' => $status, 'headers' => $headers, 'cookies' => $cookies);
	}

	/** The most one fwrite() is given; see Q_WebServer::WRITE_PIECE. */
	const WRITE_PIECE = 262144;

	/**
	 * Write one message, completely, on a blocking socket: a length, that much
	 * JSON, and then the body -- as the bytes it is, '_raw' of them. Nothing in
	 * it is escaped or encoded, so any bytes arrive as they were sent, and a
	 * body costs its own size and no more.
	 *
	 * @return {boolean} false when the other end is gone, or the message
	 *   cannot be written as JSON
	 */
	protected static function writeFrame($sock, $msg)
	{
		$body = (string) ($msg['body'] ?? '');
		if ($body !== '') {
			$msg['body'] = '';
			$msg['_raw'] = strlen($body);
		}
		$j = json_encode($msg);
		if ($j === false) return false;
		$packet = pack('N', strlen($j)) . $j;
		if (strlen($body) <= self::WRITE_PIECE) {
			return self::writeBytes($sock, $packet . $body);
		}
		return self::writeBytes($sock, $packet) and self::writeBytes($sock, $body);
	}

	/** Write all of $data on a blocking socket, a piece at a time. */
	protected static function writeBytes($sock, $data)
	{
		$length = strlen($data);
		$written = 0;
		while ($written < $length) {
			$n = @fwrite($sock, $length <= self::WRITE_PIECE ? substr($data, $written)
				: substr($data, $written, self::WRITE_PIECE));
			if ($n === false or $n === 0) return false;
			$written += $n;
		}
		return true;
	}

	/** Why the application asked for this worker to be replaced, or ''. */
	protected static $retireReason = '';

	/**
	 * What the client libraries say when a connection that was open is gone:
	 * the server ended it (restart, failover, an idle or overload limit, an
	 * administrator's kill) or the network dropped it. Matched without regard
	 * to case against the message of an uncaught exception and of every
	 * previous one. A connection that cannot be opened at all is not in the
	 * list: a fresh worker could not open it either.
	 */
	const CONNECTION_LOST = array(
		// MySQL, MariaDB (2006, 2013, 2055; mysqlnd's packet errors)
		'server has gone away', 'lost connection to mysql server', 'lost connection to server',
		'error while sending', 'error while reading', 'packets out of order',
		// PostgreSQL (libpq), including through a pooler
		'no connection to the server', 'server closed the connection unexpectedly',
		'terminating connection due to administrator command', 'connection to server was lost',
		'sqlstate[57p01]', 'sqlstate[57p02]', 'sqlstate[57p03]',
		// SQL's connection exception class (PDO)
		'sqlstate[08',
		// Oracle (end-of-file on channel, not connected, lost contact, idle time, session killed)
		'ora-03113', 'ora-03114', 'ora-03135', 'ora-02396', 'ora-00028', 'ora-01012',
		// Redis, Valkey
		'server went away', 'connection lost', 'read error on connection', 'socket error on read',
	);

	/**
	 * Whether a throwable says a connection the worker had open is gone, and
	 * which of its messages said so; '' when none did. CONNECTION_LOST plus
	 * the strings in Q.webserver.connectionLost.patterns. Off with
	 * Q.webserver.connectionLost.recycle false.
	 *
	 * @method connectionLost
	 * @static
	 * @param {Throwable} $e
	 * @return {string} the matching message, shortened, or ''
	 */
	static function connectionLost($e)
	{
		static $patterns = null;
		if ($patterns === null) {
			$patterns = array();
			if (Q_Config::get('Q', 'webserver', 'connectionLost', 'recycle', true) !== false) {
				$extra = Q_Config::get('Q', 'webserver', 'connectionLost', 'patterns', array());
				foreach (array_merge(self::CONNECTION_LOST, is_array($extra) ? $extra : array($extra)) as $p) {
					if (is_string($p) and trim($p) !== '') $patterns[] = strtolower(trim($p));
				}
			}
		}
		for ($depth = 0; $e instanceof \Throwable and $depth < 10; ++$depth, $e = $e->getPrevious()) {
			$message = strtolower((string) $e->getMessage());
			foreach ($patterns as $p) {
				if (strpos($message, $p) !== false) {
					return substr(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 0, 160);
				}
			}
		}
		return '';
	}

	/**
	 * Q.webserver.recycleAfterErrors (default 0, off; 5 is a good value): after this
	 * many server errors in a row -- 500, 502, 504 and the rest of the 5xx
	 * answers but 503, which an application sends on purpose (maintenance, a
	 * full queue) and which neither counts nor ends the run -- the worker
	 * answers the last one and is replaced.
	 *
	 * A worker keeps what its requests leave in the process: a connection to
	 * a database, a cache, a file. When one of those breaks in a way the
	 * application does not notice, every later request of that worker fails
	 * the same way, and nothing else replaces it -- its other requests went
	 * well before, and it is still alive. A fresh worker starts from the state
	 * the server had before any request, so it opens its own connections
	 * again. A page that fails by itself costs at most a new worker every few
	 * failures; any good answer starts the count again.
	 *
	 * Off by default: under many concurrent requests that all fail (a PHP file
	 * rewritten in place while it is being included answers 500 for a moment)
	 * the replacements came in bursts, and tests/unit-race-include-rewrite.php
	 * saw requests answered with nothing while they did. connectionLost() needs
	 * no setting and is on.
	 *
	 * @method recycleAfterErrors
	 * @static
	 * @return {integer}
	 */
	static function recycleAfterErrors()
	{
		static $limit = null;
		if ($limit === null) {
			$v = Q_Config::get('Q', 'webserver', 'recycleAfterErrors', 0);
			$limit = ($v === false or $v === null or $v === '') ? 0 : max(0, (int) $v);
		}
		return $limit;
	}

	/**
	 * The run of server errors after an answer with this status (pure).
	 *
	 * @method errorRun
	 * @static
	 * @param {integer} $run the run before it
	 * @param {integer} $status
	 * @return {integer}
	 */
	static function errorRun($run, $status)
	{
		$status = (int) $status;
		if ($status === 503) return $run;   // neither an error of the worker nor a sign it is well
		return ($status >= 500 and $status <= 599) ? $run + 1 : 0;
	}

	/**
	 * Ask for the worker serving this request to be replaced after it
	 * answers.
	 *
	 * For code that cannot run twice in one process: an application that
	 * declares constants from the request, or declares functions that depend
	 * on it, can be served correctly exactly once per worker. The request is
	 * answered normally; the parent then retires the worker before giving it
	 * another request, forks a fresh one, and logs the reason. Outside a
	 * pool worker -- a CLI script, the in-process server -- it does nothing.
	 *
	 *     if (class_exists('Q_WebServer_Pool', false)) {
	 *         Q_WebServer_Pool::retireAfterResponse('declares request constants');
	 *     }
	 *
	 * @method retireAfterResponse
	 * @static
	 * @param {string} $reason for the log
	 */
	static function retireAfterResponse($reason)
	{
		$reason = trim(preg_replace('/\s+/', ' ', (string) $reason));
		self::$retireReason = $reason !== '' ? substr($reason, 0, 200) : 'no reason given';
	}

	/**
	 * Heap growth since the last collection, in bytes, past which the
	 * between-request reset collects cycles.
	 */
	const GC_GROWTH = 1048576;

	/**
	 * Collect the cycles requests left behind when there is something to
	 * collect: the heap has grown by GC_GROWTH since the last collection, or
	 * the cycle collector's buffer is half way to the size at which PHP would
	 * collect on its own -- inside a request, which would then wait for it.
	 * The first reset of a worker always collects.
	 *
	 * Collecting after every request cost more than many requests do. The
	 * reset puts every static back (Q_WebServer_Snapshot::restoreStatics()),
	 * and each array it reads or writes there goes into the collector's
	 * buffer as a possible root: on an Exponential worker that had rendered
	 * one page, ~880 of the kernel's arrays, all of them alive, so the
	 * collection walked the kernel's static data after every request and
	 * found nothing -- 6-8 ms, where the request itself (a cached API answer)
	 * took 1 ms. The worker is not free until its reset is done, so the next
	 * request waited for that. The same arrays are put back every time and a
	 * value already in the buffer is not added twice, so they do not grow it;
	 * real garbage grows the heap, and is collected as it does
	 * (tests/unit-worker-memory-bounded.php).
	 *
	 * @method collectCycles
	 * @static
	 * @return {integer} how many values were freed; 0 when it did not collect
	 */
	/**
	 * Q.webserver.trimMemory (default false): gc_mem_caches() after each request of a persistent worker, so the
	 * memory manager returns the chunks it cached for the request to the system instead of keeping them for the
	 * next one. A quiet worker then holds what its warm state needs, not what its largest request needed.
	 *
	 * @method trimMemory
	 * @static
	 * @return {integer} bytes released (0 when off)
	 */
	static function trimMemory()
	{
		static $on = null;
		if ($on === null) {
			$on = (bool) Q_Config::get('Q', 'webserver', 'trimMemory', false) && function_exists('gc_mem_caches');
		}
		return $on ? gc_mem_caches() : 0;
	}

	/**
	 * Release what a request left behind (see the worker loop).
	 */
	static function collectCycles()
	{
		static $heapAfter = null;
		$heap = memory_get_usage();
		$status = function_exists('gc_status') ? gc_status() : array();
		$roots = (int) ($status['roots'] ?? 0);
		$threshold = (int) ($status['threshold'] ?? 10001);
		if ($heapAfter !== null and $heap - $heapAfter < self::GC_GROWTH
			and $roots < max(1, $threshold) / 2) {
			return 0;
		}
		$freed = gc_collect_cycles();
		$heapAfter = memory_get_usage();
		return $freed;
	}

	/**
	 * The heap size past which a worker is replaced, in bytes; 0 for never.
	 *
	 * Q.webserver.workerMemoryCeiling, in MB. Unset, it is 256 MB, or three
	 * quarters of memory_limit if that is lower -- below the point where PHP
	 * would end a request with a fatal error. It is an absolute figure on
	 * purpose: a server may run hundreds of workers, and a ceiling derived
	 * from a generous memory_limit alone (4.8 GB on one install) would let
	 * each of them grow to gigabytes before anything noticed. A worker
	 * serving a normal application sits far below 256 MB; one that reaches it
	 * is holding on to something, and is cheaper to replace than to trust.
	 *
	 * @method memoryCeiling
	 * @static
	 * @return {integer}
	 */
	static function memoryCeiling()
	{
		static $ceiling = null;
		if ($ceiling !== null) return $ceiling;
		$mb = Q_Config::get('Q', 'webserver', 'workerMemoryCeiling', null);
		if ($mb !== null and $mb !== '') {
			return $ceiling = max(0, (int) $mb) * 1048576;
		}
		$limit = trim((string) ini_get('memory_limit'));
		$bytes = (int) $limit;
		switch (strtolower(substr($limit, -1))) {
			case 'g': $bytes *= 1024;
			case 'm': $bytes *= 1024;
			case 'k': $bytes *= 1024;
		}
		$ceiling = 256 * 1048576;
		if ($bytes > 0) $ceiling = min($ceiling, (int) ($bytes * 0.75));
		return $ceiling;
	}

	// ── Parent-side dispatch ─────────────────────────────

	/**
	 * The URL path of a script, for SCRIPT_NAME and PHP_SELF.
	 *
	 * This used to be '/' . basename($scriptPath), which is right only for a
	 * script sitting in the document root. Anything in a subdirectory lost
	 * it: an application under /shop/ was told it lived at /, and every
	 * absolute URL it built from SCRIPT_NAME -- stylesheets, form actions,
	 * redirects -- pointed one or more directories too high. The page still
	 * rendered, which is what made it hard to see: it just arrived without
	 * its styling, and posting a form landed somewhere else.
	 *
	 * mod_php and fpm report the script's path below the document root, so
	 * that is what is built here.
	 *
	 * @method scriptName
	 * @static
	 * @protected
	 * @param {string} $scriptPath Absolute path of the script on disk
	 * @return {string}
	 */
	protected static function scriptName($scriptPath)
	{
		$root = rtrim(str_replace('\\', '/', (string) (Q_WebServer::$rootDir ?? '')), '/');
		$path = str_replace('\\', '/', (string) $scriptPath);
		if ($root !== '' and strpos($path, $root . '/') === 0) {
			return '/' . ltrim(substr($path, strlen($root)), '/');
		}
		// Outside the document root -- an alias or a rewrite target. The
		// basename is all that can honestly be said about it.
		return '/' . basename($path);
	}

	/**
	 * Send a request to an idle worker. Queues if all busy.
	 */
	function dispatch($client, $parsed, $scriptPath, $responder = null)
	{
		// A stream holds its worker for as long as it runs, so streams may
		// hold only so many: past the cap an event stream is told to come back
		// later, and the rest of the pool stays free for pages.
		if (self::isStreamRequest($parsed) and $this->streamCount() >= $this->streamCap()) {
			$this->refuseStream($client, $parsed, $responder);
			return;
		}
		$idle = $this->findIdle();
		if ($idle === null and $this->spareWorkers > 0
			and count($this->workers) < $this->targetSize) {
			// Dynamic pool: every worker busy and room to grow -- fork one
			// for this request rather than make it wait.
			$idle = $this->forkWorker();
		}
		if ($idle === null) {
			if ($this->maxQueue > 0 and count($this->pending) >= $this->maxQueue) {
				$this->prunePending();
				if (count($this->pending) >= $this->maxQueue) {
					$this->refuseQueueFull($client, $parsed, $responder);
					return;
				}
			}
			$this->pending[] = array($client, $parsed, $scriptPath, $responder);
			return;
		}
		$this->sendTo($idle, $client, $parsed, $scriptPath, $responder);
	}

	/**
	 * Whether the client of a queued HTTP/1.1 request is still there to be
	 * answered. A peer that closed reads as end-of-file; PHP's feof() asks
	 * the socket without waiting. A request that came over HTTP/2 (it has a
	 * responder) shares its connection and is always kept.
	 * @method clientWaiting
	 * @static
	 * @param {resource} $client
	 * @param {callable|null} $responder
	 * @return {boolean}
	 */
	static function clientWaiting($client, $responder = null)
	{
		if ($responder) return true;
		return is_resource($client) and !@feof($client);
	}

	/**
	 * The oldest queued request whose client is still waiting, taken off the
	 * queue; null when there is none. Those whose client has gone are dropped
	 * on the way.
	 *
	 * The queue used to be served in order whoever was left in it. A
	 * crawler that gives up on a slow page after a few seconds -- or a proxy
	 * in front that does -- left behind requests that each kept a worker busy
	 * for the full length of the page, for nobody, while the requests behind
	 * them waited and gave up in turn.
	 * @method takePending
	 * @return {array|null} [client, parsed, scriptPath, responder]
	 */
	protected function takePending()
	{
		while ($this->pending) {
			$next = array_shift($this->pending);
			if (self::clientWaiting($next[0], $next[3] ?? null)) return $next;
			$this->dropGone($next);
		}
		return null;
	}

	/**
	 * Drop every queued request whose client has gone.
	 * @method prunePending
	 * @return {integer} how many were dropped
	 */
	function prunePending()
	{
		if (!$this->pending) return 0;
		$kept = array();
		$dropped = 0;
		foreach ($this->pending as $entry) {
			if (self::clientWaiting($entry[0], $entry[3] ?? null)) {
				$kept[] = $entry;
			} else {
				$this->dropGone($entry);
				++$dropped;
			}
		}
		$this->pending = $kept;
		return $dropped;
	}

	/** Close a queued request whose client left, and log it (status 499). */
	protected function dropGone(array $entry)
	{
		$client = $entry[0];
		if (is_resource($client)) {
			if (method_exists('Q_WebServer', 'closeClient')) Q_WebServer::closeClient((int) $client);
			Q_WebServer_Outbox::close($client);
		}
		if (is_array($entry[1] ?? null) and method_exists('Q_WebServer', 'recordCompleted')) {
			try {
				Q_WebServer::recordCompleted($entry[1], 499, 0, 0, true);
			} catch (\Throwable $e) {}
		}
		++$this->droppedGone;
		$now = microtime(true);
		if ($now - $this->droppedReportedAt >= 10.0) {
			fwrite(STDERR, sprintf("  queue: %d queued request(s) dropped, their clients had gone\n",
				$this->droppedGone));
			$this->droppedGone = 0;
			$this->droppedReportedAt = $now;
		}
	}

	/**
	 * Answer a request the queue has no room for: 503, come back shortly.
	 * @method refuseQueueFull
	 */
	protected function refuseQueueFull($client, $parsed, $responder)
	{
		$headers = array('Retry-After' => '10');
		if ($responder) {
			call_user_func($responder, array('status' => 503,
				'headers' => $headers + array('Content-Type' => 'text/html; charset=utf-8'),
				'body' => Q_WebServer::renderErrorPage(503)));
		} elseif (is_resource($client)) {
			Q_WebServer::sendResponse($client, 503, Q_WebServer::renderErrorPage(503),
				'text/html; charset=utf-8', $headers + array('Connection' => 'close'), self::isHead($parsed));
			Q_WebServer::closeClient((int) $client);
			Q_WebServer_Outbox::close($client);
		}
		if (method_exists('Q_WebServer', 'recordCompleted')) {
			try { Q_WebServer::recordCompleted($parsed, 503, 0, 0, true); } catch (\Throwable $e) {}
		}
		++$this->refusedFull;
		$now = microtime(true);
		if ($now - $this->refusedReportedAt >= 10.0) {
			fwrite(STDERR, sprintf("  queue: full (%d waiting, Q.webserver.maxQueue); %d request(s) answered 503\n",
				count($this->pending), $this->refusedFull));
			$this->refusedFull = 0;
			$this->refusedReportedAt = $now;
		}
	}

	protected function sendTo($index, $client, $parsed, $scriptPath, $responder = null)
	{
		$this->workers[$index]['busy'] = true;
		$this->workerClients[$index] = $client;
		// Where the answer goes. Normally it is written to the client socket
		// as an HTTP/1.1 response; an HTTP/2 connection multiplexes many
		// requests over one socket and has to put the answer on the stream it
		// came from, so it supplies a callback and takes the response array
		// instead.
		$this->workerResponders[$index] = $responder;
		// Kept so a request can be sent again if its worker dies first.
		$this->workerScripts[$index] = $scriptPath;
		$this->workerBuffers[$index] = '';
		$this->workerFrames[$index] = null;
		// With the method, which the response writer needs: a HEAD answered by a
		// worker was sent its body, because the writer was never told it was HEAD.
		$this->workerRequestHeaders[$index] = $parsed['headers'] + array('_method' => $parsed['method']);
		// The reverse proxy cache needs the whole parsed request, not just
		// the headers: it keys on host, path and query, and checks the
		// method and the bypass cookies.
		$this->workerRequests[$index] = $parsed;
		// When the response goes out we need this to report how long it took.
		$this->workerStarted[$index] = microtime(true);
		// In octane mode, the watcher was cancelled after the previous
		// response to prevent stream_select from firing endlessly on the
		// idle socket. Create a fresh one-shot watcher for this dispatch.
		if (!isset($this->watchers[$index])) {
			$pool = $this;
			$this->watchers[$index] = Q_Evented::onReadable(
				$this->workers[$index]['socket'],
				function ($s) use ($pool, $index) {
					$pool->onWorkerData($index, $s);
				}
			);
		} else {
			Q_Evented::enable($this->watchers[$index]);
		}

		$payload = array(
			'method'         => $parsed['method'],
			'uri'            => $parsed['uri'],
			'path'           => $parsed['path'],
			'query'          => $parsed['query'],
			'headers'        => $parsed['headers'],
			'rawHeaders'     => $parsed['rawHeaders'] ?? array(),
			// The body follows the message as the bytes it is ('_raw' says how many).
			'body'           => '',
			'_raw'           => strlen((string) ($parsed['body'] ?? '')),
			// A large one stays in the file it arrived in, and the worker is
			// told which.
			'_file'          => (($parsed['_body'] ?? null) instanceof Q_WebServer_Body)
				? $parsed['_body']->path($this->workerUid()) : null,
			'scriptFilename' => $scriptPath,
			'scriptName'     => self::scriptName($scriptPath),
			// A page of handlers/ instead of a script: what runHandlers() takes.
			'page'           => $parsed['_page'] ?? null,
			// script.php/extra/path: the part after the script, which
			// splitPathInfo() found. It was never passed on, so a pooled script
			// saw no PATH_INFO and PHP_SELF without it, and every framework URL
			// of that shape (action.php/Module/action) dispatched as the bare script.
			'pathInfo'       => isset($parsed['_pathInfo']) ? (string) $parsed['_pathInfo'] : '',
			'documentRoot'   => rtrim(Q_WebServer::$rootDir ?? '', '/\\'),
			// The port this request arrived on. It was read from the parent's
			// own $_SERVER, which a command-line process does not fill in, so
			// every pooled request was told SERVER_PORT=8080 whatever the
			// server listened on. An application that builds an absolute URL
			// from it -- when the Host header carries no port, as it does not
			// behind a proxy on 80 or 443 -- sent visitors to :8080.
			'serverPort'     => self::serverPortOf($client),
			// Who is asking. The parent has already worked it out -- the
			// connection's address, or a forwarded one from a trusted proxy --
			// and this sent 127.0.0.1 instead, so every application behind
			// the pool saw every visitor as the server itself: its address
			// checks, its logs and anything it limited by address.
			'remoteAddr'     => (string) ($parsed['_remoteAddr']
				?? $parsed['clientIp'] ?? self::peerAddressOf($client, false)),
			'remotePort'     => (int) ($parsed['_remotePort']
				?? self::peerAddressOf($client, true)),
			// Whether this connection is TLS. The worker already looks for
			// this and reports HTTPS and REQUEST_SCHEME from it, but nothing
			// ever sent it -- so every request looked like plain HTTP no
			// matter which listener it arrived on.
			//
			// An application building an absolute URL asks exactly those two
			// variables. Getting them wrong sends a browser that is on
			// https:// a redirect to http:// on the same port, and that port
			// speaks TLS, so the browser opens a plain connection into a TLS
			// listener and the only possible outcome is a reset. It presents
			// as "Secure Connection Failed" with nothing wrong in any log,
			// and it breaks every redirect: after a login, after a publish.
			'https'          => self::isTlsClient($client),
			// Whether a trusted proxy says the visitor's connection was TLS.
			// Worked out here, where the connection's own address is known;
			// the worker sees only the visitor's, so it cannot tell a proxy's
			// X-Forwarded-Proto from one any client sent.
			'forwardedHttps' => Q_WebServer_Proxy::isHttps(
				$parsed + array('_directIp' => self::peerAddressOf($client, false)), false)
		);
		$msg = json_encode($payload);
		// The body is not part of the JSON. It used to be: text grew by its
		// escapes -- a control character takes six bytes -- and binary data
		// went as base64 through a second encoding, so handing over one large
		// upload took many times its size in memory, here and in the worker.
		if ($msg === false) {
			// Something other than the body cannot be encoded. Fail this one
			// request rather than sending a frame the worker cannot read.
			$msg = json_encode(array(
				'method' => 'GET', 'uri' => '/', 'path' => '/', 'query' => '',
				'headers' => array(), 'rawHeaders' => array(), 'body' => '',
				'scriptFilename' => '', 'scriptName' => '',
				'requestUndecodable' => true
			));
			$payload['_raw'] = 0;
			$payload['_file'] = null;
		}

		// The request is length-prefixed and the parent's end of the socket is
		// non-blocking, so fwrite() may place only part of it. Testing for
		// false or zero caught a worker that had died but counted a short
		// write as a success: the worker then read the length we declared,
		// consumed fewer bytes than that, and every request it was sent
		// afterwards began mid-message. writeFully() completes the record or
		// reports that it could not, and does not block the parent -- which is
		// dispatching for every other worker and client at the same time.
		if (strlen($msg) + $payload['_raw'] > self::maxRequestFrame()) {
			// More than a worker will read. Sent anyway, the worker would
			// stop reading and exit without a word, and the visitor would get
			// a 502 for a request that is simply too large. The server's own
			// size checks normally refuse such a body long before this; this
			// is what is left when they could not (no post_max_size at all).
			$this->workers[$index]['busy'] = false;
			$this->workers[$index]['idleSince'] = microtime(true);
			unset($this->workerClients[$index], $this->workerResponders[$index],
				$this->workerScripts[$index], $this->workerBuffers[$index],
				$this->workerRequestHeaders[$index], $this->workerRequests[$index],
				$this->workerStarted[$index]);
			if ($responder) {
				call_user_func($responder, array('status' => 413,
					'headers' => array('Content-Type' => 'text/plain; charset=utf-8'),
					'body' => 'Payload Too Large'));
			} elseif (is_resource($client)) {
				Q_WebServer::refuseBody($client, (int) $client);
			}
			if (($next = $this->takePending()) !== null) {
				$this->sendTo($index, $next[0], $next[1], $next[2], $next[3] ?? null);
			}
			return;
		}
		$packet = pack('N', strlen($msg)) . $msg;
		$bytes = $payload['_raw'] ? (string) $parsed['body'] : '';
		if ($bytes !== '' and strlen($bytes) <= self::WRITE_PIECE) {
			$packet .= $bytes;   // one write for both
			$bytes = '';
		}
		// The deadline grows with the frame: two seconds was the whole
		// allowance for any request, and a large upload handed to a worker
		// that was reading it the whole time could run past it -- counted as a
		// dead worker, recycled mid-read, and retried or answered 502.
		if (!Q_WebServer::writeFully($this->workers[$index]['socket'], $packet,
			2.0 + strlen($packet) / 10485760)
			or ($bytes !== '' and !Q_WebServer::writeFully($this->workers[$index]['socket'], $bytes,
				2.0 + strlen($bytes) / 10485760))) {
			// Worker died before receiving the request — recycle and re-queue.
			// Safe for any method: the worker never had it. The responder goes
			// back on the queue too: without it a request that arrived over
			// HTTP/2 would be answered as HTTP/1.1, written straight into an
			// open h2 connection, which corrupts it. At the front, so it is
			// not overtaken by requests that arrived after it; and a bounded
			// number of times, so a pool that can only produce dead workers
			// answers 502 rather than spinning.
			$parsed['poolRequeues'] = ($parsed['poolRequeues'] ?? 0) + 1;
			// Not the worker's client any more either way: recycle() must
			// neither answer nor close it.
			unset($this->workerClients[$index], $this->workerResponders[$index]);
			if ($parsed['poolRequeues'] <= self::MAX_REQUEUES) {
				array_unshift($this->pending, array($client, $parsed, $scriptPath, $responder));
			} elseif ($responder) {
				call_user_func($responder, array('status' => 502,
					'headers' => array('Content-Type' => 'text/html; charset=utf-8'),
					'body' => Q_WebServer::renderErrorPage(502)));
			} elseif (is_resource($client)) {
				Q_WebServer::sendResponse($client, 502, Q_WebServer::renderErrorPage(502), 'text/html; charset=utf-8',
					array(), self::isHead($parsed));
				Q_WebServer_Outbox::close($client);
			}
			$this->recycle($index, true);
		}
	}

	/**
	 * Take the next whole message out of what a worker has sent, with its
	 * body (writeFrame()).
	 *
	 * @method nextMessage
	 * @param {integer} $index
	 * @return {array|false|null} null when it is not all here yet, false for
	 *   one that cannot be read
	 */
	protected function nextMessage($index)
	{
		$have = strlen($this->workerBuffers[$index] ?? '');
		// What is known of the message at the front, so that a large one is
		// not looked at again for every piece of it that arrives.
		$at = $this->workerFrames[$index] ?? null;
		if ($at === null) {
			if ($have < 4) return null;
			$len = unpack('N', substr($this->workerBuffers[$index], 0, 4))[1];
			$at = array('head' => 4 + $len, 'raw' => null, 'msg' => null);
		}
		if ($at['raw'] === null and $have >= $at['head']) {
			$msg = json_decode(substr($this->workerBuffers[$index], 4, $at['head'] - 4), true);
			$at['msg'] = is_array($msg) ? $msg : false;
			$at['raw'] = is_array($msg) ? max(0, (int) ($msg['_raw'] ?? 0)) : 0;
		}
		if ($at['raw'] === null or $have < $at['head'] + $at['raw']) {
			$this->workerFrames[$index] = $at;
			return null;
		}
		$this->workerFrames[$index] = null;
		$msg = $at['msg'];
		if ($at['raw'] > 0) $msg['body'] = substr($this->workerBuffers[$index], $at['head'], $at['raw']);
		$this->workerBuffers[$index] = (string) substr($this->workerBuffers[$index], $at['head'] + $at['raw']);
		if ($msg !== false) unset($msg['_raw']);
		return $msg;
	}

	/** Up to this size a large answer that compresses is read into memory for that. */
	const COMPRESS_WHOLE = 16777216;

	/** Whether the answer to this worker's request is text its client takes compressed. */
	protected function wouldCompress($index, $resp)
	{
		$accept = (string) ($this->workerRequests[$index]['headers']['accept-encoding'] ?? '');
		if (!preg_match('/\b(gzip|br)\b/i', $accept)) return false;
		$type = '';
		foreach ((array) ($resp['headers'] ?? array()) as $k => $v) {
			if (strcasecmp((string) $k, 'Content-Encoding') === 0) return false;
			if (strcasecmp((string) $k, 'Content-Type') === 0) $type = (string) $v;
		}
		if (!class_exists('Q_WebServer_Http2_Connection')) return false;
		return Q_WebServer_Http2_Connection::compressible($type === '' ? 'text/html' : $type, 1024);
	}

	/** What nextMessage() knows of the message at the front, by worker. */
	protected $workerFrames = array();

	/**
	 * Called when data or EOF arrives from a worker.
	 */
	function onWorkerData($index, $sock)
	{
		$chunk = @fread($sock, 65536);

		if ($chunk === false || $chunk === '') {
			// Empty read. In octane mode, the worker stays alive between
			// requests: an empty read means the socket has no new data,
			// NOT that the worker exited. Only recycle if the worker process
			// is actually gone.
			//
			// "Gone" is the socket at EOF -- the worker's end is closed, which
			// only happens when it exits -- or the process already reaped.
			// posix_kill($pid, 0) alone said a dead worker was alive: it
			// succeeds on a zombie, so the parent returned, the watcher kept
			// firing on the dead socket, and the client waited for an answer
			// that could never come.
			if ($this->octane and !feof($sock)) {
				$exited = $this->workerGone($this->workers[$index] ?? array());
				if (!$exited) return; // no data yet; the worker is alive
			}
			$this->recycle($index, true);
			return;
		}

		// Appended in place. Built anew from the old buffer and the piece, a
		// large answer was copied once for every 64 KB of it that came in.
		if (!isset($this->workerBuffers[$index])) $this->workerBuffers[$index] = '';
		$this->workerBuffers[$index] .= $chunk;
		unset($chunk);

		// A streaming response sends several messages -- its head, its
		// pieces, then the usual last one -- and one read may carry several.
		while (true) {
			$response = $this->nextMessage($index);
			if ($response === null) return;   // not all of it here yet
			// The worker saying it is free again (writeReady()): for the pool,
			// never an answer. It may arrive alone or just ahead of an answer.
			if (is_array($response) and isset($response['_ready']) and count($response) === 1) {
				$this->workerReady($index);
				continue;
			}
			$kind = is_array($response) ? (string) ($response['_stream'] ?? '') : '';
			if ($kind !== 'head' and $kind !== 'data') break;   // the last message
			if ($kind === 'head') {
				$this->streamStart($index, $response);
			} else {
				$this->streamChunk($index, (string) ($response['body'] ?? ''));
			}
		}
		$streamEnd = isset($this->workerStreams[$index]);
		if (is_array($response)) unset($response['_stream']);

		// Check for cache messages piggybacked on the response
		if ($response && !empty($response['_cacheMessages'])) {
			foreach ($response['_cacheMessages'] as $msg) {
				Q_WebServer_Cache_Components::processChildMessage($msg);
			}
			unset($response['_cacheMessages']);
		}

		// The worker's heap peak is for the dashboard, not the client.
		$mem = 0;
		if ($response and isset($response['_mem'])) {
			$mem = max(0, (int) $response['_mem']);
			unset($response['_mem']);
		}

		// How long the worker's resets take: it is not free for about that
		// long after this answer (findIdle()). For the pool, not the client.
		$reset = 0.0;
		if ($response and isset($response['_reset'])) {
			$reset = max(0.0, min(1000.0, (float) $response['_reset']));
			unset($response['_reset']);
		}

		// A worker's request to be replaced is for the pool, not the client.
		$recycleReason = '';
		if ($response and isset($response['_recycle'])) {
			$recycleReason = (string) $response['_recycle'];
			unset($response['_recycle']);
		}

		$client = $this->workerClients[$index] ?? null;
		$reqHeaders = $this->workerRequestHeaders[$index] ?? [];
		if ($streamEnd) {
			// A stream: what is left of the body, then its end. Its head went
			// out long ago, so nothing else in this message applies.
			$this->streamFinish($index, is_array($response) ? $response : array(), $mem);
			unset($this->workerClients[$index]);
			$this->workerResponders[$index] = null;
		} elseif ($response && $client && is_resource($client)) {
			$reqHeaders['_keepAlive'] = false;
			$this->workerRequestHeaders[$index] = $reqHeaders;
			$this->sendHttp($client, $response, $index, $mem);
			Q_WebServer::closeClient((int) $client);
			// Answered, so the client is no longer this worker's. recycle()
			// closes whatever is still listed here, and in fork-per-request
			// mode every worker is recycled right after this -- for a request
			// that came over HTTP/2 that was the connection itself, with
			// every other stream on it: fclose() sent close_notify, and a
			// signed-in page lost the stylesheets, header images and scripts
			// still in flight on that connection.
			unset($this->workerClients[$index]);
		}

		// In octane mode the worker is still alive — mark it idle so it
		// can receive the next request. In classic mode, recycle it (the
		// child exited after one request).
		if ($this->octane) {
			$this->workers[$index]['busy'] = false;
			$this->workers[$index]['idleSince'] = microtime(true);
			$this->workers[$index]['readyAt'] = $this->workers[$index]['idleSince'] + $reset / 1000;
			// Answered, but not free until it says so (writeReady()): what
			// the request does after its answer runs now, for however long.
			$this->workers[$index]['awaitReady'] = true;
			$this->workers[$index]['requests'] = ($this->workers[$index]['requests'] ?? 0) + 1;
			// Not emptied: a worker with a short reset says it is free right
			// behind its answer, often in the same read (see below).
			unset($this->workerClients[$index]);

			// The request is over; its body goes, and with it its share of
			// what all bodies may take (Q_WebServer_Body).
			unset($this->workerRequests[$index]['body'], $this->workerRequests[$index]['_body']);

			// Recycle if marked for graceful recycling, or hit maxRequests
			// A worker that reported a failed health check is replaced now,
			// before it is given another request, and the reason is logged.
			if ($recycleReason !== '') {
				$this->workers[$index]['recycleAfter'] = true;
				fwrite(STDERR, sprintf("  worker %d replaced after %d requests: %s\n",
					(int) ($this->workers[$index]['pid'] ?? 0),
					(int) ($this->workers[$index]['requests'] ?? 0),
					$recycleReason));
			}
			// Above the pool's size -- it was made smaller while this worker
			// was busy -- a worker that falls idle leaves rather than waits.
			if (count($this->workers) > $this->targetSize and empty($this->pending)
				and empty($this->workers[$index]['recycleAfter'])) {
				$this->retire($index);
				return;
			}

			$shouldRecycle = !empty($this->workers[$index]['recycleAfter'])
				|| ($this->maxRequests > 0 && $this->workers[$index]['requests'] >= $this->maxRequests);

			if ($shouldRecycle) {
				$this->recycle($index, false);
				return;
			}

			// The watcher stays until the worker says it is free (workerReady()
			// cancels it), and what is queued waits for that too.
			//
			// Both used to happen here, at the answer. The worker was then
			// handed the next queued request at once, and every request after
			// it chose this worker as soon as its usual reset time had passed
			// -- while it was still running what its request does after the
			// answer (shutdown callbacks: a session write, mail, work started
			// for later). Those requests sat unread in its socket for as long
			// as that took, seconds, with other workers idle or the pool free
			// to grow. PHP-FPM only gives a process a new request once it has
			// finished, so the same page did not wait there.
			//
			// A short reset's word arrives with the answer, in the same read.
			$msg = $this->nextMessage($index);
			if (is_array($msg) and isset($msg['_ready'])) $this->workerReady($index);
		} else {
			$this->recycle($index, false);
		}
	}

	/**
	 * A worker said it is free (writeReady()): its reset is done, including
	 * whatever its request does after the answer. Stop watching its socket --
	 * an idle socket is not watched, see sweepDeadIdle() -- and give it the
	 * oldest queued request.
	 *
	 * Ignored while the worker is busy: the server may already have handed it
	 * a request during its reset (findIdle()), and the word that the reset is
	 * over comes after that request was sent.
	 *
	 * @method workerReady
	 * @param {integer} $index
	 */
	protected function workerReady($index)
	{
		if (!isset($this->workers[$index]) or !empty($this->workers[$index]['busy'])) return;
		$this->workers[$index]['awaitReady'] = false;
		$this->workers[$index]['readyAt'] = microtime(true);
		if (isset($this->watchers[$index])) {
			Q_Evented::cancel($this->watchers[$index]);
			unset($this->watchers[$index]);
		}
		if (($next = $this->takePending()) !== null) {
			$this->dispatch($next[0], $next[1], $next[2], $next[3] ?? null);
		}
	}

	/**
	 * Clean up a finished worker: close socket, reap pid,
	 * fork replacement, process pending queue.
	 */
	protected function recycle($index, $isEof)
	{
		if (isset($this->watchers[$index])) {
			Q_Evented::cancel($this->watchers[$index]);
			unset($this->watchers[$index]);
		}

		// A worker that died may leave the file of a large answer it was at.
		if ($isEof and isset($this->workerRequests[$index]) and !empty($this->workers[$index]['pid'])
			and (isset($this->workerClients[$index]) or !empty($this->workerResponders[$index]))) {
			Q_WebServer_AnswerFile::sweep((int) $this->workers[$index]['pid']);
		}

		// EOF with no response. The worker died holding this request without
		// writing a byte of the answer.
		if ($isEof && isset($this->workerStreams[$index])) {
			// A stream whose worker died part-way. Its head and some of its
			// body are with the client, so there is no 502 to give and nothing
			// that may be run again: the stream is cut short, which a client
			// can tell from a clean end (HTTP/2 RST_STREAM; HTTP/1.1 closes
			// without the last chunk).
			fwrite(STDERR, sprintf("  worker %d died during a stream on %s %s; stream cut short\n",
				(int) ($this->workers[$index]['pid'] ?? 0),
				$this->workerRequests[$index]['method'] ?? '?', $this->workerRequests[$index]['uri'] ?? '?'));
			$this->streamCut($index);
			unset($this->workerClients[$index]);
			$this->workerResponders[$index] = null;
		} elseif ($isEof && isset($this->workerClients[$index])
			&& empty($this->workerBuffers[$index])
		) {
			$c = $this->workerClients[$index];
			$parsed = $this->workerRequests[$index] ?? null;
			$responder = $this->workerResponders[$index] ?? null;
			$elapsed = microtime(true) - ($this->workerStarted[$index] ?? microtime(true));
			if ($parsed !== null and self::mayRetry($parsed, $elapsed)) {
				// A request that changes nothing can be run again, and the
				// visitor never learns a worker was lost: the usual cause is a
				// worker that was killed, ran out of memory or died idle a
				// moment before this request reached it. Once only, so a
				// request that itself kills its worker cannot take the pool
				// down with it.
				$parsed['poolRetries'] = ($parsed['poolRetries'] ?? 0) + 1;
				fwrite(STDERR, sprintf("  worker %d died before answering %s %s; retried on another worker\n",
					(int) ($this->workers[$index]['pid'] ?? 0), $parsed['method'] ?? '?', $parsed['uri'] ?? '?'));
				array_unshift($this->pending, array($c, $parsed,
					$this->workerScripts[$index] ?? '', $responder));
			} else {
				if ($parsed !== null) {
					fwrite(STDERR, sprintf("  worker %d died before answering %s %s after %.1fs; not run again (%s)\n",
						(int) ($this->workers[$index]['pid'] ?? 0), $parsed['method'] ?? '?', $parsed['uri'] ?? '?',
						$elapsed, self::isStreamRequest($parsed) ? 'an event stream'
							: (in_array(strtoupper((string) ($parsed['method'] ?? '')), array('GET', 'HEAD', 'OPTIONS'), true)
								? ((int) ($parsed['poolRetries'] ?? 0) > 0 ? 'already retried' : 'it ran too long')
								: 'not idempotent')));
				}
				if ($responder) {
					// HTTP/2: the answer belongs on its stream, never as HTTP/1.1
					// bytes written into the shared connection.
					call_user_func($responder, array('status' => 502,
						'headers' => array('Content-Type' => 'text/html; charset=utf-8'),
						'body' => Q_WebServer::renderErrorPage(502)));
				} elseif (is_resource($c)) {
					Q_WebServer::sendResponse($c, 502, Q_WebServer::renderErrorPage(502), 'text/html; charset=utf-8',
						array(), self::isHead($parsed));
					Q_WebServer_Outbox::close($c);
				}
			}
		} elseif (isset($this->workerClients[$index])) {
			$c = $this->workerClients[$index];
			$responder = $this->workerResponders[$index] ?? null;
			if ($responder) {
				// HTTP/2, and the worker died part-way through its answer.
				// The stream gets the 502; the connection it shares with the
				// rest of the page is not this request's to close.
				call_user_func($responder, array('status' => 502,
					'headers' => array('Content-Type' => 'text/plain; charset=utf-8'),
					'body' => 'Worker died'));
			} elseif (is_resource($c)) {
				// Nothing of the answer has gone out yet, so there is a 502 to
				// give; closed without a word, the visitor saw a broken page.
				Q_WebServer::sendResponse($c, 502, Q_WebServer::renderErrorPage(502), 'text/html; charset=utf-8',
					array(), self::isHead($this->workerRequests[$index] ?? array()));
				Q_WebServer_Outbox::close($c);
			}
		}

		if (isset($this->workers[$index])) {
			$sock = $this->workers[$index]['socket'];
			if (is_resource($sock)) @fclose($sock);
			$this->reapWorker($this->workers[$index]);
		}
		$this->forgetWorker($index);

		// Replace it. A dynamic pool replaces only what keeps it at its spare
		// count or serves a request that is waiting; above that, demand forks
		// workers as it needs them.
		if ($this->spareWorkers > 0 and empty($this->pending)
			and count($this->workers) >= $this->spareWorkers) {
			return;
		}
		// Nor above the pool's size, which resize() may have lowered.
		if (empty($this->pending) and count($this->workers) >= $this->targetSize) {
			return;
		}
		$newIdx = $this->forkWorker();

		// Drain pending queue. A pool whose new workers have to boot first
		// (portable) has no index to give yet; it drains the queue itself
		// once the replacement has connected.
		if ($newIdx !== null and ($next = $this->takePending()) !== null) {
			$this->sendTo($newIdx, $next[0], $next[1], $next[2], $next[3] ?? null);
		}
	}

	/**
	 * We need the original request headers for compression
	 * negotiation. Store them alongside the client.
	 * @property $workerRequestHeaders
	 */
	protected $workerRequestHeaders = array();

	/**
	 * Where each worker's answer should go: a callback that takes the response
	 * array, or null to write it to the client socket as HTTP/1.1.
	 *
	 * One socket carries one HTTP/1.1 request, so writing the response to it
	 * is unambiguous. An HTTP/2 connection multiplexes many requests over one
	 * socket, so the answer has to be put on the stream it belongs to, and
	 * only the connection knows which that is.
	 * @property $workerResponders
	 */
	protected $workerResponders = array();

	/**
	 * The parsed request each worker is serving, kept so the response can
	 * be offered to the reverse proxy cache once the worker is done.
	 * @property $workerRequests
	 */
	protected $workerRequests = array();

	/**
	 * When each worker was handed its request, for the response time the
	 * access log and the dashboard report.
	 * @property $workerStarted
	 */
	protected $workerStarted = array();

	protected function sendHttp($client, $resp, $index, $mem = 0)
	{
		// Component cache headers: register the page's tree and dependencies,
		// act on invalidations, and strip them -- they are for this server,
		// not the client. Only the in-process path did this, so under a pool
		// the headers went out to the browser and nothing was ever registered.
		if (isset($this->workerRequests[$index])
			and class_exists('Q_WebServer_Cache_Components', false)
			and Q_WebServer_Cache_Components::enabled()
			and isset($resp['headers']) and is_array($resp['headers'])) {
			Q_WebServer_Cache_Components::processResponseHeaders(
				Q_WebServer_Cache_Components::pageKey($this->workerRequests[$index]),
				$resp['headers']);
		}

		// A large answer: the worker's file, sent from there.
		$size = strlen($resp['body'] ?? '');
		if (isset($resp['_answer'])) {
			list($name, $size) = array_pad((array) $resp['_answer'], 2, 0);
			$source = Q_WebServer_AnswerFile::take($name, (int) $size, $this->workerUid());
			unset($resp['_answer']);
			if ($source and in_array((int) ($resp['status'] ?? 200), array(204, 304), true)) {
				fclose($source);   // these have no body
				$size = 0;
			} elseif ($source and $size <= self::COMPRESS_WHOLE and $this->wouldCompress($index, $resp)) {
				// Text: sent compressed, and kept in the cache if it may be.
				$resp['body'] = (string) stream_get_contents($source);
				fclose($source);
			} elseif ($source) {
				$resp['_source'] = $source;
				$resp['_length'] = (int) $size;
				unset($source);
			} else {
				$resp = array('status' => 500, 'body' => Q_WebServer::renderErrorPage(500), 'cookies' => array(),
					'headers' => array('Content-Type' => 'text/html; charset=utf-8'));
				$size = strlen($resp['body']);
				Q_WebServer_Log::error('the file with a worker\'s answer cannot be used');
			}
		}

		$responder = $this->workerResponders[$index] ?? null;
		if ($responder) {
			$this->workerResponders[$index] = null;
			call_user_func($responder, $resp);
		} else {
			$reqHeaders = $this->workerRequestHeaders[$index] ?? array();
			Q_WebServer_Headers::processResponse($client, $resp, $reqHeaders);
		}

		// Recorded either way. How the response reached the client does not
		// change what the log and the dashboard should say about it.
		//
		// The parent skipped recording this one -- dispatch() marked it as
		// handed on, because back then neither the status nor the size existed.
		if (isset($this->workerRequests[$index])) {
			$started = $this->workerStarted[$index] ?? microtime(true);
			Q_WebServer::recordCompleted(
				$this->workerRequests[$index],
				$resp['status'] ?? 200,
				$size,
				(microtime(true) - $started) * 1000,
				true, $mem
			);
		}
		// Offer the response to the cache. Every other dispatch path does
		// this; the pooled path did not, so Q_WebServer_Cache::get() in
		// route() could only ever miss -- nothing was ever stored.
		if (isset($this->workerRequests[$index]) and !isset($resp['_source']) and empty($this->workerRequests[$index]['_noStore'])) {
			Q_WebServer_Cache::put($this->workerRequests[$index], $resp);
		}
	}

	// ── Streaming responses, server side ─────────────────────────────

	/**
	 * Streams in progress, by worker index: when the head went out, how many
	 * body bytes followed, the status, how the client is reached and whether
	 * it has gone. See onCaptureFlush() for the worker's side.
	 * @property $workerStreams
	 */
	protected $workerStreams = array();

	/** Q.webserver.streamTimeout: seconds a stream may run (0 = no limit). */
	public $streamTimeout = 300;

	/** Q.webserver.streamShare: the share of Workers streams may hold. */
	public $streamShare = 0.25;

	/** Q.webserver.maxStreams: an absolute cap instead of the share (0 = use the share). */
	public $maxStreams = 0;

	/**
	 * How many workers event streams may hold at once.
	 *
	 * A stream holds a worker for its whole life. Without a cap a burst of
	 * them -- every editor's browser tab, say -- takes the whole pool and the
	 * site stops answering pages. The rest is kept for everything else.
	 *
	 * @method streamCap
	 * @return {integer}
	 */
	function streamCap()
	{
		if ($this->maxStreams > 0) return $this->maxStreams;
		if ($this->streamShare <= 0) return 0;
		return max(1, (int) floor($this->targetSize * $this->streamShare));
	}

	/**
	 * Workers holding a stream now, or a request for one that has not
	 * started answering yet.
	 *
	 * @method streamCount
	 * @return {integer}
	 */
	function streamCount()
	{
		$n = 0;
		foreach ($this->workers as $index => $w) {
			if (empty($w['busy']) or !empty($w['dying'])) continue;
			if (isset($this->workerStreams[$index])
				or self::isStreamRequest($this->workerRequests[$index] ?? array())) ++$n;
		}
		return $n;
	}

	/**
	 * Answer an event stream that is over the cap: 503 with Retry-After, which
	 * an EventSource reports as an error and a client can fall back from.
	 */
	protected function refuseStream($client, $parsed, $responder)
	{
		$cap = $this->streamCap();
		fwrite(STDERR, sprintf("  stream refused on %s %s: %d of %d stream workers busy (streamShare/maxStreams)\n",
			$parsed['method'] ?? '?', $parsed['uri'] ?? '?', $this->streamCount(), $cap));
		$body = "Too many streams are open; try again shortly.\n";
		$headers = array('Content-Type' => 'text/plain; charset=utf-8',
			'Retry-After' => '5', 'Cache-Control' => 'no-store');
		if ($responder) {
			call_user_func($responder, array('status' => 503, 'headers' => $headers, 'body' => $body));
			// HTTP/2 leaves recording to whoever answers; HTTP/1.1 records
			// what sendResponse() sent on its own.
			Q_WebServer::recordCompleted($parsed, 503, strlen($body), 0.0, true);
		} elseif (is_resource($client)) {
			Q_WebServer::sendResponse($client, 503, $body, $headers['Content-Type'],
				array('Retry-After' => '5', 'Cache-Control' => 'no-store', 'Connection' => 'close'),
				self::isHead($parsed));
			Q_WebServer_Outbox::close($client);
		}
	}

	/**
	 * A worker sent the head of a streaming response: send it to the client.
	 *
	 * @method streamStart
	 * @param {integer} $index
	 * @param {array} $head status, headers, cookies
	 */
	protected function streamStart($index, $head)
	{
		$client = $this->workerClients[$index] ?? null;
		$responder = $this->workerResponders[$index] ?? null;
		$parsed = $this->workerRequests[$index] ?? array();
		$status = (int) ($head['status'] ?? 200);
		$isHead = strtoupper((string) ($parsed['method'] ?? '')) === 'HEAD';
		$this->workerStreams[$index] = array(
			'since' => microtime(true), 'bytes' => 0, 'status' => $status,
			'client' => $client, 'h2' => (bool) $responder, 'aborted' => false,
			'chunked' => false, 'head' => $isHead, 'watcher' => null, 'recorded' => false,
		);
		if ($client === null and !$responder) {
			// The client went before the answer began (a timeout, a refusal).
			$this->abortStream($index, 'client gone before the stream began');
			return;
		}

		$headers = is_array($head['headers'] ?? null) ? $head['headers'] : array();
		// What a stream must not carry: a length (there is none), framing or
		// connection fields of its own. Content-Encoding is left alone -- a
		// script that compresses its own pieces knows what it does; this
		// server never compresses a stream, since a compressor holds output
		// back until it has enough to work with.
		foreach (array_keys($headers) as $k) {
			if (in_array(strtolower($k), array('content-length', 'transfer-encoding',
				'connection', 'keep-alive'), true)) unset($headers[$k]);
		}
		if (!Q_WebServer_Headers::hasHeader($headers, 'Cache-Control')) {
			$headers['Cache-Control'] = 'no-cache';
		}
		// For a proxy in front of this server (nginx honours it): pass each
		// piece on as it comes.
		if (!Q_WebServer_Headers::hasHeader($headers, 'X-Accel-Buffering')) {
			$headers['X-Accel-Buffering'] = 'no';
		}

		if ($responder) {
			$ok = call_user_func($responder, array('_stream' => 'head', 'status' => $status,
				'headers' => $headers, 'cookies' => (array) ($head['cookies'] ?? array())));
			if ($ok === false) $this->abortStream($index, 'stream reset by the client');
			elseif ($isHead) $this->endHeadStream($index);
			return;
		}

		if (!is_resource($client)) {
			$this->abortStream($index, 'client gone before the stream began');
			return;
		}
		$meta = @stream_get_meta_data($client);
		$reqHeaders = $this->workerRequestHeaders[$index] ?? array();
		Q_WebServer_ResponseHeaders::apply($headers, $reqHeaders['host'] ?? '', !empty($meta['crypto']), true);
		$headers = Q_WebServer_Headers::stripInternal($headers);
		if (!Q_WebServer_Headers::hasHeader($headers, 'X-Accel-Buffering')) {
			$headers['X-Accel-Buffering'] = 'no';
		}
		if (!Q_WebServer_Headers::hasHeader($headers, 'Content-Type') and $status != 204 and $status != 304) {
			$mime = (string) ini_get('default_mimetype');
			$charset = (string) ini_get('default_charset');
			$headers['Content-Type'] = ($mime === '' ? 'text/html' : $mime)
				. ($charset === '' ? '' : '; charset=' . $charset);
		}
		$cookies = array();
		foreach ($headers as $k => $v) {
			if (strcasecmp($k, 'Set-Cookie') === 0) { $cookies[] = $v; unset($headers[$k]); }
		}
		$cookies = array_merge($cookies, (array) ($head['cookies'] ?? array()));
		// HTTP/1.0 has no chunked encoding: the end of the connection is the
		// end of the body, which a stream of this kind ends with anyway.
		$chunked = (!$isHead && ($parsed['httpVersion'] ?? '1.1') !== '1.0');
		$this->workerStreams[$index]['chunked'] = $chunked;
		if ($chunked) $headers['Transfer-Encoding'] = 'chunked';
		$headers['Connection'] = 'close';
		$out = 'HTTP/1.1 ' . $status . ' ' . Q_WebServer::statusText($status) . "\r\n"
			. Q_WebServer::headerLines($headers);
		foreach ($cookies as $ch) {
			if ($ch === '' or preg_match('/[\r\n]/', (string) $ch)) continue;
			$out .= 'Set-Cookie: ' . $ch . "\r\n";
		}
		stream_set_blocking($client, false);
		if (!$this->h1Write($client, $out . "\r\n")) {
			$this->abortStream($index, 'client gone');
			return;
		}
		if ($isHead) {
			$this->endHeadStream($index);
			return;
		}
		// Hear about the client leaving: its end of the socket becomes
		// readable at EOF. Nothing else is expected from it now.
		$pool = $this;
		$this->workerStreams[$index]['watcher'] = Q_Evented::onReadable($client,
			function ($c) use ($pool, $index) { $pool->onStreamClient($index, $c); });
	}

	/**
	 * Whether a request is a HEAD, whose answer is written without its body.
	 *
	 * @method isHead
	 * @static
	 * @param {array} $parsed
	 * @return {boolean}
	 */
	static function isHead($parsed)
	{
		return strtoupper((string) ($parsed['method'] ?? '')) === 'HEAD';
	}

	/**
	 * A HEAD answered as a stream is complete once its head is out: end it
	 * there -- the HTTP/2 stream ended with its HEADERS, the HTTP/1.1
	 * connection closes once the head has gone -- record it, and tell the
	 * worker to stop, as for a client that has left.
	 *
	 * Without this the worker went on running the script to its end only for
	 * every piece to be dropped, holding a stream slot (maxStreams) all the
	 * while; for an event stream that never ends, until streamTimeout. A
	 * monitor sending HEAD to such an address took a stream worker per probe.
	 *
	 * @method endHeadStream
	 * @param {integer} $index
	 */
	protected function endHeadStream($index)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s or $s['aborted']) return;
		$this->streamEndToClient($index);
		$this->workerStreams[$index]['aborted'] = true;
		$this->workerStreams[$index]['client'] = null;
		unset($this->workerClients[$index]);
		$this->workerResponders[$index] = null;
		$sock = $this->workers[$index]['socket'] ?? null;
		if (is_resource($sock)) {
			$msg = json_encode(array('_control' => 'abort'));
			Q_WebServer::writeFully($sock, pack('N', strlen($msg)) . $msg, 1.0);
		}
	}

	/**
	 * Readable on the client socket of an HTTP/1.1 stream: it has gone, or it
	 * sent something, which is read and dropped.
	 *
	 * @method onStreamClient
	 * @param {integer} $index
	 * @param {resource} $c
	 */
	function onStreamClient($index, $c)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s or $s['client'] !== $c) return;
		$data = @fread($c, 8192);
		if (($data === false or $data === '') and (!is_resource($c) or feof($c))) {
			$this->abortStream($index, 'client closed the connection');
		}
	}

	/**
	 * A piece of a streaming response from its worker: send it on.
	 *
	 * @method streamChunk
	 * @param {integer} $index
	 * @param {string} $data
	 */
	protected function streamChunk($index, $data)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s or $s['aborted'] or $data === '') return;
		$this->workerStreams[$index]['bytes'] += strlen($data);
		if ($s['h2']) {
			$responder = $this->workerResponders[$index] ?? null;
			$ok = $responder ? call_user_func($responder, array('_stream' => 'data', 'body' => $data)) : false;
			if ($ok === false) $this->abortStream($index, 'stream reset by the client');
			return;
		}
		if ($s['head']) return;
		$client = $s['client'];
		$frame = $s['chunked'] ? dechex(strlen($data)) . "\r\n" . $data . "\r\n" : $data;
		if (!is_resource($client) or !$this->h1Write($client, $frame)) {
			$this->abortStream($index, 'client gone');
		}
	}

	/**
	 * The last message of a streaming response: the rest of its body, then
	 * its end.
	 *
	 * @method streamFinish
	 * @param {integer} $index
	 * @param {array} $final
	 * @param {integer} $mem
	 */
	protected function streamFinish($index, $final, $mem = 0)
	{
		if (!isset($this->workerStreams[$index])) return;
		$this->streamChunk($index, (string) ($final['body'] ?? ''));
		$this->streamEndToClient($index, $mem);
		$this->forgetStream($index);
	}

	/**
	 * End a stream cleanly: the last chunk over HTTP/1.1, END_STREAM over
	 * HTTP/2. The stream itself stays recorded until forgetStream().
	 *
	 * @method streamEndToClient
	 * @param {integer} $index
	 * @param {integer} $mem
	 */
	protected function streamEndToClient($index, $mem = 0)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s) return;
		if (!$s['aborted']) {
			if ($s['h2']) {
				$responder = $this->workerResponders[$index] ?? null;
				if ($responder) call_user_func($responder, array('_stream' => 'end'));
			} elseif (is_resource($s['client'])) {
				$this->h1Write($s['client'], $s['chunked'] ? "0\r\n\r\n" : '', true);
			}
		}
		$this->streamRecord($index, $mem);
	}

	/**
	 * End a stream as failed: RST_STREAM over HTTP/2, a close without the
	 * last chunk over HTTP/1.1, so the client knows it is incomplete.
	 *
	 * @method streamCut
	 * @param {integer} $index
	 */
	protected function streamCut($index)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s) return;
		if (!$s['aborted']) {
			if ($s['h2']) {
				$responder = $this->workerResponders[$index] ?? null;
				if ($responder) call_user_func($responder, array('_stream' => 'reset'));
			} elseif (is_resource($s['client'])) {
				$this->h1Close($s['client']);
			}
		}
		$this->streamRecord($index);
		$this->forgetStream($index);
	}

	/**
	 * The client of a stream has gone. Stop sending, release the client and
	 * tell the worker, which ends the request at its next flush (or carries
	 * on, if the script asked to with ignore_user_abort()).
	 *
	 * @method abortStream
	 * @param {integer} $index
	 * @param {string} $why
	 */
	function abortStream($index, $why)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s or $s['aborted']) return;
		$this->workerStreams[$index]['aborted'] = true;
		if (!empty($s['watcher'])) {
			Q_Evented::cancel($s['watcher']);
			$this->workerStreams[$index]['watcher'] = null;
		}
		if ($s['h2']) {
			$responder = $this->workerResponders[$index] ?? null;
			if ($responder) call_user_func($responder, array('_stream' => 'reset'));
		} elseif (is_resource($s['client'])) {
			$this->h1Close($s['client']);
		}
		$this->workerStreams[$index]['client'] = null;
		unset($this->workerClients[$index]);
		$this->workerResponders[$index] = null;
		$parsed = $this->workerRequests[$index] ?? array();
		fwrite(STDERR, sprintf("  stream on %s %s ended after %.1fs, %d bytes: %s\n",
			$parsed['method'] ?? '?', $parsed['uri'] ?? '?',
			microtime(true) - ($this->workerStarted[$index] ?? microtime(true)),
			(int) $s['bytes'], $why));
		$sock = $this->workers[$index]['socket'] ?? null;
		if (is_resource($sock)) {
			$msg = json_encode(array('_control' => 'abort'));
			Q_WebServer::writeFully($sock, pack('N', strlen($msg)) . $msg, 1.0);
		}
		$this->streamRecord($index);
	}

	/**
	 * Bytes on their way to HTTP/1.1 stream clients, by socket: what the
	 * socket would not take yet, whether to close it once it has, and the
	 * writability watcher that sends the rest.
	 *
	 * A stream lives for minutes, and the parent serves every connection from
	 * one loop. Writing with a blocking wait would let one slow reader hold up
	 * the whole server for as long as it dawdles; so what does not fit waits
	 * here, bounded by STREAM_WRITE_BUFFER, past which the client is treated
	 * as gone.
	 * @property $h1Out
	 */
	protected $h1Out = array();

	/** Bytes a stream's client may leave unread before it is dropped. */
	const STREAM_WRITE_BUFFER = 8388608;

	/**
	 * Queue bytes for an HTTP/1.1 stream client and send what the socket takes.
	 *
	 * @method h1Write
	 * @param {resource} $sock
	 * @param {string} $data
	 * @param {boolean} $close close the socket once everything has gone
	 * @return {boolean} false when the client is gone
	 */
	protected function h1Write($sock, $data, $close = false)
	{
		if (!is_resource($sock)) return false;
		$k = (int) $sock;
		if (!isset($this->h1Out[$k])) {
			$this->h1Out[$k] = array('sock' => $sock, 'buf' => '', 'close' => false, 'watcher' => null);
		}
		$this->h1Out[$k]['buf'] .= $data;
		if ($close) $this->h1Out[$k]['close'] = true;
		if (strlen($this->h1Out[$k]['buf']) > self::STREAM_WRITE_BUFFER) {
			$this->h1Drop($k);
			return false;
		}
		return $this->h1Drain($k);
	}

	/**
	 * Send what an HTTP/1.1 stream client will take now; close it when done
	 * and asked to.
	 *
	 * @method h1Drain
	 * @param {integer} $k
	 * @return {boolean} false when the client is gone
	 */
	function h1Drain($k)
	{
		if (!isset($this->h1Out[$k])) return false;
		$sock = $this->h1Out[$k]['sock'];
		if (!is_resource($sock)) { $this->h1Drop($k); return false; }
		while ($this->h1Out[$k]['buf'] !== '') {
			$n = @fwrite($sock, $this->h1Out[$k]['buf']);
			if ($n === false) { $this->h1Drop($k); return false; }
			if ($n === 0) {
				if ($this->h1Out[$k]['watcher'] === null) {
					$pool = $this;
					$this->h1Out[$k]['watcher'] = Q_Evented::onWritable($sock,
						function () use ($pool, $k) { $pool->h1Drain($k); });
				}
				return true;
			}
			$this->h1Out[$k]['buf'] = (string) substr($this->h1Out[$k]['buf'], $n);
		}
		if ($this->h1Out[$k]['watcher'] !== null) {
			Q_Evented::cancel($this->h1Out[$k]['watcher']);
			$this->h1Out[$k]['watcher'] = null;
		}
		if ($this->h1Out[$k]['close']) {
			@fclose($sock);
			unset($this->h1Out[$k]);
		}
		return true;
	}

	/** Give up on an HTTP/1.1 stream client: forget what is queued and close it. */
	protected function h1Drop($k)
	{
		if (!isset($this->h1Out[$k])) return;
		if ($this->h1Out[$k]['watcher'] !== null) Q_Evented::cancel($this->h1Out[$k]['watcher']);
		if (is_resource($this->h1Out[$k]['sock'])) @fclose($this->h1Out[$k]['sock']);
		unset($this->h1Out[$k]);
	}

	/** Close an HTTP/1.1 stream client now, whatever is still queued. */
	protected function h1Close($sock)
	{
		if (!is_resource($sock)) return;
		if (isset($this->h1Out[(int) $sock])) { $this->h1Drop((int) $sock); return; }
		@fclose($sock);
	}

	/** Record a stream once in the access log and the dashboard. */
	protected function streamRecord($index, $mem = 0)
	{
		$s = $this->workerStreams[$index] ?? null;
		if (!$s or $s['recorded']) return;
		$this->workerStreams[$index]['recorded'] = true;
		if (isset($this->workerRequests[$index])) {
			Q_WebServer::recordCompleted($this->workerRequests[$index], $s['status'], $s['bytes'],
				(microtime(true) - ($this->workerStarted[$index] ?? microtime(true))) * 1000, true, $mem);
		}
	}

	/** Forget a stream: its watcher and its record. */
	protected function forgetStream($index)
	{
		if (!isset($this->workerStreams[$index])) return;
		if (!empty($this->workerStreams[$index]['watcher'])) {
			Q_Evented::cancel($this->workerStreams[$index]['watcher']);
		}
		unset($this->workerStreams[$index]);
	}

	/**
	 * Every second: ask each HTTP/2 stream whether its client is still there
	 * (a reset stream or a closed connection says nothing to this side until
	 * asked), and hold streams to streamTimeout when requestTimeout is off
	 * (then nothing else calls killOverdue()).
	 *
	 * @method superviseStreams
	 */
	function superviseStreams()
	{
		foreach ($this->workerStreams as $index => $s) {
			if ($s['aborted'] or !$s['h2']) continue;
			$responder = $this->workerResponders[$index] ?? null;
			if (!$responder or call_user_func($responder, array('_stream' => 'probe')) === false) {
				$this->abortStream($index, 'client gone (HTTP/2)');
			}
		}
		if ((int) Q_Config::get('Q', 'webserver', 'requestTimeout', 30) <= 0) {
			$this->killOverdue(0);
		}
	}

	/**
	 * Whether a client socket is running TLS.
	 *
	 * @method isTlsClient
	 * @static
	 * @param {resource} $client
	 * @return {boolean}
	 */
	static function isTlsClient($client)
	{
		if (!is_resource($client)) return false;
		$meta = @stream_get_meta_data($client);
		return !empty($meta['crypto']);
	}

	/**
	 * The far end of a client connection, for when the parsed request does
	 * not already say.
	 *
	 * @method peerAddressOf
	 * @static
	 * @param {resource} $client
	 * @param {boolean} $port true for the port, false for the address
	 * @return {string|integer}
	 */
	static function peerAddressOf($client, $port)
	{
		$name = is_resource($client) ? @stream_socket_get_name($client, true) : false;
		if (!is_string($name) or ($colon = strrpos($name, ':')) === false) {
			return $port ? 0 : '127.0.0.1';
		}
		if ($port) return (int) substr($name, $colon + 1);
		// "[::1]:52000" carries the address in brackets.
		return trim(substr($name, 0, $colon), '[]');
	}

	/**
	 * The local port of the connection a request came in on.
	 *
	 * Read from the socket rather than from configuration, because a server
	 * can listen on more than one port -- plain HTTP and TLS at least -- and
	 * only the connection knows which of them this request used.
	 *
	 * @method serverPortOf
	 * @static
	 * @param {resource} $client
	 * @return {string}
	 */
	static function serverPortOf($client)
	{
		if (is_resource($client)) {
			$name = @stream_socket_get_name($client, false);
			// "127.0.0.1:8484", "[::1]:8484": the port follows the last colon.
			if (is_string($name) and ($colon = strrpos($name, ':')) !== false) {
				$port = substr($name, $colon + 1);
				if ($port !== '' and ctype_digit($port)) return $port;
			}
		}
		// No socket to ask. The configured listener is the best remaining
		// answer, and still better than a number nobody configured.
		return (string) (Q_WebServer::$port ?: 80);
	}

	protected function findIdle()
	{
		// Rescanned after a dead worker is replaced: foreach walks a copy of
		// the list taken before the loop, so the replacement is not in it.
		// Without the rescan, a request arriving when every idle worker had
		// died went on the queue -- with fresh workers idle and nothing left
		// to drain it.
		//
		// A worker is idle as soon as its answer arrives, but it is not free
		// yet: it resets itself after answering (statics, globals, cycles),
		// and a request sent to it meanwhile waits for that. So a worker whose
		// reset is done by now (readyAt, from the _reset it reports) is taken
		// first, and when none is, the one that will be free soonest. On an
		// Exponential worker the reset took 1.5-8 ms, longer than a cached API
		// answer that waited for it: with one client sending one request after
		// the other, every request waited for the reset of the one before.
		for ($pass = 0; $pass < 2; ++$pass) {
			$discarded = false;
			$now = microtime(true);
			$soonest = null;
			$soonestAt = 0.0;
			foreach ($this->workers as $i => $w) {
				if ($w['busy']) continue;
				// An idle worker's socket is not watched, so one that died
				// while idle (killed, OOM) is not noticed until a request is
				// sent to it -- and that request was lost. Ask first: a
				// non-blocking waitpid is one system call and also reaps it.
				if (!empty($w['pid']) and $this->workerGone($w)) {
					$this->discardDead($i);
					$discarded = true;
					continue;
				}
				$readyAt = (float) ($w['readyAt'] ?? 0.0);
				if ($readyAt <= $now) {
					// Past its usual reset and still not free: its request is
					// doing something after the answer, for no one knows how
					// long. Not taken; another worker, a new one or the queue
					// (sent on with the first worker free, workerReady()) is
					// never slower than waiting behind it.
					if (!empty($w['awaitReady'])) continue;
					return $i;
				}
				if ($soonest === null or $readyAt < $soonestAt) {
					$soonest = $i;
					$soonestAt = $readyAt;
				}
			}
			if ($soonest !== null) return $soonest;
			if (!$discarded) break;
		}
		return null;
	}

	/**
	 * Find idle workers that have exited and replace them, before a request
	 * is sent to one. Idle sockets are deliberately not in the event loop --
	 * hundreds of them would take stream_select past its descriptor limit --
	 * so this is how a death while idle is noticed ahead of time. findIdle()
	 * checks again at dispatch, and a request whose worker still dies first
	 * is retried (see recycle()); this keeps that path rare.
	 *
	 * @method sweepDeadIdle
	 * @return {integer} how many were found dead
	 */
	function sweepDeadIdle()
	{
		$dead = 0;
		foreach ($this->workers as $i => $w) {
			if (!empty($w['busy']) or empty($w['pid'])) continue;
			if ($this->workerGone($w)) {
				$this->discardDead($i);
				++$dead;
			}
		}
		// Anything queued can go to the replacements now, rather than wait
		// for a busy worker to finish.
		while ($this->pending and ($idle = $this->findIdle()) !== null) {
			if (($next = $this->takePending()) === null) break;
			$this->sendTo($idle, $next[0], $next[1], $next[2], $next[3] ?? null);
		}
		return $dead;
	}

	/**
	 * Drop a worker that has already exited (and been reaped), replacing it
	 * when the pool needs it: always for a fixed pool, below the spare count
	 * for a dynamic one.
	 */
	protected function discardDead($index)
	{
		fwrite(STDERR, sprintf("  worker %d exited while idle; removed\n",
			(int) ($this->workers[$index]['pid'] ?? 0)));
		if (isset($this->watchers[$index])) {
			Q_Evented::cancel($this->watchers[$index]);
			unset($this->watchers[$index]);
		}
		$sock = $this->workers[$index]['socket'] ?? null;
		if (is_resource($sock)) @fclose($sock);
		$this->forgetWorker($index);
		if ($this->spareWorkers <= 0 or count($this->workers) < $this->spareWorkers) {
			$this->forkWorker();
		}
	}

	/**
	 * Change the pool's size while it runs -- the panel's workers/resize.
	 *
	 * A fixed pool forks up to $count at once, and above it retires idle
	 * workers now and busy ones as each finishes its request. A dynamic pool
	 * takes $count as its new ceiling; its spare count is kept, capped at the
	 * new ceiling. Nothing a worker is doing is interrupted.
	 * @method resize
	 * @param {integer} $count
	 * @return {array} target, workers running now, and extras still busy
	 */
	function resize($count)
	{
		$count = max(1, (int) $count);
		$this->targetSize = $count;
		if ($this->spareWorkers > $count) $this->spareWorkers = $count;
		if ($this->spareWorkers <= 0) {
			while (count($this->workers) < $count) $this->forkWorker();
		}
		if (count($this->workers) > $count) {
			$idle = array();
			foreach ($this->workers as $i => $w) {
				if (empty($w['busy'])) $idle[$i] = $w['idleSince'] ?? 0;
			}
			asort($idle);
			foreach ($idle as $i => $since) {
				if (count($this->workers) <= $count) break;
				$this->retire($i);
			}
		}
		return array('target' => $this->targetSize, 'workers' => count($this->workers),
			'retiring' => max(0, count($this->workers) - $count));
	}

	/**
	 * Answer 504 for, and kill, every worker still on a request after
	 * $timeout seconds -- Q.webserver.requestTimeout. The limit was enforced
	 * only on fork-per-request children, so a pooled script caught in a loop
	 * or waiting on a dead backend held its worker, and its visitor, for
	 * ever. The client is answered and let go first, so the worker's death
	 * is not taken for a lost request and run again on another worker, where
	 * it would hang the same way. The socket then reaches EOF and recycle()
	 * reaps and replaces the worker as for any other death.
	 *
	 * The worker is sent SIGTERM, which it acts on at a point where it holds
	 * no lock it shares with the server (workerSignals()), and SIGKILL only
	 * when it is still there $grace seconds later. Killing it outright could
	 * land inside apcu_store() and leave APCu's lock held for ever, which
	 * stopped the server itself at its next cache lookup.
	 * @method killOverdue
	 * @param {float} $timeout seconds; 0 or less does nothing
	 * @param {float} $grace seconds between SIGTERM and SIGKILL;
	 *   null reads Q.webserver.requestTimeoutGrace (default 5)
	 * @return {integer} how many workers were killed
	 */
	function killOverdue($timeout, $grace = null)
	{
		if ($timeout <= 0 and $this->streamTimeout <= 0) return 0;
		if ($grace === null) {
			$grace = (float) Q_Config::get('Q', 'webserver', 'requestTimeoutGrace', 5);
		}
		$now = microtime(true);
		$killed = 0;
		foreach ($this->workers as $index => $w) {
			// Signalled and still not gone: now without asking.
			if (!empty($w['dying']) and empty($w['killed']) and isset($w['dyingSince'])
			and $now - $w['dyingSince'] >= $grace) {
				$pid = (int) ($w['pid'] ?? 0);
				if ($pid > 0) $this->signalWorker($w, true);
				$this->workers[$index]['killed'] = true;
				fwrite(STDERR, sprintf("  worker %d did not end %.1fs after SIGTERM; SIGKILL\n",
					$pid, $now - $w['dyingSince']));
				continue;
			}
			if (empty($w['busy']) or !empty($w['dying'])) continue;
			$started = $this->workerStarted[$index] ?? null;
			$parsed = $this->workerRequests[$index] ?? array();
			// A stream -- one that has started, or a request for an event
			// stream that has not yet -- runs to streamTimeout instead:
			// a stream that may last half a minute would otherwise be killed
			// at requestTimeout with nothing sent.
			$isStream = (isset($this->workerStreams[$index]) || self::isStreamRequest($parsed));
			$limit = $isStream ? $this->streamTimeout : $timeout;
			if ($limit <= 0 or $started === null or $now - $started <= $limit) continue;
			$method = $parsed['method'] ?? 'GET';
			$uri = $parsed['uri'] ?? '/';
			$ms = round(($now - $started) * 1000, 1);
			// The designed page, not the phrase: a visitor is looking at this.
			$body = Q_WebServer::renderErrorPage(504);
			$client = $this->workerClients[$index] ?? null;
			$responder = $this->workerResponders[$index] ?? null;
			if (isset($this->workerStreams[$index])) {
				// The stream has been answering all along; it ends here,
				// cleanly, and an EventSource simply reconnects.
				$this->streamEndToClient($index);
				$this->forgetStream($index);
				$this->workerResponders[$index] = null;
				$client = $responder = null;
			}
			if ($responder) {
				call_user_func($responder, array('status' => 504,
					'headers' => array('Content-Type' => 'text/html; charset=utf-8'),
					'body' => $body));
			} elseif ($client and is_resource($client)) {
				Q_WebServer::sendResponse($client, 504, $body, 'text/html; charset=utf-8', array(), self::isHead($parsed));
				Q_WebServer::closeClient((int) $client);
				Q_WebServer_Outbox::close($client);
			}
			unset($this->workerClients[$index], $this->workerResponders[$index]);
			// Still busy, so nothing is dispatched to it while it dies.
			$this->workers[$index]['dying'] = true;
			$this->workers[$index]['dyingSince'] = $now;
			$pid = (int) ($w['pid'] ?? 0);
			if ($pid > 0) $this->signalWorker($w, $grace <= 0);
			if ($grace <= 0) $this->workers[$index]['killed'] = true;
			fwrite(STDERR, sprintf("  worker %d killed after %.1fs on %s %s (%s %ss)\n",
				$pid, $now - $started, $method, $uri,
				$isStream ? 'streamTimeout' : 'requestTimeout', $limit));
			Q_WebServer_Dashboard::recordRequest($method, $uri, 504, $ms, 0, true);
			if (class_exists('Q_WebServer_Metrics', false)) {
				Q_WebServer_Metrics::recordRequest(504, $ms, $method, $uri, '', '', 0);
			}
			++$killed;
		}
		return $killed;
	}

	/**
	 * Gracefully recycle a single worker: let it finish its current request,
	 * then replace it with a fresh fork.
	 * If the worker is idle, recycle immediately.
	 */
	function recycleWorker($index)
	{
		if (!isset($this->workers[$index])) return false;
		if ($this->workers[$index]['busy']) {
			// Mark for recycling after current request finishes
			$this->workers[$index]['recycleAfter'] = true;
			return 'pending';
		}
		$this->recycle($index, false);
		return 'recycled';
	}

	/**
	 * Gracefully recycle ALL workers (rolling restart).
	 * Idle workers are replaced immediately. Busy workers are marked
	 * and replaced when their current request finishes.
	 * Returns count of immediately recycled vs pending.
	 */
	function recycleAll()
	{
		$immediate = 0;
		$pending = 0;
		foreach ($this->workers as $i => $w) {
			if ($w['busy']) {
				$this->workers[$i]['recycleAfter'] = true;
				$pending++;
			} else {
				$this->recycle($i, false);
				$immediate++;
			}
		}
		return ['immediate' => $immediate, 'pending' => $pending];
	}

	/**
	 * Get stats for the control panel.
	 */
	function workerStats()
	{
		$stats = [];
		foreach ($this->workers as $i => $w) {
			$stats[] = [
				'index' => $i,
				'pid' => $w['pid'],
				'busy' => $w['busy'],
				'requests' => $w['requests'] ?? 0,
				'recycleAfter' => !empty($w['recycleAfter']),
			];
		}
		return [
			'workers' => $stats,
			'total' => count($this->workers),
			'busy' => count(array_filter($this->workers, function($w) { return $w['busy']; })),
			'idle' => count(array_filter($this->workers, function($w) { return !$w['busy']; })),
			'maxRequests' => $this->maxRequests,
			'mode' => $this->octane ? 'persistent' : 'fork-per-request',
			'pending' => count($this->pending),
		];
	}

	/**
	 * Graceful shutdown: SIGTERM all workers, wait up to $timeout seconds,
	 * then SIGKILL any remaining.
	 * @param {float} $timeout Seconds to wait after SIGTERM before SIGKILL
	 */
	function shutdown($timeout = 3.0)
	{
		// Cancel watchers and close sockets
		foreach ($this->workers as $i => $w) {
			if (isset($this->watchers[$i])) {
				Q_Evented::cancel($this->watchers[$i]);
			}
			if (is_resource($w['socket'])) @fclose($w['socket']);
		}

		// Send SIGTERM to all workers
		foreach ($this->workers as $w) {
			$this->signalWorker($w, false);
		}

		// Wait for workers to exit gracefully. One the zygote forked is not
		// this process's child: waitpid() answers -1 for it at once, so it is
		// watched with processAlive() instead, and the zygote reaps it.
		$deadline = microtime(true) + $timeout;
		$remaining = $this->workers;
		while (!empty($remaining) && microtime(true) < $deadline) {
			foreach ($remaining as $i => $w) {
				if (!empty($w['zygote'])) {
					if (!self::processAlive((int) $w['pid'])) unset($remaining[$i]);
					continue;
				}
				$result = Q_WebServer_Fork::waitpid($w['pid'], $st, 1);
				if ($result > 0 || $result === -1) {
					unset($remaining[$i]);
				}
			}
			if (!empty($remaining)) {
				usleep(50000); // 50ms
			}
		}

		// SIGKILL any workers that didn't exit in time
		foreach ($remaining as $w) {
			$this->signalWorker($w, true);
			if (empty($w['zygote'])) Q_WebServer_Fork::waitpid($w['pid'], $st, 0);
		}

		$this->workers = array();
		$this->stopZygote();
	}

	/**
	 * The processes of the pool: every worker and the zygote.
	 * @method processIds
	 * @return {array} of integer
	 */
	function processIds()
	{
		$pids = array();
		foreach ($this->workers as $w) {
			if (!empty($w['pid'])) $pids[] = (int) $w['pid'];
		}
		if ($this->zygote !== null and !empty($this->zygote['pid'])) $pids[] = (int) $this->zygote['pid'];
		return $pids;
	}

	/**
	 * In a process forked from the server that is not a worker: let go of
	 * this copy of the pool without touching the processes it names. Holding
	 * the server's end of a worker's pair keeps that worker from seeing the
	 * server go, and holding the zygote's control socket keeps the zygote.
	 * @method detachInChild
	 */
	function detachInChild()
	{
		foreach ($this->workers as $w) {
			if (isset($w['socket']) and is_resource($w['socket'])) @fclose($w['socket']);
		}
		$this->workers = array();
		$this->watchers = array();
		if ($this->zygote !== null) {
			@socket_close($this->zygote['ctl']);
			$this->zygote = null;
		}
	}

	/** Connections whose request waits here or is with a worker; those of HTTP/2 stay with the server. */
	function connections()
	{
		$n = 0;
		foreach ($this->workers as $i => $w) if ($w['busy'] and empty($this->workerResponders[$i])) ++$n;
		foreach ($this->pending as $p) if (empty($p[3])) ++$n;
		return $n;
	}

	function idleCount()
	{
		$n = 0;
		foreach ($this->workers as $w) if (!$w['busy']) $n++;
		return $n;
	}

	/**
	 * Workers running now. Equal to targetSize for a fixed pool; between
	 * spareWorkers and targetSize for a dynamic one.
	 */
	function liveCount()
	{
		return count($this->workers);
	}

	/**
	 * Get per-worker stats: PID, busy status, RSS memory.
	 * Linux: /proc/$pid/statm. macOS: ps -o rss. Windows: tasklist.
	 */
	/** The live workers' pids, from memory. */
	function pids()
	{
		$pids = array();
		foreach ($this->workers as $w) $pids[] = $w['pid'];
		return $pids;
	}

	function getWorkerStats()
	{
		$count = count($this->workers);

		// Memory is SAMPLED, never read per worker. This runs every couple of
		// seconds while a dashboard is open, in the single event-loop process, and
		// reading /proc for hundreds of workers there stalled the loop long enough
		// to wedge the whole server -- the front page timed out, not just the
		// dashboard. Workers are near-identical (same fork, same warmed baseline),
		// so a bounded sample scaled to the count is the right order of magnitude
		// at a fixed cost, where the per-worker read was O(workers) and unbounded.
		$pids = array();
		foreach ($this->workers as $w) $pids[] = $w['pid'];
		$sample = $pids;
		$sampleMax = 24;
		if (count($sample) > $sampleMax) {
			shuffle($sample);
			$sample = array_slice($sample, 0, $sampleMax);
		}

		$rssMap = self::getProcessRss($sample);
		$pssMap = self::getProcessPss($sample);
		$avgRss = $rssMap ? array_sum($rssMap) / count($rssMap) : 0;
		$avgPss = $pssMap ? array_sum($pssMap) / count($pssMap) : 0;
		$totalRss = (int) round($avgRss * $count);
		$totalPss = 0;
		if ($avgPss > 0) {
			// The parent holds the shared pages the workers' PSS is a fraction of;
			// read it exactly and add it.
			$selfMap = self::getProcessPss(array(getmypid()));
			$totalPss = (int) round($avgPss * $count) + ($selfMap[getmypid()] ?? 0);
		}

		return array(
			// Per-worker detail is deliberately omitted: the UI does not use it and
			// a list of hundreds would be built and sent on every tick.
			'workers' => array(),
			// The pids alone are free -- already in memory, no /proc read -- and
			// tell a monitor (or a test) whether workers were replaced.
			'pids' => $pids,
			'count' => $count,
			'target' => $this->targetSize,
			'idle' => $this->idleCount(),
			'sampled' => count($sample) < $count ? count($sample) : 0,
			'totalRssKb' => $totalRss,
			// 0 off Linux; the dashboard then falls back to RSS and says so.
			'totalPssKb' => $totalPss,
		);
	}

	/**
	 * Get RSS in KB for a list of PIDs. Cross-platform.
	 */
	/**
	 * Real memory (PSS) in KB for a list of PIDs, Linux only.
	 *
	 * RSS counts a shared copy-on-write page in full against every process that
	 * maps it, so summing worker RSS reports the warmed baseline once per worker
	 * -- hundreds of workers each showing ~40 MB became ~15 GB, which is the
	 * opposite of what copy-on-write does. PSS ("proportional set size") divides
	 * each shared page by the number of processes sharing it, so the sum over
	 * the parent and its workers is the actual physical memory. That is the
	 * number the "Worker Memory (COW)" card exists to show.
	 *
	 * smaps_rollup is one small read per pid; the caller caches it. Returns an
	 * empty map off Linux, where the card falls back to RSS.
	 */
	static function getProcessPss($pids)
	{
		$map = array();
		if (empty($pids) || PHP_OS_FAMILY !== 'Linux') return $map;
		foreach ($pids as $pid) {
			$roll = @file_get_contents("/proc/$pid/smaps_rollup");
			if ($roll && preg_match('/^Pss:\s+(\d+)/m', $roll, $m)) {
				$map[$pid] = (int) $m[1]; // already KB
			}
		}
		return $map;
	}

	static function getProcessRss($pids)
	{
		$map = array();
		if (empty($pids)) return $map;

		if (PHP_OS_FAMILY === 'Linux') {
			foreach ($pids as $pid) {
				$statm = @file_get_contents("/proc/$pid/statm");
				if ($statm) {
					$fields = explode(' ', $statm);
					$map[$pid] = (int) ($fields[1] ?? 0) * 4; // pages * 4KB
				}
			}
		} elseif (PHP_OS_FAMILY === 'Darwin') {
			// macOS: single ps call for all PIDs
			$pidList = implode(',', $pids);
			$out = @shell_exec("ps -o pid=,rss= -p $pidList 2>/dev/null");
			if ($out) {
				foreach (explode("\n", trim($out)) as $line) {
					$parts = preg_split('/\s+/', trim($line));
					if (count($parts) >= 2) {
						$map[(int) $parts[0]] = (int) $parts[1]; // ps rss is in KB
					}
				}
			}
		} elseif (PHP_OS_FAMILY === 'Windows') {
			// Windows: tasklist for each PID
			foreach ($pids as $pid) {
				$out = @shell_exec("tasklist /FI \"PID eq $pid\" /FO CSV /NH 2>NUL");
				if ($out && preg_match('/"(\d[\d,]+)\s*K"/', $out, $m)) {
					$map[$pid] = (int) str_replace(',', '', $m[1]);
				}
			}
		}
		return $map;
	}

	// ── Wire helpers ─────────────────────────────────────

	/**
	 * The largest request frame a worker accepts from the parent.
	 *
	 * The frame is the request as JSON, and the body inside it grows on the
	 * way: base64 for binary (4/3), JSON escapes for text (up to 6x for
	 * control characters). A fixed 10MB cap meant that a binary upload of
	 * about 7.5MB -- inside the default post_max_size of 8MB -- made the
	 * worker stop reading and exit, and every larger body allowed by a raised
	 * post_max_size did the same: the visitor saw a 502. The cap now follows
	 * the body limit the server enforces, and stays a guard against a
	 * corrupted length prefix, never a second, smaller body limit.
	 *
	 * @method maxRequestFrame
	 * @static
	 * @return {integer}
	 */
	static function maxRequestFrame()
	{
		$limit = class_exists('Q_WebServer', false) ? (int) Q_WebServer::$maxPostSize : 0;
		if ($limit <= 0) return 1073741824; // no post_max_size: 1GB
		return max(10485760, 6 * $limit + 1048576);
	}

	protected static function readExact($sock, $n)
	{
		$buf = '';
		while (strlen($buf) < $n) {
			$c = fread($sock, $n - strlen($buf));
			if ($c === false || $c === '') {
				// '' means EOF only when feof() says so. A read timeout —
				// or a signal interrupting the read — also yields '', and
				// treating that as EOF kills a perfectly healthy worker.
				if (feof($sock)) return false;
				$meta = @stream_get_meta_data($sock);
				if (!empty($meta['timed_out'])) continue;
				return false;
			}
			$buf .= $c;
		}
		return $buf;
	}

	protected static function writeMsg($sock, $status, $body, $headers,
		$cookies = array(), $recycle = '', $mem = 0, $file = null)
	{
		// Set by executeScript() for a response whose head has gone out.
		$streamed = self::$responseStreamed;
		self::$responseStreamed = false;
		// The cookies travel with it: they are built in the worker and this
		// is the only thing that carries them out.
		// A worker that failed its health check asks to be replaced. Only
		// present when it did, so a healthy response keeps its exact shape.
		$fields = array('status', 'body', 'headers', 'cookies');
		if ($recycle !== '') {
			$_recycle = $recycle;
			$fields[] = '_recycle';
		}
		// The request's heap peak, when the worker could measure it.
		if ($mem > 0) {
			$_mem = (int) $mem;
			$fields[] = '_mem';
		}
		// A large body is in a file: its name and size (Q_WebServer_AnswerFile).
		if ($file) {
			$_answer = $file;
			$fields[] = '_answer';
		}
		// How long the worker's last reset took (see findIdle()).
		if (self::$lastResetMs > 0) {
			$_reset = round(self::$lastResetMs, 3);
			$fields[] = '_reset';
		}
		// The last message of a response whose head and earlier output have
		// already been sent: what is left of the body, and nothing else that
		// still counts (status and headers are already with the client).
		if ($streamed) {
			$_stream = 'end';
			$fields[] = '_stream';
		}
		// The worker's reply is length-prefixed exactly like the request that
		// arrived, so a short write here desynchronises the parent's reader
		// instead of losing a few bytes: it takes the length we declared,
		// finds the next reply beginning inside this one, and every response
		// after it belongs to the wrong request.
		//
		// Written by writeFrame() rather than Q_WebServer::writeAll(), which
		// ends by putting the stream back into non-blocking mode. That is
		// right for the event loop it was written for and wrong here:
		// childRun() sets this socket blocking on purpose and then waits on it
		// for the next request, so a worker that came back non-blocking read
		// an empty string and exited. The first request of each worker
		// succeeded and the second did not.
		$msg = compact($fields);
		if (json_encode(array('body' => '') + $msg) === false) {
			// Headers themselves are not encodable. Say so rather than
			// hanging up on the client.
			$msg = array(
				'status' => 500,
				'body' => 'Response could not be encoded',
				'headers' => array('Content-Type' => 'text/plain')
			);
		}
		self::writeFrame($sock, $msg);
	}

	/**
	 * Tell the server this worker is free: its reset is over, and with it
	 * everything the last request did after its answer. Sent once per
	 * request, after the reset; the server hands it nothing new until then,
	 * unless it expects the reset to end in a moment (findIdle()).
	 *
	 * @method writeReady
	 * @static
	 * @param {resource} $sock
	 */
	protected static function writeReady($sock)
	{
		self::writeFrame($sock, array('_ready' => round(self::$lastResetMs, 3)));
	}
}

/**
 * Custom stream wrapper for php://input in persistent workers.
 * PHP's built-in php://input is empty in CLI SAPI for included scripts.
 * This wrapper reads from $GLOBALS['_Q_RAW_INPUT'] which the Pool sets
 * before each request.
 *
 * Only handles php://input — all other php:// streams pass through to
 * PHP's built-in handler.
 *
 * @class Q_WebServer_PhpInputStream
 */
class Q_WebServer_PhpInputStream
{
	/**
	 * Set by PHP on every stream wrapper instance. Declared, because PHP 8.2
	 * deprecated dynamic properties: undeclared, each php://input read printed
	 * "Creation of dynamic property ...::$context is deprecated" -- into the
	 * response body, wherever notices are displayed.
	 * @var resource|null
	 */
	public $context;
	protected $data = '';
	protected $inFile = false;   // read from Q_WebServer_Body, not $data
	protected $pos = 0;
	protected $path = '';

	/**
	 * @var resource|null Fallback wrapper handle for non-input streams
	 */
	protected $fallback = null;

	function stream_open($path, $mode, $options, &$openedPath)
	{
		$this->path = $path;
		if ($path === 'php://input') {
			$this->data = $GLOBALS['_Q_RAW_INPUT'] ?? '';
			$this->inFile = Q_WebServer_Body::$input !== null;
			$this->pos = 0;
			return true;
		}
		// For php://stdout, php://stderr, php://temp, php://memory, etc.
		// restore the built-in wrapper, open, then re-register ours
		stream_wrapper_restore('php');
		$this->fallback = fopen($path, $mode);
		stream_wrapper_unregister('php');
		stream_wrapper_register('php', __CLASS__);
		return $this->fallback !== false;
	}

	function stream_read($count)
	{
		if ($this->fallback) return fread($this->fallback, $count);
		$chunk = $this->inFile ? Q_WebServer_Body::readInput($this->pos, $count) : substr($this->data, $this->pos, $count);
		$this->pos += strlen($chunk);
		return $chunk;
	}

	function stream_write($data)
	{
		if ($this->fallback) return fwrite($this->fallback, $data);
		return 0;
	}

	function stream_tell()
	{
		if ($this->fallback) return ftell($this->fallback);
		return $this->pos;
	}

	protected function length()
	{
		return $this->inFile ? Q_WebServer_Body::$inputSize : strlen($this->data);
	}

	function stream_eof()
	{
		if ($this->fallback) return feof($this->fallback);
		return $this->pos >= $this->length();
	}

	function stream_stat()
	{
		if ($this->fallback) return fstat($this->fallback);
		return ['size' => $this->length()];
	}

	function stream_close()
	{
		if ($this->fallback) { fclose($this->fallback); $this->fallback = null; }
	}

	function stream_seek($offset, $whence = SEEK_SET)
	{
		if ($this->fallback) return fseek($this->fallback, $offset, $whence) === 0;
		switch ($whence) {
			case SEEK_SET: $this->pos = $offset; break;
			case SEEK_CUR: $this->pos += $offset; break;
			case SEEK_END: $this->pos = $this->length() + $offset; break;
		}
		return true;
	}


}
