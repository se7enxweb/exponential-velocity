<?php
/**
 * @module Q
 */

/**
 * Built-in event loop using stream_select(). Zero dependencies.
 * Handles stream watching, timers, deferred callbacks, signals.
 *
 * @class Q_Evented_StreamSelect
 * @extends Q_Evented_Driver
 */
class Q_Evented_StreamSelect extends Q_Evented_Driver
{
	/**
	 * The last throwable a reader callback raised. The catch in run()
	 * assigned to this without it being declared, so PHP turned the very
	 * exception the catch exists to swallow into a fatal and killed the
	 * server -- the opposite of what the comment there promises.
	 * @property $lastError
	 * @static
	 * @type {Throwable|null}
	 */
	static $lastError = null;

	protected $running = false;
	protected $stopRequested = false;
	protected $nextId = 1;
	protected $readers = array();     // id => [stream, callback]
	protected $writers = array();     // id => [stream, callback]
	protected $timers = array();      // id => [fireAt, interval, callback]
	protected $deferred = array();    // id => callback
	protected $signals = array();     // id => [signal, callback]
	protected $disabled = array();    // id => true
	protected $streamToReaders = array();
	protected $streamToWriters = array();

	/**
	 * Streams whose descriptor is FD_SETSIZE (1024) or higher, by resource
	 * id: true for one that stream_select() cannot take, false for one it was
	 * asked about and can. A descriptor does not change for the life of its
	 * stream, and PHP never gives a resource id out twice, so the answer is
	 * kept until the last watcher of the stream is cancelled.
	 * @property $beyond
	 * @type {array}
	 */
	protected $beyond = array();

	/** Whether the first descriptor past FD_SETSIZE has been reported. */
	protected $beyondReported = false;

	/**
	 * How long, in seconds, a tick may wait while some watched stream is past
	 * FD_SETSIZE: those are not in the select, so they are looked at this
	 * often instead.
	 */
	const BEYOND_POLL = 0.01;

	function onReadable($stream, callable $cb)
	{
		$id = 'r' . ($this->nextId++);
		$this->readers[$id] = array($stream, $cb);
		$this->streamToReaders[(int)$stream][$id] = true;
		return $id;
	}

	function onWritable($stream, callable $cb)
	{
		$id = 'w' . ($this->nextId++);
		$this->writers[$id] = array($stream, $cb);
		$this->streamToWriters[(int)$stream][$id] = true;
		return $id;
	}

	function delay($sec, callable $cb)
	{
		$id = 'd' . ($this->nextId++);
		$this->timers[$id] = array(
			'fireAt' => microtime(true) + $sec,
			'interval' => 0, 'callback' => $cb
		);
		return $id;
	}

	function repeat($sec, callable $cb)
	{
		$id = 't' . ($this->nextId++);
		$this->timers[$id] = array(
			'fireAt' => microtime(true) + $sec,
			'interval' => $sec, 'callback' => $cb
		);
		return $id;
	}

	function defer(callable $cb)
	{
		$id = 'f' . ($this->nextId++);
		$this->deferred[$id] = $cb;
		return $id;
	}

	function onSignal($sig, callable $cb)
	{
		if (!function_exists('pcntl_signal')) {
			throw new Exception("Signal handling requires pcntl extension");
		}
		$id = 's' . ($this->nextId++);
		$this->signals[$id] = array($sig, $cb);
		$signals = &$this->signals;
		$disabled = &$this->disabled;
		pcntl_signal($sig, function ($s) use (&$signals, &$disabled) {
			foreach ($signals as $sid => $entry) {
				if ($entry[0] === $s && empty($disabled[$sid])) {
					$entry[1]($s);
				}
			}
		});
		return $id;
	}

