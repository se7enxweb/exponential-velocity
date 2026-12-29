<?php
/**
 * @module Q
 */

/**
 * WebSocket server for Q_Evented loops.
 *
 * Handles RFC 6455 WebSocket protocol: upgrade handshake,
 * frame encoding/decoding, ping/pong, channels, broadcast.
 *
 * Two types of worker processes:
 *   - Connection workers: one per WebSocket connection (user isolation)
 *   - Room workers: one per active room (shared ephemeral state)
 *
 * @class Q_WebSocket
 */
class Q_WebSocket
{
	const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

	/** Connected clients. socketKey => [socket, watcher, channels, buffer, onMessage] */
	static $clients = array();
	/** Channel/room subscriptions. channelName => [socketKey => true] */
	static $channels = array();
	/** Connection workers. socketKey => [pid, pipe, watcher] */
	static $workers = array();
	/** Room workers. roomName => [pid, pipe, watcher, members => [socketKey => true], tick => ms] */
	static $roomWorkers = array();
	/** Cached room patterns from config */
	static $roomPatterns = null;

	// ── Upgrade + framing (unchanged) ───────────────

	/**
	 * Accept a WebSocket handshake and take the socket over.
	 *
	 * @param {resource} $socket
	 * @param {array} $headers the request's headers, lower-case names
	 * @param {callable} [$onMessage] function ($socketKey, $text) for each text frame
	 * @param {string} [$channel] a channel to join at once
	 * @param {string} [$path='/'] the request's path (Socket.IO is chosen by it)
	 * @param {string} [$subprotocol] the subprotocol agreed on (Sec-WebSocket-Protocol), sent
	 *   back in the handshake; a connection with one speaks it in plain text frames, never
	 *   Socket.IO or the JSON event envelope
	 * @param {callable} [$onClose] function ($socketKey) when the connection ends, whichever
	 *   side ends it
	 * @return {boolean}
	 */
	static function upgrade($socket, $headers, $onMessage = null, $channel = null, $path = '/', $subprotocol = null, $onClose = null)
	{
		$key = $headers['sec-websocket-key'] ?? null;
		if (!$key) return false;
		$accept = base64_encode(sha1($key . self::GUID, true));
		$subprotocol = ($subprotocol !== null and preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) $subprotocol))
			? (string) $subprotocol : null;
		$resp = "HTTP/1.1 101 Switching Protocols\r\n"
			. "Upgrade: websocket\r\nConnection: Upgrade\r\n"
			. "Sec-WebSocket-Accept: $accept\r\n"
			. ($subprotocol !== null ? "Sec-WebSocket-Protocol: $subprotocol\r\n" : '')
			. "Server: QbixServer\r\n\r\n";
		// A short write here truncates the handshake, and the client then
		// treats a valid upgrade as a malformed response.
		self::writeFully($socket, $resp);
		$sk = (int) $socket;
		$watcher = Q_Evented::onReadable($socket, function ($sock) use ($sk) {
			Q_WebSocket::onData($sk, $sock);
		});

		// Socket.IO clients connect to configured path (default /socket.io)
		// Set Q.socket.io to false to disable Socket.IO protocol
		$ioPath = Q_Config::get('Q', 'socket', 'io', '/socket.io');
		$proto = ($ioPath !== false && strpos($path, $ioPath) === 0) ? 'socketio' : 'json';
		if ($subprotocol !== null) $proto = 'raw';

		self::$clients[$sk] = array(
			'socket' => $socket, 'watcher' => $watcher,
			'channels' => array(), 'buffer' => '', 'onMessage' => $onMessage,
			'protocol' => $proto, 'onClose' => $onClose,
		);

		// Socket.IO: send Engine.IO OPEN handshake
		if ($proto === 'socketio') {
			$sid = base_convert(mt_rand(1000000, 9999999) . $sk, 10, 36);
			$handshake = '0' . json_encode(array(
				'sid' => $sid,
				'upgrades' => array(),
				'pingInterval' => 25000,
				'pingTimeout' => 20000,
				'maxPayload' => 1000000,
			));
			self::sendRaw($sk, $handshake);
		}

		if ($channel) self::subscribe($sk, $channel);
		return true;
	}

	const MAX_FRAME_SIZE = 1048576;   // 1MB max per frame
	const MAX_BUFFER_SIZE = 2097152;  // 2MB max accumulated buffer

	static function onData($sk, $socket)
	{
		if (!isset(self::$clients[$sk])) return;
		$data = @fread($socket, 65536);
		if ($data === false || $data === '') {
			self::disconnect($sk);
			return;
		}
		self::$clients[$sk]['buffer'] .= $data;

		// SECURITY: disconnect if buffer grows beyond limit (DoS protection)
		if (strlen(self::$clients[$sk]['buffer']) > self::MAX_BUFFER_SIZE) {
			self::disconnect($sk);
			return;
		}

		while (($frame = self::decodeFrame(self::$clients[$sk]['buffer'])) !== null) {
			switch ($frame['opcode']) {
				case 0x1: // text
					$cb = self::$clients[$sk]['onMessage'];
					if ($cb) $cb($sk, $frame['payload']);
					break;
				case 0x2: // binary — ignore
					break;
				case 0x8: // close
					self::disconnect($sk);
					return;
				case 0x9: // ping → pong
					self::encodeAndSend(self::$clients[$sk]['socket'], 0xA, $frame['payload']);
					break;
				case 0xA: // pong — ignore
					break;
			}
		}
	}

	static function decodeFrame(&$buffer)
	{
		$len = strlen($buffer);
		if ($len < 2) return null;
		$b0 = ord($buffer[0]); $b1 = ord($buffer[1]);
		$opcode = $b0 & 0x0F;
		$masked = ($b1 >> 7) & 1;
		$payloadLen = $b1 & 0x7F;
		$offset = 2;
		if ($payloadLen === 126) {
			if ($len < 4) return null;
			$payloadLen = unpack('n', substr($buffer, 2, 2))[1];
			$offset = 4;
		} elseif ($payloadLen === 127) {
			if ($len < 10) return null;
			$payloadLen = unpack('J', substr($buffer, 2, 8))[1];
			$offset = 10;
		}
		// SECURITY: reject frames larger than MAX_FRAME_SIZE
		if ($payloadLen > self::MAX_FRAME_SIZE) {
			$buffer = '';
			return array('opcode' => 0x8, 'payload' => 'frame too large');
		}
		if ($masked) {
			if ($len < $offset + 4 + $payloadLen) return null;
			$mask = substr($buffer, $offset, 4);
			$offset += 4;
			$payload = '';
			$raw = substr($buffer, $offset, $payloadLen);
			for ($i = 0; $i < $payloadLen; $i++) {
				$payload .= chr(ord($raw[$i]) ^ ord($mask[$i % 4]));
			}
		} else {
			if ($len < $offset + $payloadLen) return null;
			$payload = substr($buffer, $offset, $payloadLen);
		}
		$buffer = substr($buffer, $offset + $payloadLen);
		return array('opcode' => $opcode, 'payload' => $payload);
	}

	// ── Sending ─────────────────────────────────────

	static function send($socketKey, $data)
	{
		if (!isset(self::$clients[$socketKey])) return;
		$encoded = self::encodeSend($socketKey, $data);
		self::encodeAndSend(self::$clients[$socketKey]['socket'], 0x1, $encoded);
	}

	static function broadcast($data)
	{
		foreach (self::$clients as $sk => $c) {
			$encoded = self::encodeSend($sk, $data);
			self::encodeAndSend($c['socket'], 0x1, $encoded);
		}
	}

	static function broadcastTo($channel, $data)
	{
		if (!isset(self::$channels[$channel])) return;
		foreach (self::$channels[$channel] as $sk => $_) {
			if (isset(self::$clients[$sk])) {
				$encoded = self::encodeSend($sk, $data);
				self::encodeAndSend(self::$clients[$sk]['socket'], 0x1, $encoded);
			}
		}
	}

	static function subscribe($sk, $channel, $data = array())
	{
		if (!isset(self::$channels[$channel])) self::$channels[$channel] = array();
		self::$channels[$channel][$sk] = true;
		if (isset(self::$clients[$sk])) self::$clients[$sk]['channels'][$channel] = true;
		// If a room worker exists for this channel, notify it
		self::notifyRoomJoin($channel, $sk, $data);
	}

	static function unsubscribe($sk, $channel, $data = array())
	{
		unset(self::$channels[$channel][$sk]);
		if (empty(self::$channels[$channel])) unset(self::$channels[$channel]);
		if (isset(self::$clients[$sk])) unset(self::$clients[$sk]['channels'][$channel]);
		self::notifyRoomLeave($channel, $sk, $data);
	}

	static function disconnect($sk)
	{
		if (!isset(self::$clients[$sk])) return;
		self::notifyDisconnect($sk);
		// Whoever owns the connection's state hears about its end first,
		// whichever side ended it; a failure there never keeps the socket open.
		$onClose = self::$clients[$sk]['onClose'] ?? null;
		if ($onClose) {
			self::$clients[$sk]['onClose'] = null;
			try {
				call_user_func($onClose, $sk);
			} catch (\Throwable $e) {
				fwrite(STDERR, '  websocket close handler: ' . $e->getMessage() . "\n");
			}
		}
		$w = self::$clients[$sk]['watcher'];
		if ($w) Q_Evented::cancel($w);
		foreach (self::$clients[$sk]['channels'] as $ch => $_) {
			unset(self::$channels[$ch][$sk]);
			self::notifyRoomLeave($ch, $sk);
		}
		if (is_resource(self::$clients[$sk]['socket'])) @fclose(self::$clients[$sk]['socket']);
		unset(self::$clients[$sk]);
	}

	/**
	 * Disconnect all WebSocket clients. Called during graceful shutdown.
	 * @method disconnectAll
	 * @static
	 */
	static function disconnectAll()
	{
		foreach (array_keys(self::$clients) as $sk) {
			self::disconnect($sk);
		}
	}

	/**
	 * Write every byte of $data to a non-blocking socket, or fail.
	 *
	 * fwrite() on a non-blocking stream may write fewer bytes than it was
	 * given. For a length-prefixed protocol that is not partial delivery, it
	 * is corruption: the peer reads the length we declared, takes that many
	 * bytes, and lands in the middle of our payload for every frame after it.
	 * Nothing downstream can resynchronise, so a frame must go out whole.
	 *
	 * Q_WebServer::writeAll() solves the same problem by switching the socket
	 * to blocking, which is right for a request/response worker that owns one
	 * connection. It is wrong here: broadcast() walks every client in a single
	 * process, so blocking on one unresponsive peer would hold up everyone
	 * else's frames. Instead this waits for writability with a bounded
	 * timeout and gives up rather than stalling the loop.
	 *
	 * @method writeFully
	 * @static
	 * @param {resource} $socket
	 * @param {string} $data
	 * @param {double} [$timeout=2.0] seconds to wait in total for buffer space
	 * @return {boolean} false if the socket died or stayed full past $timeout
	 */
	static function writeFully($socket, $data, $timeout = 2.0)
	{
		return Q_WebServer::writeFully($socket, $data, $timeout);
	}

	static function encodeAndSend($socket, $opcode, $payload)
	{
		$len = strlen($payload);
		$frame = chr(0x80 | $opcode);
		if ($len < 126) {
			$frame .= chr($len);
		} elseif ($len < 65536) {
			$frame .= chr(126) . pack('n', $len);
		} else {
			$frame .= chr(127) . pack('J', $len);
		}
		$frame .= $payload;

		if (self::writeFully($socket, $frame)) return true;

		// The frame did not go out whole, so this connection's stream is no
		// longer parseable by the peer. Closing it is the honest outcome: a
		// client that sees the socket drop reconnects, while one left holding
		// a desynchronised stream misreads everything we send afterwards.
		$sk = (int) $socket;
		if (isset(self::$clients[$sk])) {
			self::disconnect($sk);
		} else if (is_resource($socket)) {
			@fclose($socket);
		}
		return false;
	}

	// ── Connection worker (process-per-socket) ──────

	static function dispatchEvent($socketKey, $raw, $path = '/')
	{
		$proto = self::$clients[$socketKey]['protocol'] ?? 'json';

		if ($proto === 'socketio') {
			$msg = self::parseSocketIO($socketKey, $raw);
			if ($msg === null) return; // handled internally (ping/pong/connect)
			if (!empty($msg['_own'])) {
				// The server's own message about this connection.
				unset($msg['_own']);
				self::sendToWorker($socketKey, $msg, $path);
				return;
			}
		} else {
			// Bare WebSocket — plain JSON
			$got = json_decode($raw, true, self::MAX_DEPTH);
			if (!is_array($got)) return;
			// Ack-only response (client responding to server RPC)
			if (isset($got['ack']) && !isset($got['event'])) {
				self::handleRpcResponse($socketKey, $got['ack'], $got['data'] ?? null);
				return;
			}
			$msg = array('event' => $got['event'] ?? null, 'data' => $got['data'] ?? array());
			$ack = $got['ack'] ?? null;
			if (is_int($ack) or (is_string($ack) and strlen($ack) <= 64)) $msg['ack'] = $ack;
		}

		$event = $msg['event'];
		if (!is_string($event) or $event === '' or strlen($event) > self::MAX_EVENT_NAME) return;

		// Check if this event should go to a room worker instead
		if (isset(self::$clients[$socketKey])) {
			foreach (self::$clients[$socketKey]['channels'] as $ch => $_) {
				if (isset(self::$roomWorkers[$ch])) {
					if (!self::isRoomEvent(self::$roomWorkers[$ch]['handler'], $event)) return;
					// Forward to room worker with sender info
					$msg['_socketId'] = $socketKey;
					self::sendToRoomWorker($ch, $msg);
					return;
				}
			}
		}

		// Default: per-connection worker
		if (self::eventHandler($event) === null or !self::isLetIn($socketKey, $event)) return;
		self::sendToWorker($socketKey, $msg, $path);
	}

	/** Send a message to the connection's worker, which is started for the first one. */
	private static function sendToWorker($socketKey, $msg, $path)
	{
		if (!isset(self::$workers[$socketKey])) {
			self::spawnWorker($socketKey, $path);
		}
		if (!isset(self::$workers[$socketKey])) return;

		$json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$packet = pack('N', strlen($json)) . $json;
		// The packet is length-prefixed, so a short write desynchronises the
		// pipe for good: the worker reads our declared length and consumes the
		// start of whatever we send next. The old check caught a write of zero
		// but counted a partial one as success, which is the case that
		// actually corrupts the stream.
		if (!self::writeFully(self::$workers[$socketKey]['pipe'], $packet)) {
			self::cleanupWorker($socketKey);
			self::spawnWorker($socketKey, $path);
			if (isset(self::$workers[$socketKey])) {
				self::writeFully(self::$workers[$socketKey]['pipe'], $packet);
			}
		}
	}

	// ── Which events a message runs ─────────────────

	/** The longest name an event may have, and how deep a message may be nested. */
	const MAX_EVENT_NAME = 128;
	const MAX_DEPTH = 64;

	/** What an event's name consists of: the path of a file in handlers/. */
	const EVENT_NAME = '#^[A-Za-z0-9_\-]+(?:/[A-Za-z0-9_\-]+)*$#D';

	/** @internal events already named in the log */
	private static $said = array();

	/**
	 * The handler a visitor's event runs, or null for none.
	 *
	 * With events in Q.webserver.sockets.events (other than _connect and
	 * _disconnect) those listed there. Without, one in handlers/ of this name,
	 * unless it is there for something else (see otherUse()).
	 * @method eventHandler
	 * @static
	 * @param {string} $event
	 * @return {string|null}
	 */
	static function eventHandler($event)
	{
		// "_connect" and the like are the server's own.
		if (!is_string($event) or $event === '' or strlen($event) > self::MAX_EVENT_NAME or $event[0] === '_') return null;
		$map = self::eventMap();
		if (isset($map[$event])) return is_string($map[$event]) && $map[$event] !== '' ? $map[$event] : null;
		if (!preg_match(self::EVENT_NAME, $event) or !Q_WebServer::isAppEvent($event)) return null;
		$why = self::isMapped($map) ? 'other events are listed' : self::otherUse($event);
		if ($why === null) return $event;
		self::say($event, $why);
		return null;
	}

	private static function eventMap()
	{
		$map = Q_Config::get('Q', 'webserver', 'sockets', 'events', array());
		return is_array($map) ? $map : array();
	}

	private static function isMapped($map)
	{
		unset($map['_connect'], $map['_disconnect']);
		return (bool) $map;
	}

	/** Say once in the log that an event does not run. */
	private static function say($event, $why)
	{
		if (isset(self::$said[$event]) or count(self::$said) >= 100) return;
		self::$said[$event] = true;
		fwrite(STDERR, "  websocket: event $event not run: $why. See Q.webserver.sockets.events in docs/websocket.md\n");
	}

	/**
	 * Recommend the list at the start, where the site has handlers and none.
	 * @method recommendEvents
	 * @static
	 */
	static function recommendEvents()
	{
		if (self::isMapped(self::eventMap())) return;
		foreach (self::handlerDirs() as $dir) {
			if (!is_dir($dir)) continue;
			fwrite(STDERR, "  websocket: this site has handlers and no list of events. If visitors send events, list them in"
				. " Q.webserver.sockets.events (docs/websocket.md)\n");
			return;
		}
	}

	/** The directories handlers are looked for in; with the Platform's Q, on the include path. */
	private static function handlerDirs()
	{
		$dirs = array();
		foreach (property_exists('Q', 'paths') ? Q::$paths : explode(PATH_SEPARATOR, get_include_path()) as $base) {
			$dirs[] = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'handlers';
		}
		return $dirs;
	}

	/** Names whose functions are the same, and on some systems the files, in one spelling. */
	private static function spelling($name)
	{
		return strtolower(str_replace('-', '_', (string) $name));
	}

	/**
	 * What else a handler is there for, so that it runs as a visitor's event
	 * only when it is listed: null when there is nothing.
	 * @method otherUse
	 * @static
	 * @param {string} $name
	 * @param {boolean} [$inRoom=false] for the event of a room, which has its
	 *  folder for that
	 * @return {string|null}
	 */
	static function otherUse($name, $inRoom = false)
	{
		$dir = implode(DIRECTORY_SEPARATOR, array_slice(explode('/', $name), 0, -1));
		$name = self::spelling($name);
		if (strpos($name, 'q/') === 0) return 'it is in Q/';
		foreach (self::namedInSettings() as $what => $list) {
			if ($inRoom and $what === 'rooms') continue;
			foreach ($list as $n => $below) {
				if ($name === (string) $n or ($below and strpos($name, "$n/") === 0)) return "it is named in the settings of $what";
			}
		}
		if ($inRoom) return null;
		$parts = explode('/', $name);
		if (in_array(end($parts), array('connect', 'disconnect'), true)) return 'it is for namespaces';
		foreach (self::handlerDirs() as $base) {
			foreach (@scandir($dir === '' ? $base : $base . DIRECTORY_SEPARATOR . $dir) ?: array() as $file) {
				if (preg_match('/^(?:validate|response|get|head|post|put|delete|patch|options)\.(?:php|safe)$/iD', $file)) {
					return "$file beside it makes this the folder of a page";
				}
			}
		}
		return null;
	}

	/** Handlers the settings name for other things: what => (name => whether also those below it). */
	private static function namedInSettings()
	{
		$r = array('hooks' => array(), 'other servers' => array(), 'the scheduler' => array(), 'pages' => array(), 'rooms' => array(), 'connections' => array());
		foreach (array('handlersBeforeEvent', 'handlersAfterEvent') as $k) {
			$hooks = Q_Config::get('Q', $k, array());
			if (is_array($hooks)) array_walk_recursive($hooks, function ($h) use (&$r) {
				if (is_string($h)) $r['hooks'][self::spelling($h)] = false;
			});
		}
		foreach (array('handlersUsingRemote', 'handlersRemote') as $k) {
			foreach ((array) Q_Config::get('Q', $k, array()) as $name => $_) $r['other servers'][self::spelling($name)] = false;
		}
		foreach ((array) Q_Config::get('Q', 'scheduler', array()) as $name => $task) {
			$r['the scheduler'][self::spelling($name)] = false;
			if (is_array($task) and is_string($task['handler'] ?? null)) $r['the scheduler'][self::spelling($task['handler'])] = false;
		}
		$fallback = Q_Config::get('Q', 'webserver', 'fallback', null);
		if (is_array($fallback) and is_string($fallback['handler'] ?? null)) $r['pages'][self::spelling($fallback['handler'])] = true;
		foreach ((array) Q_Config::get('Q', 'routes', array()) as $route) {
			$route = (array) $route;
			// An event that decides whether the route is taken.
			if (is_string($route[''] ?? null)) $r['pages'][self::spelling($route[''])] = false;
			if (!is_string($route['module'] ?? null) or $route['module'] === '') continue;
			$r['pages'][self::spelling($route['module'] . (is_string($route['action'] ?? null) ? '/' . $route['action'] : ''))] = true;
		}
		foreach ((array) self::getRoomPatterns() as $room) {
			$room = (array) $room;
			if (is_string($room['handler'] ?? null) and $room['handler'] !== '') $r['rooms'][self::spelling($room['handler'])] = true;
		}
		$map = self::eventMap();
		foreach (array('_connect', '_disconnect') as $k) {
			if (is_string($map[$k] ?? null)) $r['connections'][self::spelling($map[$k])] = false;
		}
		return $r;
	}

	/**
	 * The event's name below the room's handler: "chat/message" and "message"
	 * are both "message" for "chat/room".
	 */
	private static function roomEventName($handler, $event)
	{
		$hParts = explode('/', $handler);
		$eParts = explode('/', ltrim($event, '_'));
		while (count($hParts) > 0 && count($eParts) > 1
			&& $hParts[0] === $eParts[0]) {
			array_shift($hParts);
			array_shift($eParts);
		}
		return implode('/', $eParts);
	}

	/**
	 * Whether a member's message runs this event of a room. A room's init,
	 * join, leave, tick and destroy come from the server.
	 */
	private static function isRoomEvent($handler, $event)
	{
		$short = self::roomEventName($handler, $event);
		if (!preg_match(self::EVENT_NAME, $short) or !Q_WebServer::isAppEvent("$handler/$short")) return false;
		$why = ($event[0] === '_' or in_array(self::spelling(ltrim($short, '_')), array('init', 'join', 'leave', 'tick', 'destroy', 'shutdown'), true))
			? 'in a room it comes from the server' : self::otherUse("$handler/$short", true);
		if ($why === null) return true;
		self::say("$handler/$short", $why);
		return false;
	}

	/**
	 * The handler that decides who may use a namespace, or null.
	 * The one for new connections (_connect) is not for that.
	 */
	private static function gateOf($ns)
	{
		$name = $ns === '' ? 'connect' : "$ns/connect";
		$map = self::eventMap();
		if (in_array($name, array($map['_connect'] ?? null, $map['_disconnect'] ?? null), true)) return null;
		return Q_WebServer::isAppEvent($name) ? $name : null;
	}

	/** Whether the client has been let into the namespaces the event is in, however it names them. */
	private static function isLetIn($socketKey, $event)
	{
		$parts = explode('/', $event);
		for ($i = 0; $i < count($parts); ++$i) {
			$ns = implode('/', array_slice($parts, 0, $i));
			if (!empty(self::$clients[$socketKey]['namespaces'][$ns]) or ($ns !== '' and !preg_match(self::EVENT_NAME, $ns))) continue;
			if (self::gateOf($ns) === null) continue;
			self::say($event, 'its connect.php has not let the client in');
			return false;
		}
		return true;
	}

	/**
	 * Parse a Socket.IO/Engine.IO message. Returns normalized internal
	 * format or null if the message was handled internally (ping, connect).
	 */
	static function parseSocketIO($socketKey, $raw)
	{
		if ($raw === '') return null;
		$eioType = $raw[0];

		switch ($eioType) {
			case '2': // Engine.IO ping
				self::sendRaw($socketKey, '3'); // pong
				return null;
			case '3': // Engine.IO pong
				return null;
			case '5': // Engine.IO upgrade
				return null;
			case '4': // Engine.IO message → Socket.IO packet
				break;
			default:
				return null;
		}

		// Strip Engine.IO prefix "4"
		$sio = substr($raw, 1);
		if ($sio === '' || $sio === false) return null;
		$sioType = $sio[0];
		$rest = substr($sio, 1);

		// Extract namespace from packet (before comma or ack digits)
		$ns = '';
		if (isset($rest[0]) && $rest[0] === '/') {
			$commaPos = strpos($rest, ',');
			if ($commaPos === false) return null;
			$ns = substr($rest, 1, $commaPos - 1); // strip leading /
			$rest = substr($rest, $commaPos + 1);
			// The path of a folder in handlers/, before anything is looked up.
			if ($ns !== '' and (strlen($ns) > self::MAX_EVENT_NAME or !preg_match(self::EVENT_NAME, $ns)
				or $ns[0] === '_' or strpos(strtolower("$ns/"), 'q/') === 0)) return null;
		}

		switch ($sioType) {
			case '0': // CONNECT to namespace
				$sid = base_convert(mt_rand(1000000, 9999999) . microtime(true) * 1000, 10, 36);
				$nsPrefix = $ns ? '/' . $ns . ',' : '';

				// The connect handler decides, in the connection's process. Without one: accepted.
				unset(self::$clients[$socketKey]['namespaces'][$ns]);
				$connectEvent = self::gateOf($ns);
				if ($connectEvent !== null) {
					$data = json_decode($rest, true, self::MAX_DEPTH);
					return array('event' => $connectEvent, 'data' => is_array($data) ? $data : array(),
						'_own' => true, '_ns' => $ns, '_nsConnect' => true, '_nsSid' => $sid);
				}

				// Auto-accept: send CONNECT ack
				self::sendRaw($socketKey, '40' . $nsPrefix . '{"sid":"' . $sid . '"}');
				// Store namespace membership
				if (!isset(self::$clients[$socketKey]['namespaces'])) {
					self::$clients[$socketKey]['namespaces'] = array();
				}
				self::$clients[$socketKey]['namespaces'][$ns] = true;
				return null;

			case '1': // DISCONNECT from namespace
				if (isset(self::$clients[$socketKey]['namespaces'])) {
					unset(self::$clients[$socketKey]['namespaces'][$ns]);
				}
				return array('event' => '_disconnect', 'data' => array(), '_own' => true, '_ns' => $ns);

			case '2': // EVENT (possibly with ack)
				// Extract optional ack ID (digits before JSON array)
				$ackId = null;
				$i = 0;
				while ($i < strlen($rest) && ctype_digit($rest[$i])) $i++;
				if ($i > 0) {
					$ackId = (int) substr($rest, 0, $i);
					$rest = substr($rest, $i);
				}
				$arr = json_decode($rest, true, self::MAX_DEPTH);
				if (!is_array($arr) || empty($arr)) return null;
				$eventName = array_shift($arr);
				if (!is_string($eventName)) return null;
				$data = isset($arr[0]) ? $arr[0] : array();
				// Prepend namespace to event name
				if ($ns) $eventName = $ns . '/' . $eventName;
				$msg = array('event' => $eventName, 'data' => $data);
				if ($ackId !== null) $msg['ack'] = $ackId;
				return $msg;

			case '3': // ACK (client responding to server RPC)
				$i = 0;
				while ($i < strlen($rest) && ctype_digit($rest[$i])) $i++;
				$ackId = ($i > 0) ? (int) substr($rest, 0, $i) : null;
				$rest = substr($rest, $i);
				$arr = json_decode($rest, true, self::MAX_DEPTH);
				$result = (is_array($arr) && !empty($arr)) ? $arr[0] : null;
				if ($ackId !== null) {
					self::handleRpcResponse($socketKey, $ackId, $result);
				}
				return null;

			default:
				return null;
		}
	}

	/**
	 * Send raw text frame to a WebSocket client (no JSON wrapping).
	 * Used for Socket.IO protocol frames.
	 */
	static function sendRaw($socketKey, $text)
	{
		if (!isset(self::$clients[$socketKey]['socket'])) return;
		self::encodeAndSend(self::$clients[$socketKey]['socket'], 0x1, $text);
	}

	/**
	 * Send Engine.IO ping to all Socket.IO clients.
	 * Called on a 25s timer by the parent process.
	 */
	static function pingSocketIO()
	{
		foreach (self::$clients as $sk => $c) {
			if (($c['protocol'] ?? 'json') === 'socketio') {
				self::sendRaw($sk, '2');
			}
		}
	}

	/**
	 * Send a Socket.IO ACK response: 43<ackId>[data]
	 */
	/**
	 * Send a Socket.IO ACK response: 43<ackId>[data]
	 * or bare JSON: {"ack": ackId, "data": ...}
	 */
	static function sendAck($socketKey, $ackId, $data)
	{
		$proto = self::$clients[$socketKey]['protocol'] ?? 'json';
		if ($proto === 'socketio') {
			self::sendRaw($socketKey, '43' . $ackId . json_encode(array($data), JSON_UNESCAPED_SLASHES));
		} else {
			self::send($socketKey, array('ack' => $ackId, 'data' => $data));
		}
	}

	/**
	 * Encode outgoing data for the client's protocol.
	 */
	static function encodeSend($socketKey, $data)
	{
		$proto = self::$clients[$socketKey]['protocol'] ?? 'json';

		if ($proto === 'socketio') {
			$event = $data['event'] ?? 'message';
			$payload = $data['data'] ?? $data;
			$arr = array($event, $payload);
			return '42' . json_encode($arr, JSON_UNESCAPED_SLASHES);
		}

		// Bare WebSocket — plain JSON
		return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	static function spawnWorker($socketKey, $path)
	{
		if (!function_exists('pcntl_fork')) return;

		$pf = defined('STREAM_PF_UNIX') ? STREAM_PF_UNIX : STREAM_PF_INET;
		$pair = stream_socket_pair($pf, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		if (!$pair) return;

		$pid = Q_WebServer_Fork::start(function () use ($pair, $socketKey, $path) {
			// ── CHILD: connection message loop ──
			$pipe = $pair[1];
			Q_Socket::$_pipe = $pipe;

			$socket = new Q_Socket($socketKey);

			$connectHandler = Q_Config::get('Q', 'webserver', 'sockets', 'events', '_connect', null);
			if ($connectHandler) {
				Q::event($connectHandler, array(
					'socket' => $socket, 'path' => $path,
					'event' => '_connect', 'data' => array(),
				));
				Q_Socket::flush();
			}

			while (true) {
				// Check message queue first (filled by __call when it
				// reads non-RPC messages while waiting for a response)
				if (!empty(Q_Socket::$_messageQueue)) {
					$msg = array_shift(Q_Socket::$_messageQueue);
				} else {
					$header = @fread($pipe, 4);
					if ($header === false || $header === '' || strlen($header) < 4) break;
					$len = unpack('N', $header)[1];
					if ($len <= 0 || $len > 10485760) break;
					$json = '';
					while (strlen($json) < $len) {
						$chunk = @fread($pipe, $len - strlen($json));
						if ($chunk === false || $chunk === '') break 2;
						$json .= $chunk;
					}
					$msg = json_decode($json, true);
					if (!$msg) continue;
				}

				$event = $msg['event'] ?? '';
				if ($event === '_disconnect') break;

				if (!empty($msg['_nsConnect'])) {
					// Until the handler has ended, nobody is let in.
					$ok = Q::event($event, array('socket' => $socket, 'path' => $path, 'event' => $event, 'data' => $msg['data'])) !== false;
					Q_Socket::_cmd(array('cmd' => 'namespace', 'socketId' => $socket->id, 'ns' => $msg['_ns'], 'sid' => $msg['_nsSid'], 'ok' => $ok));
					Q_Socket::flush();
					continue;
				}

				$mapped = self::eventHandler($event);
				if ($mapped === null) continue;
				Q_Socket::$_ack = isset($msg['ack']) ? $msg['ack'] : null;

				$result = null;
				$params = array(
					'socket' => $socket,
					'path'   => $path,
					'event'  => $event,
					'data'   => $msg['data'] ?? array(),
				);
				Q::event($mapped, $params, false, false, $result);

				if (Q_Socket::$_ack !== null && $result !== null) {
					Q_Socket::_cmd(array(
						'cmd' => 'ack', 'socketId' => $socket->id,
						'ackId' => Q_Socket::$_ack, 'data' => $result,
					));
				}
				Q_Socket::flush();
			}

			$disconnectHandler = Q_Config::get('Q', 'webserver', 'sockets', 'events', '_disconnect', null);
			if ($disconnectHandler) {
				Q::event($disconnectHandler, array(
					'socket' => $socket, 'event' => '_disconnect', 'data' => array(),
				));
				Q_Socket::flush();
			}
			fclose($pipe);
		}, array('keep' => array($pair[1]), 'name' => 'WebSocket worker', 'drop' => true));
		if (!$pid or $pid < 0) { fclose($pair[0]); fclose($pair[1]); return; }

		// ── PARENT ──
		fclose($pair[1]);
		stream_set_blocking($pair[0], false);
		$ipcWatcher = Q_Evented::onReadable($pair[0], function ($pipe) use ($socketKey) {
			$data = @fread($pipe, 65536);
			if ($data === false || $data === '') {
				Q_WebSocket::cleanupWorker($socketKey);
				return;
			}
			$lines = explode("\n", trim($data));
			foreach ($lines as $line) {
				if ($line === '') continue;
				$cmd = json_decode($line, true);
				if ($cmd) Q_WebSocket::executeCommand($cmd);
			}
		});
		self::$workers[$socketKey] = array(
			'pid' => $pid, 'pipe' => $pair[0], 'watcher' => $ipcWatcher,
		);
	}

	static function cleanupWorker($socketKey)
	{
		if (!isset(self::$workers[$socketKey])) return;
		$w = self::$workers[$socketKey];
		if ($w['watcher']) Q_Evented::cancel($w['watcher']);
		if (is_resource($w['pipe'])) @fclose($w['pipe']);
		if ($w['pid'] > 0 && function_exists('posix_kill')) {
			posix_kill($w['pid'], SIGTERM);
			pcntl_waitpid($w['pid'], $st, WNOHANG);
		}
		unset(self::$workers[$socketKey]);
	}

	static function notifyDisconnect($socketKey)
	{
		if (!isset(self::$workers[$socketKey])) return;
		$json = json_encode(array('event' => '_disconnect', 'data' => array()));
		$packet = pack('N', strlen($json)) . $json;
		self::writeFully(self::$workers[$socketKey]['pipe'], $packet);
		self::cleanupWorker($socketKey);
	}

	// ── Room workers (process-per-room) ─────────────

	/**
	 * Get room patterns from config. Cached.
	 * Config format:
	 *   Q.webserver.sockets.rooms.$pattern = {handler, tick?}
	 *   e.g. "game/$id" => {"handler": "game/room", "tick": 100}
	 * @method getRoomPatterns
	 * @static
	 */
	static function getRoomPatterns()
	{
		if (self::$roomPatterns !== null) return self::$roomPatterns;
		self::$roomPatterns = Q_Config::get('Q', 'webserver', 'sockets', 'rooms', array());
		return self::$roomPatterns;
	}

	/**
	 * Check if a room name matches a configured room pattern.
	 * Returns the config (handler, tick) or null.
	 * @method matchRoomPattern
	 * @static
	 */
	static function matchRoomPattern($roomName)
	{
		$patterns = self::getRoomPatterns();
		if (empty($patterns)) return null;
		$segments = explode('/', $roomName);
		foreach ($patterns as $pattern => $config) {
			$pSegments = explode('/', $pattern);
			if (count($pSegments) !== count($segments)) continue;
			$match = true;
			$params = array();
			for ($i = 0; $i < count($pSegments); $i++) {
				$ps = $pSegments[$i];
				if (isset($ps[0]) && ($ps[0] === '$' || $ps[0] === ':')) {
					$params[substr($ps, 1)] = $segments[$i];
				} elseif ($ps !== $segments[$i]) {
					$match = false;
					break;
				}
			}
			if ($match) {
				return array_merge((array) $config, array('_params' => $params, '_pattern' => $pattern));
			}
		}
		return null;
	}

	/**
	 * Spawn a room worker process.
	 * @method spawnRoomWorker
	 * @static
	 */
	static function spawnRoomWorker($roomName, $config)
	{
		if (!function_exists('pcntl_fork')) return;
		if (isset(self::$roomWorkers[$roomName])) return;

		$pf = defined('STREAM_PF_UNIX') ? STREAM_PF_UNIX : STREAM_PF_INET;
		$pair = stream_socket_pair($pf, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		if (!$pair) return;

		$handler = $config['handler'] ?? '';
		$tick = isset($config['tick']) ? (int) $config['tick'] : 0;
		$params = $config['_params'] ?? array();

		$pid = Q_WebServer_Fork::start(function () use ($pair, $handler, $tick, $roomName, $params) {
			// ── CHILD: room message loop ──
			$pipe = $pair[1];
			Q_Socket::$_pipe = $pipe;

			// Set up tick timer if configured
			$tickCallback = null;
			if ($tick > 0) {
				$tickCallback = function () use ($handler, $roomName, $params, $pipe) {
					Q_Socket::$_ack = null;
					$result = null;
					$room = new Q_Room($roomName, 0, $params);
					$p = array_merge($params, array(
						'room' => $room, 'event' => '_tick', 'data' => array(),
					));
					Q::event($handler . '/tick', $p, false, false, $result);
					Q_Socket::flush();
				};
			}

			// Fire _init event
			$result = null;
			$room = new Q_Room($roomName, 0, $params);
			Q::event($handler . '/init', array_merge($params, array(
				'room' => $room, 'event' => '_init', 'data' => array(),
			)), false, false, $result);
			Q_Socket::flush();

			// Message loop with optional tick
			stream_set_blocking($pipe, false);
			$lastTick = microtime(true);

			while (true) {
				$read = array($pipe);
				$write = $except = null;
				$timeout = $tick > 0 ? max(0.001, ($tick / 1000.0) - (microtime(true) - $lastTick)) : 1.0;
				$ready = @stream_select($read, $write, $except, (int) $timeout,
					(int) (($timeout - (int) $timeout) * 1000000));

				// Tick
				if ($tick > 0 && (microtime(true) - $lastTick) * 1000 >= $tick) {
					$lastTick = microtime(true);
					if ($tickCallback) $tickCallback();
				}

				if ($ready === false) break;
				if ($ready === 0) continue;

				// Read length-prefixed messages
				$raw = @fread($pipe, 65536);
				if ($raw === false || $raw === '') break;

				// May contain multiple messages
				$buf = $raw;
				while (strlen($buf) >= 4) {
					$len = unpack('N', substr($buf, 0, 4))[1];
					if ($len <= 0 || $len > 10485760) { $buf = ''; break; }
					if (strlen($buf) < 4 + $len) break;
					$json = substr($buf, 4, $len);
					$buf = substr($buf, 4 + $len);

					$msg = json_decode($json, true);
					if (!$msg) continue;

					$event = $msg['event'] ?? '';
					if ($event === '_shutdown') break 2;

					Q_Socket::$_ack = isset($msg['ack']) ? $msg['ack'] : null;
					$senderSocketId = $msg['_socketId'] ?? 0;

					$result = null;
					$room = new Q_Room($roomName, $senderSocketId, $params);
					$p = array_merge($params, array(
						'room'  => $room,
						'event' => $event,
						'data'  => $msg['data'] ?? array(),
					));
					// Lifecycle events: _join → handler/join
					// User events: chat/message → handler/message (strip shared prefix)
					$eventPath = $handler . '/' . self::roomEventName($handler, $event);
					Q::event($eventPath, $p, false, false, $result);

					if (Q_Socket::$_ack !== null && $result !== null) {
						Q_Socket::_cmd(array(
							'cmd' => 'ack', 'socketId' => $room->socketId,
							'ackId' => Q_Socket::$_ack, 'data' => $result,
						));
					}
					Q_Socket::flush();
				}
			}

			// Fire _destroy event
			$room = new Q_Room($roomName, 0, $params);
			Q::event($handler . '/destroy', array_merge($params, array(
				'room' => $room, 'event' => '_destroy', 'data' => array(),
			)), false, false, $result);
			Q_Socket::flush();

			fclose($pipe);
		}, array('keep' => array($pair[1]), 'name' => 'WebSocket room', 'drop' => true));
		if (!$pid or $pid < 0) { fclose($pair[0]); fclose($pair[1]); return; }

		// ── PARENT ──
		fclose($pair[1]);
		stream_set_blocking($pair[0], false);
		$ipcWatcher = Q_Evented::onReadable($pair[0], function ($pipe) use ($roomName) {
			$data = @fread($pipe, 65536);
			if ($data === false || $data === '') {
				Q_WebSocket::cleanupRoomWorker($roomName);
				return;
			}
			$lines = explode("\n", trim($data));
			foreach ($lines as $line) {
				if ($line === '') continue;
				$cmd = json_decode($line, true);
				if ($cmd) Q_WebSocket::executeCommand($cmd);
			}
		});
		self::$roomWorkers[$roomName] = array(
			'handler' => $handler,
			'pid' => $pid, 'pipe' => $pair[0], 'watcher' => $ipcWatcher,
			'members' => array(),
		);
	}

	/**
	 * Send a message to a room worker.
	 * @method sendToRoomWorker
	 * @static
	 */
	static function sendToRoomWorker($roomName, $msg)
	{
		if (!isset(self::$roomWorkers[$roomName])) return;
		$json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$packet = pack('N', strlen($json)) . $json;
		self::writeFully(self::$roomWorkers[$roomName]['pipe'], $packet);
	}

	/**
	 * Notify room worker when a socket joins.
	 * @method notifyRoomJoin
	 * @static
	 */
	static function notifyRoomJoin($channel, $socketKey, $data = array())
	{
		$config = self::matchRoomPattern($channel);
		if (!$config) return;

		// Cluster: check if this server is the leader for this room.
		// If not, tell the client to reconnect to the leader.
		if (class_exists('Q_WebServer_Cluster', false)
		&& Q_WebServer_Cluster::isActive()
		&& !Q_WebServer_Cluster::isLeaderFor($channel)) {
			$leaderWs = Q_WebServer_Cluster::leaderWebSocketUrl($channel);
			if ($leaderWs && isset(self::$sockets[$socketKey])) {
				// Send a redirect event to the client
				self::$sockets[$socketKey]->reply(array(
					'event' => '_redirect',
					'data' => array(
						'url' => $leaderWs,
						'room' => $channel,
						'reason' => 'leader',
					),
				));
				return;
			}
		}

		// Spawn room worker if not running
		if (!isset(self::$roomWorkers[$channel])) {
			self::spawnRoomWorker($channel, $config);
		}
		if (!isset(self::$roomWorkers[$channel])) return;

		self::$roomWorkers[$channel]['members'][$socketKey] = true;
		self::sendToRoomWorker($channel, array(
			'event' => '_join', 'data' => $data,
			'_socketId' => $socketKey,
		));
	}

	/**
	 * Notify room worker when a socket leaves.
	 * @method notifyRoomLeave
	 * @static
	 */
	static function notifyRoomLeave($channel, $socketKey, $data = array())
	{
		if (!isset(self::$roomWorkers[$channel])) return;
		unset(self::$roomWorkers[$channel]['members'][$socketKey]);

		self::sendToRoomWorker($channel, array(
			'event' => '_leave', 'data' => $data,
			'_socketId' => $socketKey,
		));

		// Shut down room if empty
		if (empty(self::$roomWorkers[$channel]['members'])) {
			self::sendToRoomWorker($channel, array(
				'event' => '_shutdown', 'data' => array(),
			));
			self::cleanupRoomWorker($channel);
		}
	}

	/**
	 * Clean up a room worker.
	 * @method cleanupRoomWorker
	 * @static
	 */
	static function cleanupRoomWorker($roomName)
	{
		if (!isset(self::$roomWorkers[$roomName])) return;
		$w = self::$roomWorkers[$roomName];
		if ($w['watcher']) Q_Evented::cancel($w['watcher']);
		if (is_resource($w['pipe'])) @fclose($w['pipe']);
		if ($w['pid'] > 0 && function_exists('posix_kill')) {
			posix_kill($w['pid'], SIGTERM);
			pcntl_waitpid($w['pid'], $st, WNOHANG);
		}
		unset(self::$roomWorkers[$roomName]);
	}

	// ── In-process fallback (Windows) ───────────────

	static function dispatchEventInProcess($eventName, $params, $socketKey, $ack)
	{
		Q_Socket::$_directMode = true;
		Q_Socket::$_ack = $ack;
		$socket = new Q_Socket($socketKey);
		$params['socket'] = $socket;
		$result = null;
		Q::event($eventName, $params, false, false, $result);
		if ($ack !== null && $result !== null) {
			self::send($socketKey, array('ack' => $ack, 'data' => $result));
		}
		Q_Socket::$_directMode = false;
	}

	// ── IPC command execution ───────────────────────

	static function clientCount()
	{
		return count(self::$clients);
	}

	static function executeCommand($cmd)
	{
		switch ($cmd['cmd'] ?? '') {
			case 'send':
				self::send($cmd['socketId'], $cmd['data']);
				break;
			case 'broadcast':
				self::broadcastTo($cmd['room'], $cmd['data']);
				break;
			case 'broadcastAll':
				self::broadcast($cmd['data']);
				break;
			case 'join':
				self::subscribe($cmd['socketId'], $cmd['room'], $cmd['data'] ?? array());
				break;
			case 'leave':
				self::unsubscribe($cmd['socketId'], $cmd['room'], $cmd['data'] ?? array());
				break;
			case 'ack':
				self::sendAck($cmd['socketId'], $cmd['ackId'], $cmd['data']);
				break;
			case 'disconnect':
				self::disconnect($cmd['socketId']);
				break;
			case 'rpc':
				self::handleRpc($cmd);
				break;
			case 'namespace':
				if (!isset(self::$clients[$cmd['socketId']])) break;
				$to = $cmd['ns'] === '' ? '' : '/' . $cmd['ns'] . ',';
				if ($cmd['ok']) self::$clients[$cmd['socketId']]['namespaces'][$cmd['ns']] = true;
				self::sendRaw($cmd['socketId'], $cmd['ok'] ? '40' . $to . json_encode(array('sid' => $cmd['sid']))
					: '44' . $to . '{"message":"Not allowed"}');
				break;
		}
	}

	// ── Server→Client RPC ───────────────────────────

	/** @internal Maps rpcAckId → ['pipe' => resource, 'rpcId' => int] */
	static $pendingRpc = array();
	/** @internal Counter for server→client ack IDs */
	static $rpcAckCounter = 0;

	/**
	 * Handle an RPC request from a child process.
	 * Sends the method call to the client with an ack ID, then routes
	 * the client's ack response back to the child's IPC pipe.
	 */
	static function handleRpc($cmd)
	{
		$socketKey = $cmd['socketId'];
		$method = $cmd['method'];
		$data = $cmd['data'] ?? array();
		$rpcId = $cmd['rpcId'];

		// Generate a unique ack ID for server→client
		$ackId = ++self::$rpcAckCounter;

		// Find which child pipe to route the response back to
		$childPipe = null;
		if (isset(self::$workers[$socketKey])) {
			$childPipe = self::$workers[$socketKey]['pipe'];
		}
		if (!$childPipe) return;

		// Store mapping so we can route the ack response back
		self::$pendingRpc[$ackId] = array(
			'pipe' => $childPipe,
			'rpcId' => $rpcId,
			'socketId' => $socketKey,
		);

		// Send RPC call to client with ack ID
		$proto = self::$clients[$socketKey]['protocol'] ?? 'json';
		if ($proto === 'socketio') {
			// Socket.IO: 42<ackId>["method", data]
			$payload = '42' . $ackId . json_encode(array($method, $data), JSON_UNESCAPED_SLASHES);
			self::sendRaw($socketKey, $payload);
		} else {
			// Bare: {"event":"method", "data":..., "ack": ackId}
			self::send($socketKey, array('event' => $method, 'data' => $data, 'ack' => $ackId));
		}
	}

	/**
	 * Route an ack response from a client back to the child that
	 * initiated the RPC call.
	 * @return boolean True if this was an RPC ack and was handled
	 */
	static function handleRpcResponse($socketKey, $ackId, $result)
	{
		if (!is_int($ackId) and !(is_string($ackId) and ctype_digit($ackId))) return false;
		// From the client that was asked, not another one.
		if (!isset(self::$pendingRpc[$ackId]) or self::$pendingRpc[$ackId]['socketId'] !== $socketKey) return false;

		$pending = self::$pendingRpc[$ackId];
		unset(self::$pendingRpc[$ackId]);

		// Send response back to child via IPC pipe
		$response = json_encode(array(
			'_rpc' => $pending['rpcId'],
			'result' => $result,
		), JSON_UNESCAPED_SLASHES);
		$packet = pack('N', strlen($response)) . $response;
		self::writeFully($pending['pipe'], $packet);
		return true;
	}
}