	function cancel($id)
	{
		if (isset($this->readers[$id])) {
			$key = (int)$this->readers[$id][0];
			unset($this->readers[$id], $this->streamToReaders[$key][$id]);
			if (empty($this->streamToReaders[$key])) unset($this->streamToReaders[$key]);
			if (!isset($this->streamToReaders[$key]) and !isset($this->streamToWriters[$key])) {
				unset($this->beyond[$key]);
			}
		}
		if (isset($this->writers[$id])) {
			$key = (int)$this->writers[$id][0];
			unset($this->writers[$id], $this->streamToWriters[$key][$id]);
			if (empty($this->streamToWriters[$key])) unset($this->streamToWriters[$key]);
			if (!isset($this->streamToReaders[$key]) and !isset($this->streamToWriters[$key])) {
				unset($this->beyond[$key]);
			}
		}
		unset($this->timers[$id], $this->deferred[$id],
			$this->signals[$id], $this->disabled[$id]);
	}

	function disable($id) { $this->disabled[$id] = true; }
	function enable($id) { unset($this->disabled[$id]); }
	function running() { return $this->running; }

	/**
	 * Ask run() to return after the current tick.
	 *
	 * The extra flag is there because stop() is almost always called from
	 * inside a callback, part-way through a tick that would otherwise go on to
	 * block in stream_select() with no timeout. Clearing $running does not
	 * reach that select, so the loop could sit in it indefinitely while the
	 * caller believed it had been asked to stop. tick() reads this and hands
	 * control back instead.
	 */
	function stop() { $this->running = false; $this->stopRequested = true; }

	function run()
	{
		$this->stopRequested = false;
		$this->running = true;
		while ($this->running && $this->hasWatchers()) {
			$this->tick(null);
		}
		$this->running = false;
	}

	function tick($timeout = 0)
	{
		// 1. Deferred callbacks
		if (!empty($this->deferred)) {
			$batch = $this->deferred;
			$this->deferred = array();
			foreach ($batch as $id => $cb) {
				if (empty($this->disabled[$id])) self::guard($cb, 'deferred');
			}
		}

		// 2. Timers
		$now = microtime(true);
		$nextTimer = null;
		// Iterating a copy: a callback may cancel this or any other timer,
		// and a cancelled timer must neither fire later in this pass nor be
		// brought back as a half-entry (fireAt only) by rescheduling it.
		foreach ($this->timers as $id => $t) {
			if (!isset($this->timers[$id]) || !empty($this->disabled[$id])) continue;
			if ($now >= $t['fireAt']) {
				if ($t['interval'] <= 0) unset($this->timers[$id]);
				self::guard($t['callback'], 'timer');
				if ($t['interval'] > 0 && isset($this->timers[$id])) {
					$this->timers[$id]['fireAt'] = $now + $t['interval'];
					// Its next run counts toward how long this tick may wait;
					// left out, a repeating timer waited for the next I/O or
					// the next other timer, however far off that was.
					if ($nextTimer === null || $t['interval'] < $nextTimer) $nextTimer = $t['interval'];
				}
			} else {
				$rem = $t['fireAt'] - $now;
				if ($nextTimer === null || $rem < $nextTimer) $nextTimer = $rem;
			}
		}

		// 3. Signals
		if (function_exists('pcntl_signal_dispatch')) pcntl_signal_dispatch();

		// A handler just run -- a shutdown signal, most often -- may have
		// asked the loop to stop. Falling through to the select below would
		// block on whatever watchers are left, with nothing remaining to
		// deliver an event, which is how a shutdown that has already done
		// its work ends up waiting for ever.
		if ($this->stopRequested) return;

		// 4. Stream select
		//
		// A watcher whose stream has since been closed must not be handed to
		// stream_select(). PHP 8 raises a TypeError for a closed resource,
		// and a TypeError is an exception, so the "@" further down does not
		// contain it: the loop throws, run() unwinds, and the whole server
		// dies -- parent and every worker -- on a completely ordinary event.
		// A browser opening several connections in parallel for a page's
		// images and dropping the spares is enough to do it.
		//
		// Dead streams are cancelled rather than merely skipped, or every
		// later tick would walk over them again. Iterating a property array
		// yields a copy, so cancelling inside the loop is safe.
		//
		// stream_select() is select(2), which takes descriptors below
		// FD_SETSIZE (1024) only. Given a single one at or above it, PHP does
		// not leave it out: the call fails at once and selects nothing. The
		// loop then went straight round to the same call, so one watched
		// descriptor past 1023 turned the server into a busy loop that never
		// read a byte again -- no new connection accepted (the listen queue
		// filled), no worker's answer read (the workers sat idle), only the
		// timers still running. A server holding many queued connections gets
		// there on its own: every queued request keeps its client's
		// descriptor open, so the next connection or worker socket is
		// numbered past 1023. Such streams are kept out of the select and
		// looked at directly instead (beyondReady()).
		$read = $write = array();
		$lateRead = $lateWrite = array();
		foreach ($this->readers as $id => $e) {
			if (!is_resource($e[0])) { $this->cancel($id); continue; }
			if (!empty($this->disabled[$id])) continue;
			if (!empty($this->beyond[(int)$e[0]])) $lateRead[(int)$e[0]] = $e[0];
			else $read[] = $e[0];
		}
		foreach ($this->writers as $id => $e) {
			if (!is_resource($e[0])) { $this->cancel($id); continue; }
			if (!empty($this->disabled[$id])) continue;
			if (!empty($this->beyond[(int)$e[0]])) $lateWrite[(int)$e[0]] = $e[0];
			else $write[] = $e[0];
		}
		$late = !empty($lateRead) || !empty($lateWrite);

		if (empty($read) && empty($write) && !$late) {
			if ($nextTimer !== null) {
				$sleep = ($timeout !== null) ? min($nextTimer, $timeout) : $nextTimer;
				if ($sleep > 0) usleep((int)($sleep * 1000000));
			}
			return;
		}

		// Filter out closed/invalid resources — a watcher callback may have
		// closed a socket that was already in this iteration's read/write arrays.
		$read = array_filter($read, 'is_resource');
		$write = array_filter($write, 'is_resource');
		if (empty($read) && empty($write) && !$late) return;

		$wait = $timeout;
		if ($nextTimer !== null) {
			$wait = ($wait !== null) ? min($wait, $nextTimer) : $nextTimer;
		}
		if ($late) {
			$wait = ($wait !== null) ? min($wait, self::BEYOND_POLL) : self::BEYOND_POLL;
		}
		$sec = ($wait !== null) ? (int)$wait : null;
		$usec = ($wait !== null) ? (int)(($wait - (int)$wait) * 1000000) : null;
		$except = null;
		if (empty($read) && empty($write)) {
			// Only streams past FD_SETSIZE: nothing to select on.
			if ($wait > 0) usleep((int)($wait * 1000000));
		} else {
			$askedRead = $read;
			$askedWrite = $write;
			// A stream can still be closed between the check above and this call,
			// by a callback run earlier in this same tick. The event loop of a
			// server should not be able to die of that, so the throw is caught,
			// the dead watchers pruned, and the tick abandoned; the next one runs
			// with a clean set.
			if (function_exists('error_clear_last')) error_clear_last();
			try {
				$n = @stream_select($read, $write, $except, $sec, $usec);
			} catch (\TypeError $e) {
				foreach ($this->readers as $id => $r) {
					if (!is_resource($r[0])) $this->cancel($id);
				}
				foreach ($this->writers as $id => $w) {
					if (!is_resource($w[0])) $this->cancel($id);
				}
				return;
			}
			if ($n === false) {
				// Past FD_SETSIZE: find which streams are, so the next tick
				// leaves them out. Anything else (a signal) is simply retried.
				if (self::fdSetOverflow()) $this->classify($askedRead, $askedWrite);
				return;
			}
		}

		$this->fireReaders($read);
		$this->fireWriters($write);

		if ($late) {
			$ready = array();
			foreach ($lateRead as $stream) {
				if (is_resource($stream) && self::beyondReady($stream)) $ready[] = $stream;
			}
			$this->fireReaders($ready);
			// Whether one of these can be written to cannot be asked without
			// select(); a writer callback writes what the socket takes and
			// keeps the rest, so it is simply offered the chance each poll.
			$this->fireWriters(array_filter($lateWrite, 'is_resource'));
		}
	}

	/**
	 * Run the read watchers of these streams.
	 * @method fireReaders
	 * @param {array} $streams
	 */
	protected function fireReaders(array $streams)
	{
		foreach ($streams as $stream) {
			$key = (int)$stream;
			if (!isset($this->streamToReaders[$key])) continue;
			foreach ($this->streamToReaders[$key] as $id => $_) {
				if (empty($this->disabled[$id]) && isset($this->readers[$id])) {
					// One connection must not be able to kill the server.
					// These callbacks run the whole request path, and any
					// throw in one of them unwinds out of run(). Drop the
					// watcher and keep serving everybody else.
					try {
						$this->readers[$id][1]($stream);
					} catch (\Throwable $e) {
						$this->cancel($id);
						self::$lastError = $e;
					}
				}
			}
		}
	}

	/**
	 * Run the write watchers of these streams.
	 * @method fireWriters
	 * @param {array} $streams
	 */
	protected function fireWriters(array $streams)
	{
		foreach ($streams as $stream) {
			$key = (int)$stream;
			if (!isset($this->streamToWriters[$key])) continue;
			foreach ($this->streamToWriters[$key] as $id => $_) {
				if (empty($this->disabled[$id]) && isset($this->writers[$id])) {
					$this->writers[$id][1]($stream);
				}
			}
		}
	}

	/**
	 * Whether the last stream_select() failed because a descriptor was at or
	 * past FD_SETSIZE (PHP says so in its warning).
	 * @method fdSetOverflow
	 * @static
	 * @return {boolean}
	 */
	static function fdSetOverflow()
	{
		$e = error_get_last();
		return is_array($e) && strpos((string)($e['message'] ?? ''), 'FD_SETSIZE') !== false;
	}

	/**
	 * Ask stream_select() about each stream it has not been asked about yet,
	 * one at a time and without waiting: the ones it refuses are past
	 * FD_SETSIZE. One system call per new stream, and only after a select has
	 * failed this way.
	 * @method classify
	 * @param {array} $read
	 * @param {array} $write
	 */
	protected function classify(array $read, array $write)
	{
		$found = 0;
		foreach (array(array($read, true), array($write, false)) as $set) {
			foreach ($set[0] as $stream) {
				if (!is_resource($stream)) continue;
				$key = (int)$stream;
				if (isset($this->beyond[$key])) continue;
				$r = $set[1] ? array($stream) : null;
				$w = $set[1] ? null : array($stream);
				$x = null;
				if (function_exists('error_clear_last')) error_clear_last();
				$n = @stream_select($r, $w, $x, 0, 0);
				$this->beyond[$key] = ($n === false && self::fdSetOverflow());
				if ($this->beyond[$key]) ++$found;
			}
		}
		if ($found and !$this->beyondReported and defined('STDERR')) {
			$this->beyondReported = true;
			@fwrite(STDERR, sprintf("  event loop: %d watched descriptor(s) past FD_SETSIZE (1024);"
				. " polling them every %dms (too many connections open at once?)\n",
				$found, (int)(self::BEYOND_POLL * 1000)));
		}
	}

	/**
	 * Whether a stream past FD_SETSIZE has something to read: bytes PHP has
	 * buffered, bytes waiting in the socket, or its end. A peek takes nothing
	 * away, so a reader called for it finds exactly what select() would have
	 * reported. A stream that is not a socket cannot be peeked at and is
	 * offered to its reader each poll; readers here read without blocking.
	 * @method beyondReady
	 * @static
	 * @param {resource} $stream
	 * @return {boolean}
	 */
	static function beyondReady($stream)
	{
		$meta = @stream_get_meta_data($stream);
		if (!empty($meta['unread_bytes'])) return true;
		$type = strtolower((string)($meta['stream_type'] ?? ''));
		if (strpos($type, 'socket') === false and strpos($type, 'ssl') === false
			and strpos($type, 'tcp') === false and strpos($type, 'unix') === false) {
			return true;
		}
		$peek = @stream_socket_recvfrom($stream, 1, STREAM_PEEK);
		if (is_string($peek) && $peek !== '') return true;
		return @feof($stream);
	}

	protected function hasWatchers()
	{
		return !empty($this->readers) || !empty($this->writers)
			|| !empty($this->timers) || !empty($this->deferred)
			|| !empty($this->signals);
	}

}
