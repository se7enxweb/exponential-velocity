<?php

/**
 * One HTTP/2 connection (RFC 9113).
 *
 * Holds everything that is per-connection -- the two HPACK contexts, the
 * settings each side declared, the flow-control windows and the open streams
 * -- and turns a stream of frames into whole requests. It does not know how a
 * request is answered: it calls a handler with a request array and is given a
 * response array back, which is what lets the same connection sit in front of
 * the worker pool, the fork path or an in-process handler without knowing
 * which.
 *
 * Deliberately not implemented, and not silently ignored either:
 *
 *   PUSH_PROMISE   this side never pushes, and says so in SETTINGS. A client
 *                  that sends one gets PROTOCOL_ERROR, as the RFC requires.
 *   PRIORITY       accepted and discarded. The scheduling advice it carries is
 *                  optional, widely ignored, and deprecated in RFC 9113.
 *
 * @module Q
 */
class Q_WebServer_Http2_Connection
{
	/** @var resource the client socket */
	public $socket;

	/** @var string bytes read but not yet consumed */
	protected $buffer = '';

	/** @var boolean whether the connection preface has been seen */
	protected $prefaceSeen = false;

	/** @var Q_WebServer_Http2_Hpack decoding context, fed by the peer */
	public $inbound;

	/** @var Q_WebServer_Http2_Hpack encoding context, ours */
	public $outbound;

	/** @var array stream id => state */
	public $streams = array();

	/**
	 * Bytes written but not yet accepted by the socket.
	 *
	 * @property $outBuffer
	 * @type {string}
	 */
	public $outBuffer = '';

	/**
	 * Resource limits, and why each one exists.
	 *
	 * An HTTP/2 connection lets one peer ask a server to hold state on its
	 * behalf: open streams, a header block being assembled, a body being
	 * received, bytes queued to send. Every one of those is unbounded unless
	 * something bounds it, and a peer that never finishes what it starts turns
	 * each into a way to exhaust the process. None of them require an
	 * authenticated user or a malformed frame; they are ordinary protocol use,
	 * taken to excess.
	 *
	 * Each is overridable under Q.web.http2.limits, because the right value
	 * depends on what the application does -- an installation accepting large
	 * uploads needs a larger body cap than one serving pages.
	 *
	 * @property $limits
	 * @type {array}
	 */
	public $limits = array(
		// Streams open at once. We already advertise 128 in SETTINGS and never
		// enforced it, which is the part that matters: a peer is entitled to
		// believe an advertised limit is real.
		'concurrentStreams' => 128,

		// Total header block for one request, across CONTINUATION frames.
		// Unbounded, a peer sends CONTINUATION forever and the block grows
		// until the process dies -- with no request ever completing, so
		// nothing logs it. This is CVE-2024-27316 in Apache and was the same
		// shape in several other servers the same week.
		'headerListSize' => 65536,

		// One request body. Generous, because uploads are a legitimate use.
		'bodySize' => 67108864,

		// Undecoded inbound bytes. A peer can otherwise announce frames it
		// never completes and make us hold the fragments.
		'readBuffer' => 4194304,

		// Bytes queued for a peer that is not reading them. This is the
		// write-side slowloris, and it arrived with the output buffer that
		// fixed truncation: what will not fit in the socket waits in memory,
		// and a peer that simply stops reading makes it grow without end.
		'writeBuffer' => 8388608,

		// Streams reset without being answered. Opening a stream costs real
		// work; cancelling it immediately and opening another costs the peer
		// almost nothing. That asymmetry is CVE-2023-44487, and the defence is
		// to notice the ratio rather than the rate.
		'resetStreams' => 256,

		// Frames that oblige us to write something back: PING wants a PONG,
		// SETTINGS wants an ACK. Cheap to send, not free to answer.
		'reflexFrames' => 1000,

		// Seconds a connection may sit with nothing happening on it.
		'idleSeconds' => 120,
	);

	/**
	 * The largest request body the application accepts, in bytes; 0 for no
	 * limit other than limits['bodySize']. The server sets it from
	 * post_max_size, as HTTP/1.1 already applied it.
	 *
	 * A body over it is answered 413 on its own stream, which is then reset
	 * with NO_ERROR so the client stops sending (RFC 9113 section 8.1); the
	 * connection and every other stream on it carry on. Without it a body
	 * over post_max_size was held whole and handed to a worker, and came back
	 * a 502.
	 *
	 * @property $maxRequestBody
	 * @type {integer}
	 */
	public $maxRequestBody = 0;

	/** @var integer Streams opened on this connection, ever. */
	public $streamsOpened = 0;

	/** @var integer Streams reset by the peer before we answered them. */
	public $streamsReset = 0;

	/** @var integer PING and SETTINGS frames answered. */
	public $reflexFrames = 0;

	/** @var float When something last arrived, for the idle sweep. */
	public $lastActivity = 0;

	/**
	 * Watcher id while waiting for the socket to become writable, else null.
	 *
	 * @property $writeWatcher
	 * @type {mixed}
	 */
	protected $writeWatcher = null;

	/** @var integer the highest stream id the peer has opened */
	public $lastStream = 0;

	/** @var integer connection-level flow-control window for sending */
	public $sendWindow = 65535;

	/** @var integer what a newly opened stream may send, from the peer's SETTINGS */
	public $initialSendWindow = 65535;

	/** @var integer the largest frame the peer will accept */
	public $maxFrameSize = 16384;

	/** @var boolean set once GOAWAY has been sent */
	public $closed = false;

	/**
	 * @var integer|null the last stream a graceful GOAWAY promised to answer
	 *   (goawayGraceful()); null until one is sent
	 */
	public $goawayLast = null;

	/** @var callable given a request array, returns a response array */
	public $handler;

	/**
	 * @method __construct
	 * @param {resource} $socket
	 * @param {callable} $handler
	 */
	function __construct($socket, $handler)
	{
		if (!class_exists('Q_WebServer_Body')) require_once dirname(__DIR__) . '/Body.php';
		$this->socket = $socket;
		$this->handler = $handler;
		$this->inbound = new Q_WebServer_Http2_Hpack();
		$this->outbound = new Q_WebServer_Http2_Hpack();
	}

	/**
	 * Announce what this side accepts. Sent as soon as the connection opens,
	 * before anything is read, which is what the RFC requires.
	 *
	 * Push is refused explicitly rather than left at its default, because a
	 * client is entitled to assume the default otherwise and this server has
	 * no way to honour a promise.
	 *
	 * @method start
	 */
	function start()
	{
		// Limits may be tuned per installation, but never switched off: a
		// value of 0 or less would mean "unbounded", which is the state this
		// exists to leave behind.
		if (class_exists('Q_Config')) {
			foreach ($this->limits as $name => $default) {
				$configured = Q_Config::get('Q', 'web', 'http2', 'limits', $name, null);
				if (is_numeric($configured) and (int) $configured > 0) {
					$this->limits[$name] = (int) $configured;
				}
			}
		}
		$this->lastActivity = microtime(true);

		$this->write(Q_WebServer_Http2_Frame::build(
			Q_WebServer_Http2_Frame::SETTINGS, 0, 0,
			Q_WebServer_Http2_Frame::buildSettings(array(
				Q_WebServer_Http2_Frame::SETTINGS_ENABLE_PUSH => 0,
				Q_WebServer_Http2_Frame::SETTINGS_MAX_CONCURRENT_STREAMS => $this->limits['concurrentStreams'],
				Q_WebServer_Http2_Frame::SETTINGS_INITIAL_WINDOW_SIZE => 1048576,
				Q_WebServer_Http2_Frame::SETTINGS_MAX_FRAME_SIZE => 16384,
			))
		));

		// Raise the connection window from its 65535 default so a client
		// uploading a body does not stall after the first 64KB waiting for
		// this side to say more is welcome.
		$this->write(Q_WebServer_Http2_Frame::build(
			Q_WebServer_Http2_Frame::WINDOW_UPDATE, 0, 0,
			Q_WebServer_Http2_Frame::uint32(1048576 - 65535)
		));
	}

	/**
	 * Take bytes off the socket and act on every whole frame in them.
	 *
	 * @method feed
	 * @param {string} $data
	 * @return {boolean} false once the connection should be closed
	 */
	function feed($data)
	{
		$this->buffer .= $data;
		$this->lastActivity = microtime(true);

		// Undecoded bytes are bytes a peer has made us hold. A frame header
		// announces a length, and until that many bytes arrive the fragment
		// waits here; a peer that announces and dawdles, or simply streams
		// faster than we parse, otherwise grows this without end.
		if (strlen($this->buffer) > $this->limits['readBuffer']) {
			$this->goaway(Q_WebServer_Http2_Frame::ENHANCE_YOUR_CALM);
			return false;
		}

		if (!$this->prefaceSeen) {
			$len = strlen(Q_WebServer_Http2_Frame::PREFACE);
			if (strlen($this->buffer) < $len) return true;
			if (strncmp($this->buffer, Q_WebServer_Http2_Frame::PREFACE, $len) !== 0) {
				// Not HTTP/2 after all. Nothing to say in a protocol the peer
				// is not speaking, so just close.
				return false;
			}
			$this->buffer = substr($this->buffer, $len);
			$this->prefaceSeen = true;
		}

		while (($frame = Q_WebServer_Http2_Frame::read($this->buffer)) !== null) {
			if (!$this->handle($frame)) return false;
			if ($this->closed) return false;
		}
		if ($this->room) {
			$this->room = false;
			$this->sendMore();
		}

		return true;
	}

	/**
	 * Whether a WINDOW_UPDATE has made room that is not used yet. feed() uses
	 * it once, after all the frames that have arrived: a frame sent for each
	 * of them is as small as that room was, its own WINDOW_UPDATE is as small
	 * again, and the frames of a client with many downloads only ever shrank.
	 */
	protected $room = false;

	/** The largest a flow-control window may be (RFC 9113, 6.9.1). */
	const MAX_WINDOW = 0x7fffffff;

	/**
	 * The peer's SETTINGS_INITIAL_WINDOW_SIZE: for the streams it opens from
	 * now on, and by the difference for those that are open (RFC 9113,
	 * 6.9.2). A window may become negative by it, and then nothing is sent on
	 * that stream until WINDOW_UPDATEs have brought it above zero again.
	 *
	 * @method resizeWindows
	 * @param {integer} $size
	 * @return {boolean} false when it, or the window of an open stream, would be too large
	 */
	protected function resizeWindows($size)
	{
		// Above 2^31-1 it is read as a negative number where PHP has 32 bits.
		if ($size < 0 or $size > self::MAX_WINDOW) return false;
		$by = $size - $this->initialSendWindow;
		foreach ($this->streams as $s) {
			if ($by > self::MAX_WINDOW - $s['sendWindow']) return false;
		}
		foreach ($this->streams as $id => $s) $this->streams[$id]['sendWindow'] += $by;
		$this->initialSendWindow = $size;
		if ($by > 0) $this->room = true;   // feed() sends what waited for it
		return true;
	}

	/**
	 * Act on one frame.
	 *
	 * @method handle
	 * @param {array} $frame
	 * @return {boolean}
	 */
	protected function handle($frame)
	{
		$F = 'Q_WebServer_Http2_Frame';
		$type = $frame['type'];
		$stream = $frame['stream'];
		$length = strlen($frame['payload']);

		// ── What the RFC fixes exactly ──────────────────────────
		//
		// These are the checks it words as MUST, and they are here rather than
		// in each case below because a peer that gets one of them wrong is not
		// making a request we should try to understand. An unknown frame type
		// is deliberately not among them: section 4.1 requires those to be
		// discarded, since that is how the protocol is extended, and the
		// switch below already ignores them.

		// 4.2. A frame larger than the size we advertised. Accepting it means
		// buffering whatever a peer felt like sending.
		if ($length > $this->maxFrameSize
			and $type !== $F::HEADERS and $type !== $F::CONTINUATION) {
			$this->goaway($F::FRAME_SIZE_ERROR);
			return false;
		}

		// 6.1. DATA always belongs to a stream. Stream 0 is the connection,
		// which has no body.
		if ($type === $F::DATA and $stream === 0) {
			$this->goaway($F::PROTOCOL_ERROR);
			return false;
		}

		// 6.5. SETTINGS carries whole six-octet entries and nothing else, and
		// an acknowledgement has nothing to say.
		if ($type === $F::SETTINGS) {
			if ($frame['flags'] & $F::FLAG_ACK) {
				if ($length !== 0) {
					$this->goaway($F::FRAME_SIZE_ERROR);
					return false;
				}
			} else if ($length % 6 !== 0) {
				$this->goaway($F::FRAME_SIZE_ERROR);
				return false;
			}
			if ($stream !== 0) {
				$this->goaway($F::PROTOCOL_ERROR);
				return false;
			}
		}

		// 6.7. PING is eight octets, always, and belongs to the connection.
		if ($type === $F::PING) {
			if ($length !== 8) {
				$this->goaway($F::FRAME_SIZE_ERROR);
				return false;
			}
			if ($stream !== 0) {
				$this->goaway($F::PROTOCOL_ERROR);
				return false;
			}
		}

		// 6.9. An increment of zero advances nothing, so a peer sending one is
		// not doing what it believes it is doing.
		if ($type === $F::WINDOW_UPDATE) {
			if ($length !== 4) {
				$this->goaway($F::FRAME_SIZE_ERROR);
				return false;
			}
			$bits = unpack('N', $frame['payload']);
			if ((reset($bits) & 0x7fffffff) === 0) {
				$this->goaway($F::PROTOCOL_ERROR);
				return false;
			}
		}

		// 6.4 and 6.8: RST_STREAM is four octets, GOAWAY at least eight.
		if ($type === $F::RST_STREAM and $length !== 4) {
			$this->goaway($F::FRAME_SIZE_ERROR);
			return false;
		}
		if ($type === $F::GOAWAY and $length < 8) {
			$this->goaway($F::FRAME_SIZE_ERROR);
			return false;
		}

		switch ($type) {

		case $F::SETTINGS:
			if ($frame['flags'] & $F::FLAG_ACK) return true;
			$settings = $F::parseSettings($frame['payload']);
			if (isset($settings[$F::SETTINGS_HEADER_TABLE_SIZE])) {
				$this->outbound->resize($settings[$F::SETTINGS_HEADER_TABLE_SIZE]);
			}
			if (isset($settings[$F::SETTINGS_INITIAL_WINDOW_SIZE])) {
				if (!$this->resizeWindows($settings[$F::SETTINGS_INITIAL_WINDOW_SIZE])) {
					$this->goaway($F::FLOW_CONTROL_ERROR);
					return false;
				}
			}
			if (isset($settings[$F::SETTINGS_MAX_FRAME_SIZE])) {
				$this->maxFrameSize = $settings[$F::SETTINGS_MAX_FRAME_SIZE];
			}
			if (!$this->reflex()) return false;
			$this->write($F::build($F::SETTINGS, $F::FLAG_ACK, 0));
			return true;

		case $F::PING:
			if ($frame['flags'] & $F::FLAG_ACK) return true;
			if (!$this->reflex()) return false;
			// The payload must come back unchanged.
			$this->write($F::build($F::PING, $F::FLAG_ACK, 0, $frame['payload']));
			return true;

		case $F::WINDOW_UPDATE:
			if (strlen($frame['payload']) < 4) return true;
			$increment = $F::readUint31($frame['payload']);
			if ($stream === 0) {
				// Room on the connection may unblock any stream.
				if ($increment > self::MAX_WINDOW - $this->sendWindow) {
					$this->goaway($F::FLOW_CONTROL_ERROR);
					return false;
				}
				$this->sendWindow += $increment;
				$this->room = true;
			} elseif (isset($this->streams[$stream])) {
				if ($increment > self::MAX_WINDOW - $this->streams[$stream]['sendWindow']) {
					$this->streamReset($stream, $F::FLOW_CONTROL_ERROR);
					$this->cancelled($stream);
					return true;
				}
				$this->streams[$stream]['sendWindow'] += $increment;
				$this->room = true;
			}
			return true;

		case $F::RST_STREAM:
			// Opening a stream costs this process real work; cancelling it
			// costs the peer three bytes of payload. A peer that opens and
			// immediately resets, over and over, extracts work at a rate no
			// concurrency limit notices, because nothing is ever concurrent.
			//
			// The shape that matters is the RATIO: an attack cancels nearly
			// every stream it opens; a browser cancels a fraction -- whatever
			// was still in flight when the visitor reloaded or navigated
			// away. This counted resets alone, over the connection's whole
			// life, so a browser reusing one connection across a few reloads
			// of a page with a hundred assets passed 256, got GOAWAY, and
			// every image and script still loading was aborted: an admin
			// page without its header or sub-items in Firefox, a page or two
			// after every sign-in. Refused now only past the count AND when
			// most streams opened here were reset.
			if (isset($this->streams[$stream])) {
				++$this->streamsReset;
				if ($this->streamsReset > $this->limits['resetStreams']
					and $this->streamsReset * 2 > $this->streamsOpened) {
					$this->goaway($F::ENHANCE_YOUR_CALM);
					return false;
				}
			}
			unset($this->streams[$stream]);
			$this->cancelled($stream);
			return true;

		case $F::GOAWAY:
			return false;

		case $F::PRIORITY:
			// Advisory, and deprecated. Accepted so the peer is not told it
			// did something wrong, and then ignored.
			return true;

		case $F::PUSH_PROMISE:
			// A client must never send one.
			$this->goaway($F::PROTOCOL_ERROR);
			return false;

		case $F::HEADERS:
			return $this->onHeaders($frame);

		case $F::CONTINUATION:
			if (!isset($this->streams[$stream])) return true;
			$this->streams[$stream]['headerBlock'] .= $frame['payload'];

			// CONTINUATION frames may follow a header block indefinitely, and
			// a peer that never sets END_HEADERS makes the block grow until
			// the process dies -- without ever completing a request, so
			// nothing in an access log shows it happening.
			if (strlen($this->streams[$stream]['headerBlock'])
				> $this->limits['headerListSize']
			) {
				$this->goaway(Q_WebServer_Http2_Frame::ENHANCE_YOUR_CALM);
				return false;
			}
			if ($frame['flags'] & $F::FLAG_END_HEADERS) {
				return $this->endHeaders($stream);
			}
			return true;

		case $F::DATA:
			return $this->onData($frame);

		default:
			// An unknown frame type must be ignored, not treated as an error.
			return true;
		}
	}

	/**
	 * A HEADERS frame opens a stream and may complete a request on its own.
	 *
	 * @method onHeaders
	 * @param {array} $frame
	 * @return {boolean}
	 */
	protected function onHeaders($frame)
	{
		$F = 'Q_WebServer_Http2_Frame';
		$stream = $frame['stream'];

		if ($stream === 0 or ($stream % 2) === 0) {
			// Streams a client opens are odd and non-zero.
			$this->goaway($F::PROTOCOL_ERROR);
			return false;
		}

		$payload = $F::unpad($frame['payload'], $frame['flags']);
		if ($payload === null) {
			$this->goaway($F::PROTOCOL_ERROR);
			return false;
		}

		// A priority section, if present, sits in front of the header block.
		if ($frame['flags'] & $F::FLAG_PRIORITY) {
			if (strlen($payload) < 5) {
				$this->goaway($F::PROTOCOL_ERROR);
				return false;
			}
			$payload = substr($payload, 5);
		}

		if ($stream > $this->lastStream) $this->lastStream = $stream;

		// The advertised concurrency limit, actually applied.
		//
		// SETTINGS has always told the peer 128 and nothing counted, so a peer
		// that believed us was the only thing keeping the number down. Each
		// open stream holds a header block, a body and a send queue.
		//
		// REFUSED_STREAM would be the courteous answer, but this connection
		// has already exceeded what it was told; the peer is not listening to
		// SETTINGS, so there is nothing to be gained by a per-stream refusal.
		$open = 0;
		foreach ($this->streams as $each) {
			if (empty($each['finished'])) ++$open;
		}
		if ($open >= $this->limits['concurrentStreams']) {
			$this->goaway(Q_WebServer_Http2_Frame::ENHANCE_YOUR_CALM);
			return false;
		}

		++$this->streamsOpened;

		$this->streams[$stream] = array(
			'headerBlock' => $payload,
			// Q_WebServer_Body, while a body is arriving
			'body'        => null,
			'sendWindow'  => $this->initialSendWindow,
			'endStream'   => (bool) ($frame['flags'] & $F::FLAG_END_STREAM),
			'headers'     => null,
			// What the client will accept, kept so the response can be
			// compressed. HTTP/2 compresses headers for you and does nothing
			// at all about bodies: a response that is 9KB gzipped over
			// HTTP/1.1 goes out as 77KB here unless this is honoured.
			'accept'      => '',
			// Body still to send, and whether the end has been written. A
			// flow-control window can run out mid-body; what is left waits
			// here for the WINDOW_UPDATE that makes room.
			'pending'     => '',
			'finished'    => false,
		);

		if ($frame['flags'] & $F::FLAG_END_HEADERS) {
			return $this->endHeaders($stream);
		}

		// Otherwise CONTINUATION frames follow.
		return true;
	}

	/**
	 * The header block for a stream is complete: decode it, and dispatch if
	 * the request has no body.
	 *
	 * @method endHeaders
	 * @param {integer} $stream
	 * @return {boolean}
	 */
	protected function endHeaders($stream)
	{
		$F = 'Q_WebServer_Http2_Frame';

		// A header block that will not decode is a connection error, not a
		// stream error: HPACK keeps a dynamic table shared by every block on
		// the connection, so once one block has been misread the table is
		// wrong and every block after it decodes to something the peer never
		// sent. RFC 7541 says COMPRESSION_ERROR and close, and that is the
		// only safe answer.
		try {
			$list = $this->inbound->decode($this->streams[$stream]['headerBlock']);
		} catch (Exception $e) {
			$this->goaway($F::COMPRESSION_ERROR);
			return false;
		}
		$this->streams[$stream]['headers'] = $list;
		$this->streams[$stream]['headerBlock'] = '';

		// Opened after a graceful GOAWAY, which named the last stream that
		// will be answered: refused, unprocessed, so the client sends it again
		// on a new connection (RFC 9113 section 6.8). Decoded first all the
		// same, because the header table is shared by every block.
		if ($this->goawayLast !== null and $stream > $this->goawayLast) {
			unset($this->streams[$stream]);
			$this->write($F::build($F::RST_STREAM, 0, $stream, $F::uint32(0x7)));   // REFUSED_STREAM
			return true;
		}

		if ($this->streams[$stream]['endStream']) {
			return $this->dispatch($stream);
		}
		// A body announced larger than the application accepts is refused
		// before any of it is kept.
		foreach ((array) $list as $pair) {
			if ($pair[0] !== 'content-length' or !ctype_digit((string) $pair[1])) continue;
			$status = $this->judgeBody((int) $pair[1], (int) $pair[1]);
			if ($status) return $this->refuseBody($stream, $status);
		}
		// From here the sender's time runs (slowBodies()).
		$this->streams[$stream]['body'] = new Q_WebServer_Body();
		return true;
	}

	/**
	 * Refuse the bodies whose sender's time is up (Q_WebServer_Body::timeLeft()):
	 * 408 on that stream, and its share of the total is free. The other
	 * streams of the connection carry on. Asked by the event loop, as for
	 * isIdle().
	 *
	 * @method slowBodies
	 * @param {float} $now
	 * @return {integer} how many
	 */
	function slowBodies($now)
	{
		$n = 0;
		foreach ($this->streams as $id => $each) {
			if (empty($each['body']) or $each['body']->timeLeft($now) > 0) continue;
			++$n;
			$this->refuseBody($id, 408);
		}
		return $n;
	}

	/**
	 * Whether a body of $size bytes can be taken, $more of them new: 0, or
	 * the status to refuse it with.
	 *
	 * @method judgeBody
	 * @param {integer} $size
	 * @param {integer} $more
	 * @return {integer}
	 */
	protected function judgeBody($size, $more)
	{
		if ($this->maxRequestBody > 0 and $size > $this->maxRequestBody) return 413;
		return Q_WebServer_Body::judge($size, $more);
	}

	/**
	 * Answer a stream whose body is too large with 413, and ask the client to
	 * stop sending it: RST_STREAM with NO_ERROR once the answer is out, as
	 * RFC 9113 section 8.1 describes for a response sent before the request
	 * is complete. Only this stream ends; the connection carries on.
	 *
	 * 503 in its place when the body would fit, but not beside all the others
	 * the server holds just now (Q_WebServer_Body).
	 *
	 * @method refuseBody
	 * @param {integer} $stream
	 * @param {integer} [$status=413] or 503, or 408 for a sender that is too slow
	 * @return {boolean}
	 */
	protected function refuseBody($stream, $status = 413)
	{
		$this->streams[$stream]['refused'] = true;
		$this->streams[$stream]['body'] = null;
		$this->streams[$stream]['resetWhenSent'] = true;
		$this->respond($stream, array(
			'status' => $status,
			'headers' => array('content-type' => 'text/plain; charset=utf-8')
				+ ($status === 503 ? array('retry-after' => '5') : array()),
			'body' => $status === 503 ? 'Service Unavailable'
				: ($status === 408 ? 'Request Timeout' : 'Payload Too Large'),
		));
		return true;
	}

	/**
	 * Credit the connection's receive window for DATA that is not kept -- a
	 * stream already answered, reset or refused. Those bytes still count
	 * against the connection window (RFC 9113 section 6.9), and without the
	 * credit a connection that had discarded enough of them stopped
	 * receiving anything at all.
	 *
	 * @method creditDiscarded
	 * @param {array} $frame
	 */
	protected function creditDiscarded($frame)
	{
		$F = 'Q_WebServer_Http2_Frame';
		$size = strlen($frame['payload']);
		if ($size) {
			$this->write($F::build($F::WINDOW_UPDATE, 0, 0, $F::uint32($size)));
		}
	}

	/**
	 * Body bytes for a stream.
	 *
	 * @method onData
	 * @param {array} $frame
	 * @return {boolean}
	 */
	protected function onData($frame)
	{
		$F = 'Q_WebServer_Http2_Frame';
		$stream = $frame['stream'];
		if (!isset($this->streams[$stream]) or !empty($this->streams[$stream]['refused'])) {
			$this->creditDiscarded($frame);
			return true;
		}

		$payload = $F::unpad($frame['payload'], $frame['flags']);
		if ($payload === null) {
			$this->goaway($F::PROTOCOL_ERROR);
			return false;
		}

		$body = $this->streams[$stream]['body'];
		if (!$body) {
			// DATA after the end of the stream, or before its headers are
			// complete (RFC 9113 section 5.1).
			unset($body);
			$this->goaway($F::PROTOCOL_ERROR);
			return false;
		}

		// Over the application's limit -- a body sent without a
		// content-length, or longer than it said -- or more than there is
		// room for: refused on this stream.
		$status = $this->judgeBody($body->size + strlen($payload), strlen($payload));
		if (!$status and !$body->append($payload)) $status = 503;
		if ($status) {
			unset($body);
			$this->creditDiscarded($frame);
			return $this->refuseBody($stream, $status);
		}

		// A body is held whole before the application sees it, so its size is
		// a memory cost this process pays on the peer's say-so.
		if ($this->maxRequestBody <= 0 and $body->size > $this->limits['bodySize']) {
			$this->goaway(Q_WebServer_Http2_Frame::ENHANCE_YOUR_CALM);
			return false;
		}

		// Say the bytes were consumed, on both the stream and the connection,
		// or a client sending a large body stalls once it has filled the
		// window it was given.
		$size = strlen($frame['payload']);
		if ($size) {
			$this->write($F::build($F::WINDOW_UPDATE, 0, 0, $F::uint32($size)));
			$this->write($F::build($F::WINDOW_UPDATE, 0, $stream, $F::uint32($size)));
		}

		if ($frame['flags'] & $F::FLAG_END_STREAM) {
			return $this->dispatch($stream);
		}
		return true;
	}

	/**
	 * Turn a completed stream into a request, ask the handler, and write the
	 * response back on the same stream.
	 *
	 * @method dispatch
	 * @param {integer} $stream
	 * @return {boolean}
	 */
	protected function dispatch($stream)
	{
		$state = $this->streams[$stream];

		$request = array(
			'method'  => 'GET',
			'path'    => '/',
			'scheme'  => 'https',
			'authority' => '',
			'headers' => array(),
			'body'    => $state['body'] ? $state['body']->contents() : '',
			// Holds the body's share of what all bodies may take until the
			// request is over.
			'_body'   => $state['body'],
			'stream'  => $stream,
		);

		$this->streams[$stream]['body'] = $state['body'] = null;

		foreach ((array) $state['headers'] as $pair) {
			list($name, $value) = $pair;
			switch ($name) {
			case ':method':    $request['method'] = $value; break;
			case ':path':      $request['path'] = $value; break;
			case ':scheme':    $request['scheme'] = $value; break;
			case ':authority': $request['authority'] = $value; break;
			default:
				if ($name !== '' and $name[0] === ':') break; // unknown pseudo
				// A field may appear more than once. Cookie is rejoined with
				// "; " as RFC 9113 section 8.2.3 requires; everything else
				// with a comma, which is the general rule.
				if (isset($request['headers'][$name])) {
					$request['headers'][$name] .= ($name === 'cookie' ? '; ' : ', ') . $value;
				} else {
					$request['headers'][$name] = $value;
				}
			}
		}

		// :authority is HTTP/2's spelling of Host, and everything downstream
		// reads Host. It counts before a Host field sent with it (RFC 9113, 8.3.1).
		if ($request['authority'] !== '') {
			$request['headers']['host'] = $request['authority'];
		}

		if (isset($request['headers']['accept-encoding'])) {
			$this->streams[$stream]['accept'] = $request['headers']['accept-encoding'];
		}

		// Kept so the answer can be written without a body. Whoever produces
		// it -- a worker, the response cache, a static file -- writes what a
		// GET would get, and this connection is the one place that knows the
		// request was a HEAD. A HEAD answered with DATA frames is a protocol
		// error to a strict peer (nghttp2 resets the stream, curl reports an
		// error in the HTTP/2 framing layer), whatever the headers said.
		$this->streams[$stream]['head'] = strtoupper((string) $request['method']) === 'HEAD';

		try {
			$response = call_user_func($this->handler, $request);
		} catch (\Throwable $e) {
			// Never let this become silence. A client that agreed to h2 does
			// not fall back, so an uncaught throwable here is a blank window
			// and nothing else -- no status, no log the person looking at it
			// can reach.
			$this->respond($stream, Q_WebServer_Http2_ErrorPage::response(
				get_class($e) . ': ' . $e->getMessage(), $stream
			));
			return true;
		}

		// null means the handler will answer later -- a script handed to a
		// worker, whose reply arrives on another event. The stream stays open
		// and whoever holds it calls respond() when the answer exists. Without
		// this the connection could only ever serve what it could produce
		// synchronously, which is files and nothing else.
		if ($response === null) {
			// Unless it was answered already, synchronously, by whoever took
			// it (a refusal, say): then respond() has finished and forgotten
			// the stream, and writing here would bring back a half-made entry
			// that every later WINDOW_UPDATE for it trips over.
			if (isset($this->streams[$stream])) {
				$this->streams[$stream]['awaiting'] = true;
			}
			return true;
		}

		if (!is_array($response)) {
			$response = Q_WebServer_Http2_ErrorPage::response(
				'the handler returned no response', $stream
			);
		} elseif (($response['status'] ?? 200) >= 500
			and ($response['body'] ?? '') === ''
		) {
			// A 5xx with nothing in it renders exactly like a failed
			// connection. Say what it was instead.
			$response = Q_WebServer_Http2_ErrorPage::response(
				'the application returned ' . (int) $response['status']
					. ' with an empty body',
				$stream, (int) $response['status']
			);
		}

		$this->respond($stream, $response);

		// The stream is deliberately NOT forgotten here.
		//
		// respond() sends what the flow-control window allows and leaves the
		// rest in the stream's 'pending', to go out when the peer grants more
		// room. Dropping the stream at this point threw that remainder away
		// along with the bookkeeping, so the WINDOW_UPDATE that arrived a
		// moment later found nothing to resume and the body simply stopped --
		// at exactly one window, every time, on a connection that stayed
		// healthy enough to answer a PING in about a millisecond.
		//
		// It went unnoticed because curl and Chromium advertise a window large
		// enough to swallow an entire response in one go. Firefox uses 128KB,
		// so it truncated a 183KB script and reported
		// NS_ERROR_NET_PARTIAL_TRANSFER, which is how this was found.
		//
		// flush() removes the stream itself once the last DATA frame carries
		// END_STREAM, and respond() removes it for a response with no body, so
		// nothing leaks by leaving it alone here.
		return true;
	}

	/**
	 * Write a response as HEADERS plus DATA.
	 *
	 * @method respond
	 * @param {integer} $stream
	 * @param {array} $response status, headers, body
	 */
	function respond($stream, $response)
	{
		unset($this->ifCancelled[$stream]);
		$F = 'Q_WebServer_Http2_Frame';

		$status = isset($response['status']) ? (int) $response['status'] : 200;
		$body = isset($response['body']) ? (string) $response['body'] : '';
		$headers = (array) (isset($response['headers']) ? $response['headers'] : array());

		// Compress the body if the client said it would take it.
		//
		// HTTP/2 compresses headers and does nothing whatever about bodies, so
		// this is not handled for us. Without it a page that goes out as 9KB
		// gzipped over HTTP/1.1 leaves as 77KB here -- eight times the bytes,
		// over a connection whose whole selling point is fewer round trips.
		$accept = isset($this->streams[$stream]['accept'])
			? $this->streams[$stream]['accept'] : '';
		$alreadyEncoded = false;
		$contentType = '';
		foreach ($headers as $k => $v) {
			$lk = strtolower($k);
			if ($lk === 'content-encoding') $alreadyEncoded = true;
			if ($lk === 'content-type') $contentType = (string) $v;
		}

		// The one encoder the HTTP/1.1 path uses too (brotli or gzip).
		if (!class_exists('Q_WebServer_Headers')) require_once dirname(__DIR__) . '/Headers.php';
		if (!$alreadyEncoded and $body !== ''
			and self::compressible($contentType, strlen($body))
			and ($encoded = Q_WebServer_Headers::encode($body, $accept)) !== null
		) {
			$body = $encoded[1];
			$headers['content-encoding'] = $encoded[0];
			// Vary matters even here: a cache in front must not serve the
			// compressed copy to a client that did not ask for it.
			$headers['vary'] = isset($headers['vary'])
				? $headers['vary'] . ', Accept-Encoding' : 'Accept-Encoding';
		}

		// A HEAD is the GET without its body (RFC 9110 section 9.3.2): the same
		// header fields, the length included -- the body was compressed above
		// exactly as for the GET, so the length is the one the GET states --
		// and then END_STREAM on the HEADERS, with no DATA frame at all.
		$head = !empty($this->streams[$stream]['head']);
		$length = null;
		if ($head) {
			if ($body !== '') {
				$length = strlen($body);
			} elseif (isset($response['_length']) and is_int($response['_length'])) {
				// Stated by a writer that left a large file unread.
				$length = $response['_length'];
			}
			$body = '';
		}
		// A large answer in a file (Q_WebServer_AnswerFile): read as the
		// windows and the socket let it go out.
		$source = $head ? null : ($response['_source'] ?? null);
		if ($source) $length = $response['_length'];

		$list = $this->headerList($status, $headers, $body, $response, $length);

		$block = $this->outbound->encode($list);

		$first = substr($block, 0, $this->maxFrameSize);
		$rest = substr($block, $this->maxFrameSize);
		$endHeaders = $rest === '' ? $F::FLAG_END_HEADERS : 0;
		$endStream = ($body === '' and !$source and $rest === '') ? $F::FLAG_END_STREAM : 0;

		$this->write($F::build($F::HEADERS, $endHeaders | $endStream, $stream, $first));

		while ($rest !== '') {
			$chunk = substr($rest, 0, $this->maxFrameSize);
			$rest = substr($rest, $this->maxFrameSize);
			$flags = $rest === '' ? $F::FLAG_END_HEADERS : 0;
			$this->write($F::build($F::CONTINUATION, $flags, $stream, $chunk));
		}

		if ($body === '' and !$source) {
			// A refusal sent while the client was still sending: with no
			// DATA to carry the end, tell it to stop now.
			if (!empty($this->streams[$stream]['resetWhenSent'])) {
				$this->write($F::build($F::RST_STREAM, 0, $stream, $F::uint32(0)));
			}
			unset($this->streams[$stream]);
			return;
		}

		if (!isset($this->streams[$stream])) {
			// The stream was reset while the answer was being prepared.
			return;
		}

		$this->streams[$stream]['pending'] = $body;
		if ($source) {
			$this->streams[$stream]['source'] = $source;
			$this->streams[$stream]['left'] = $length;
			$this->sources = true;
		}
		$this->flush($stream);
	}

	/**
	 * The header fields of a response, for HPACK: status, Date, the
	 * response's own fields without the ones HTTP/2 forbids, a length when
	 * the body is known, and the cookies a worker carried separately.
	 *
	 * @method headerList
	 * @param {integer} $status
	 * @param {array} $headers
	 * @param {string} $body '' for none, or a stream (no length is stated)
	 * @param {array} $response for its cookies
	 * @param {integer|null} [$length] the length to state instead of the
	 *   body's: a HEAD sends no body and states the GET's length
	 * @return {array} list of [name, value]
	 */
	protected function headerList($status, $headers, $body, $response, $length = null)
	{
		$list = array(array(':status', (string) $status));

		// RFC 9110 requires Date on every response from a server that has a
		// clock, and RFC 9111 computes a response's age against it. Without
		// one a cache has no reference point for the absolute Expires we send
		// beside it, so a client whose clock runs slightly ahead of ours can
		// read a page that is seconds old as already expired and revalidate
		// every single navigation. Generated here rather than stored, because
		// a Date kept in a cache entry would state when the page was rendered
		// and claim to state when it was sent.
		$list[] = array('date', gmdate('D, d M Y H:i:s') . ' GMT');

		foreach ($headers as $k => $v) {
			$name = strtolower($k);

			// Ours is authoritative; a stored one is from a previous response.
			if ($name === 'date') continue;
			// Connection-specific fields are forbidden in HTTP/2 and a peer is
			// entitled to treat one as a protocol error, so they are dropped
			// rather than passed on.
			if (in_array($name, array(
				'connection', 'keep-alive', 'proxy-connection',
				'transfer-encoding', 'upgrade'
			), true)) continue;

			// Length is restated below, after compression.
			if ($name === 'content-length') continue;

			if (is_array($v)) {
				foreach ($v as $one) $list[] = array($name, (string) $one);
			} else {
				$list[] = array($name, (string) $v);
			}
		}
		if ($length !== null) {
			$list[] = array('content-length', (string) (int) $length);
		} elseif ($body !== '') {
			$list[] = array('content-length', (string) strlen($body));
		}

		// Cookies the script set, which do not arrive in $headers.
		//
		// A worker builds them with setcookie()/setrawcookie() in its own
		// process, so the pooled response carries them separately -- $headers
		// is associative and could not hold two Set-Cookie lines anyway. The
		// HTTP/1.1 path has always merged this list in; this one never looked
		// at it, so every cookie a script set was silently dropped over HTTP/2.
		//
		// Signing in was therefore impossible over HTTP/2: the login answered
		// 302 to the right place and set no session, so the next request was
		// anonymous again. Measured on the same login, same second: two
		// Set-Cookie headers over HTTP/1.1 and none over HTTP/2.
		//
		// HPACK carries each as its own field, so unlike HTTP/1.1 there is
		// nothing to fold or split here.
		if (isset($response['cookies']) and is_array($response['cookies'])) {
			foreach ($response['cookies'] as $cookie) {
				if ($cookie === '' or $cookie === null) continue;
				$list[] = array('set-cookie', (string) $cookie);
			}
		}

		return $list;
	}

	// ── Streaming responses ────────────────────────────────────────
	//
	// A response that is written while it is produced (Server-Sent Events):
	// HEADERS without END_STREAM, then DATA as each piece arrives, then an
	// empty DATA frame with END_STREAM. Flow control applies as for any body:
	// what the windows do not allow waits in 'pending' -- bounded by
	// limits['writeBuffer'], past which the stream is reset, since a peer that
	// stops reading a stream that never ends would otherwise grow it for ever.
	// Nothing is compressed: a compressor holds output back until it has
	// enough to work with, which is the opposite of what a stream is for.

	/** What to call for streams whose answer is awaited, by stream: see ifCancelled(). */
	protected $ifCancelled = array();

	/**
	 * Have $callback called once when the peer resets the stream or the
	 * connection ends before respond() has answered it.
	 *
	 * @method ifCancelled
	 * @param {integer} $stream
	 * @param {callable} $callback
	 */
	function ifCancelled($stream, $callback)
	{
		$this->ifCancelled[$stream] = $callback;
	}

	protected function cancelled($stream)
	{
		if (!isset($this->ifCancelled[$stream])) return;
		$callback = $this->ifCancelled[$stream];
		unset($this->ifCancelled[$stream]);
		$callback();
	}

	/**
	 * Whether a stream is still open on this connection: the peer has not
	 * reset it and the connection has not been closed.
	 *
	 * @method streamOpen
	 * @param {integer} $stream
	 * @return {boolean}
	 */
	function streamOpen($stream)
	{
		return !$this->closed and is_resource($this->socket) and isset($this->streams[$stream]);
	}

	/**
	 * Send the head of a streaming response.
	 *
	 * @method streamHead
	 * @param {integer} $stream
	 * @param {array} $response status, headers, cookies
	 * @return {boolean} false when the stream is gone
	 */
	function streamHead($stream, $response)
	{
		$F = 'Q_WebServer_Http2_Frame';
		if (!$this->streamOpen($stream)) return false;
		$status = isset($response['status']) ? (int) $response['status'] : 200;
		$headers = (array) (isset($response['headers']) ? $response['headers'] : array());
		$block = $this->outbound->encode($this->headerList($status, $headers, '', $response));
		// A HEAD: the head is the whole answer, so END_STREAM goes on it, and
		// what the script goes on writing is dropped (headOnly) until the pool
		// ends the stream -- as the HTTP/1.1 path drops it. The entry stays so
		// the pool's calls find the stream open and the worker is not told the
		// client left; 'finished' keeps it out of the open-stream count.
		$head = !empty($this->streams[$stream]['head']);
		$first = substr($block, 0, $this->maxFrameSize);
		$rest = substr($block, $this->maxFrameSize);
		$endStream = ($head and $rest === '') ? $F::FLAG_END_STREAM : 0;
		if (!$this->write($F::build($F::HEADERS, ($rest === '' ? $F::FLAG_END_HEADERS : 0) | $endStream, $stream, $first))) {
			return false;
		}
		while ($rest !== '') {
			$chunk = substr($rest, 0, $this->maxFrameSize);
			$rest = substr($rest, $this->maxFrameSize);
			$this->write($F::build($F::CONTINUATION, $rest === '' ? $F::FLAG_END_HEADERS : 0, $stream, $chunk));
		}
		if ($head and !$endStream) {
			// END_STREAM cannot ride on CONTINUATION: an empty DATA frame ends it.
			$this->write($F::build($F::DATA, $F::FLAG_END_STREAM, $stream, ''));
		}
		$this->streams[$stream]['awaiting'] = false;
		$this->streams[$stream]['streaming'] = true;
		$this->streams[$stream]['headOnly'] = $head;
		$this->streams[$stream]['ended'] = $head;
		$this->streams[$stream]['pending'] = '';
		$this->streams[$stream]['finished'] = $head;
		return true;
	}

	/**
	 * Send a piece of a streaming response.
	 *
	 * @method streamData
	 * @param {integer} $stream
	 * @param {string} $data
	 * @return {boolean} false when the stream is gone
	 */
	function streamData($stream, $data)
	{
		if (!$this->streamOpen($stream) or empty($this->streams[$stream]['streaming'])) return false;
		if ($data === '' or !empty($this->streams[$stream]['headOnly'])) return true;
		$this->streams[$stream]['pending'] .= $data;
		if (strlen($this->streams[$stream]['pending']) > $this->limits['writeBuffer']) {
			$this->streamReset($stream);
			return false;
		}
		$this->flush($stream);
		return !$this->closed and is_resource($this->socket);
	}

	/**
	 * End a streaming response: END_STREAM once what is pending has gone.
	 *
	 * @method streamEnd
	 * @param {integer} $stream
	 * @return {boolean}
	 */
	function streamEnd($stream)
	{
		$F = 'Q_WebServer_Http2_Frame';
		if (!$this->streamOpen($stream)) return false;
		if (!empty($this->streams[$stream]['headOnly'])) {
			// Ended already, with its HEADERS.
			unset($this->streams[$stream]);
			return true;
		}
		$this->streams[$stream]['ended'] = true;
		if ($this->streams[$stream]['pending'] === '') {
			$this->write($F::build($F::DATA, $F::FLAG_END_STREAM, $stream, ''));
			unset($this->streams[$stream]);
			return true;
		}
		$this->flush($stream);   // ends it with the last piece
		return true;
	}

	/**
	 * Abandon a stream: RST_STREAM, so the peer knows it is incomplete.
	 *
	 * @method streamReset
	 * @param {integer} $stream
	 * @param {integer} $error
	 */
	function streamReset($stream, $error = 0x2)
	{
		$F = 'Q_WebServer_Http2_Frame';
		if (!isset($this->streams[$stream])) return;
		$complete = !empty($this->streams[$stream]['headOnly']);
		unset($this->streams[$stream]);
		// A HEAD's answer is complete once its HEADERS are out; resetting the
		// closed stream would tell the peer otherwise.
		if (!$complete and !$this->closed and is_resource($this->socket)) {
			$this->write($F::build($F::RST_STREAM, 0, $stream, $F::uint32($error)));
		}
	}

	/**
	 * Whether a body of this type and size is worth compressing.
	 *
	 * Decided here rather than by asking Q_WebServer_Headers, deliberately.
	 * The first attempt called that class behind class_exists(..., false),
	 * which does not autoload -- so whether a page was compressed depended on
	 * whether something else in the process had happened to load that class
	 * first. It had not, and every response went out uncompressed: 77KB where
	 * HTTP/1.1 sent 9KB. A transport decision must not rest on load order.
	 *
	 * @method compressible
	 * @static
	 * @param {string} $contentType
	 * @param {integer} $size
	 * @return {boolean}
	 */
	static function compressible($contentType, $size)
	{
		// Below about a packet there is nothing to win, and gzip has a header.
		if ($size < 512) return false;

		$base = strtolower(trim(strtok((string) $contentType, ';')));
		if ($base === '') return false;

		if (strncmp($base, 'text/', 5) === 0) return true;

		return in_array($base, array(
			'application/json', 'application/javascript', 'application/x-javascript',
			'application/xml', 'application/xhtml+xml', 'application/rss+xml',
			'application/atom+xml', 'application/ld+json', 'application/manifest+json',
			'image/svg+xml', 'application/wasm',
		), true);
	}

	/**
	 * Send as much of a stream's pending body as both windows allow.
	 *
	 * Flow control is not advisory. A peer advertises how much it is prepared
	 * to receive, on the stream and on the connection, and sending past either
	 * is a protocol error it may answer by resetting the stream or the whole
	 * connection. Writing the whole body regardless happens to work with a
	 * tolerant client and fails with a strict one, which is the worst kind of
	 * bug: it works until it does not.
	 *
	 * So what does not fit waits here, and the WINDOW_UPDATE that makes room
	 * calls this again.
	 *
	 * @method flush
	 * @param {integer} $stream
	 */
	function flush($stream)
	{
		if ($this->feeding) return;   // sendMore() comes to every stream
		$this->feeding = true;
		$this->flushNow($stream);
		$this->feeding = false;
		// What was written may have emptied the socket's queue, which the
		// answers read from files were waiting for.
		if ($this->sources) $this->sendMore();
	}

	/**
	 * Send what the windows allow on every stream. First what is there
	 * already, so that a page does not wait for a download beside it; then
	 * the answers read from files, in turns, a piece of each.
	 * @method sendMore
	 */
	protected function sendMore()
	{
		if ($this->feeding) return;
		$this->feeding = true;
		$from = array();
		foreach (array_keys($this->streams) as $id) {
			if (!isset($this->streams[$id])) continue;
			if (isset($this->streams[$id]['left'])) $from[$id] = true;
			else $this->flushNow($id);
		}
		do {
			$moved = false;
			foreach ($from as $id => $x) {
				if (!isset($this->streams[$id])) { unset($from[$id]); continue; }
				$was = $this->streams[$id]['left'] + strlen($this->streams[$id]['pending']);
				$this->flushNow($id, true);
				if (!isset($this->streams[$id])
					or $was !== $this->streams[$id]['left'] + strlen($this->streams[$id]['pending'])) $moved = true;
			}
		} while ($moved and !$this->closed and $this->sendWindow > 0 and strlen($this->outBuffer) <= self::AHEAD);
		$this->sources = (bool) $from;
		$this->feeding = false;
	}

	/**
	 * flush() itself.
	 * @method flushNow
	 * @param {integer} $stream
	 * @param {boolean} [$once] of an answer in a file, one piece
	 */
	protected function flushNow($stream, $once = false)
	{
		$F = 'Q_WebServer_Http2_Frame';
		if (!isset($this->streams[$stream])) return;
		if ($this->streams[$stream]['finished']) return;

		$read = false;
		while (true) {
			if ($this->streams[$stream]['pending'] === '') {
				if (empty($this->streams[$stream]['source'])) return;
				if ($once and $read) return;
				$read = true;
				if (strlen($this->outBuffer) > self::AHEAD) return;   // drain() comes back
				$s =& $this->streams[$stream];
				// Nothing is read that may not go out yet: a piece kept for
				// each of 128 streams is memory too.
				$n = min(self::AHEAD, $s['left'], $this->sendWindow, $s['sendWindow']);
				if ($n <= 0) return;
				$s['pending'] = self::piece($s['source'], $s['left'], $n);
				if ($s['pending'] === '') {
					unset($s);
					$this->streamReset($stream);
					return;
				}
				$s['left'] -= strlen($s['pending']);
				if ($s['left'] <= 0) $s['source'] = null;
				unset($s);
			}
			$allowed = min(
				$this->sendWindow,
				$this->streams[$stream]['sendWindow'],
				$this->maxFrameSize
			);
			if ($allowed <= 0) return; // wait for a WINDOW_UPDATE

			$chunk = substr($this->streams[$stream]['pending'], 0, $allowed);
			$this->streams[$stream]['pending'] =
				substr($this->streams[$stream]['pending'], strlen($chunk));

			// A streaming response is not over when what it has sent so far
			// is out; only once its end was asked for (streamEnd()).
			$last = ($this->streams[$stream]['pending'] === ''
				&& empty($this->streams[$stream]['source'])
				&& (empty($this->streams[$stream]['streaming'])
					|| !empty($this->streams[$stream]['ended'])));

			$this->write($F::build(
				$F::DATA, $last ? $F::FLAG_END_STREAM : 0, $stream, $chunk
			));

			$this->sendWindow -= strlen($chunk);
			$this->streams[$stream]['sendWindow'] -= strlen($chunk);

			if ($last) {
				// A refusal sent while the client was still sending: now that
				// the whole answer is out, tell it to stop.
				if (!empty($this->streams[$stream]['resetWhenSent'])) {
					$this->write($F::build($F::RST_STREAM, 0, $stream, $F::uint32(0)));
				}
				$this->streams[$stream]['finished'] = true;
				unset($this->streams[$stream]);
				return;
			}
		}
	}

	/**
	 * Tell the peer this connection is finished, naming the last stream that
	 * was acted on so it knows what to retry.
	 *
	 * @method goaway
	 * @param {integer} $error
	 */
	function goaway($error = 0)
	{
		if ($this->closed) return;

		// Said in the log whenever a connection is ended for cause. A
		// protective GOAWAY looks, from the browser, like images and scripts
		// failing at random; without this line nothing on the server side
		// showed that it had happened at all.
		if ($error !== 0) {
			fwrite(STDERR, sprintf("  http2: GOAWAY error %d after %d streams (%d reset by the peer), %d still open\n",
				$error, $this->streamsOpened, $this->streamsReset, count($this->streams)));
		}

		// Tell whoever is waiting. GOAWAY is for the other implementation, not
		// for the person watching an empty window, so any stream still open
		// gets a page first -- explaining that the connection itself failed,
		// which is the one thing a browser will never show on its own.
		if ($error !== 0) {
			foreach (array_keys($this->streams) as $stream) {
				// A stream already answering has sent its head; a second one
				// would be a protocol error of our own.
				if (!empty($this->streams[$stream]['streaming'])
					or (string) $this->streams[$stream]['pending'] !== ''
					or !empty($this->streams[$stream]['source'])) continue;
				$this->respond($stream, Q_WebServer_Http2_ErrorPage::response(
					'the HTTP/2 connection failed with error code ' . $error, $stream
				));
			}
		}

		$this->closed = true;
		$F = 'Q_WebServer_Http2_Frame';
		$this->write($F::build($F::GOAWAY, 0, 0,
			$F::uint32($this->lastStream) . $F::uint32($error)));
	}

	/**
	 * Tell the peer this connection is going away, with no error: GOAWAY with
	 * NO_ERROR and the last stream it opened, which -- and every stream before
	 * it -- is still answered in full. A stream it opens after this is refused
	 * (REFUSED_STREAM), so it is sent again on a new connection rather than
	 * lost. The connection stays open until drained() says it is done.
	 *
	 * For a server that stops: closing a connection a browser holds open for
	 * reuse, without a word, fails whatever it sent on it at that moment --
	 * "Failed to fetch" and error pages for every multiplexed request at once.
	 *
	 * @method goawayGraceful
	 */
	function goawayGraceful()
	{
		if ($this->closed or $this->goawayLast !== null) return;
		$F = 'Q_WebServer_Http2_Frame';
		$this->goawayLast = $this->lastStream;
		$this->write($F::build($F::GOAWAY, 0, 0,
			$F::uint32($this->lastStream) . $F::uint32(0)));
	}

	/**
	 * Whether a connection that was sent a graceful GOAWAY has nothing left to
	 * do: no stream still being received or answered, nothing left to write.
	 * A connection closed for cause is done as well.
	 *
	 * @method drained
	 * @return {boolean}
	 */
	function drained()
	{
		if ($this->closed or !is_resource($this->socket)) return true;
		if ($this->goawayLast === null) return false;
		return !$this->streams and $this->outBuffer === '';
	}

	/**
	 * Write to the socket, in full.
	 *
	 * @method write
	 * @param {string} $data
	 * @return {boolean}
	 */
	function write($data)
	{
		if (!is_resource($this->socket)) return false;
		$this->outBuffer .= $data;

		// Bytes a peer is not reading.
		//
		// What will not fit in the socket waits here, which is what makes a
		// large response survive a full send buffer. It also means a peer that
		// requests a great deal and then simply stops reading has handed this
		// process an unbounded allocation -- the write-side of slowloris, and
		// quieter than the read side, because the request was perfectly valid.
		if (strlen($this->outBuffer) > $this->limits['writeBuffer']) {
			$this->outBuffer = '';
			$this->closed = true;
			$this->unwatchWritable();
			return false;
		}

		return $this->drain();
	}

	/**
	 * Push as much of the output buffer onto the socket as it will take.
	 *
	 * The socket is non-blocking, because one event loop serves every
	 * connection and no single peer may be allowed to stop the others. On a
	 * non-blocking socket fwrite() writes what fits in the kernel send buffer
	 * and returns a short count -- or 0 when that buffer is already full.
	 *
	 * Zero is not an error. It means "not now, ask again when the socket is
	 * writable", and the previous code here treated it as fatal and returned,
	 * abandoning every byte that had not gone out. Nothing on this machine ever
	 * noticed: over loopback and on the LAN the peer drains faster than we can
	 * fill, so the buffer never fills and the short-write path is never taken.
	 * Across a real network it fills on any sizeable body, and the response
	 * simply stopped part-way -- a browser reports that as
	 * NS_ERROR_NET_PARTIAL_TRANSFER, with no error anywhere on the server.
	 *
	 * So what will not fit waits here, and a writability watcher sends it.
	 *
	 * @method drain
	 * @return {boolean} false only on a genuinely broken socket
	 */
	function drain()
	{
		if (!is_resource($this->socket)) return false;

		while ($this->outBuffer !== '') {
			$n = @fwrite($this->socket, $this->outBuffer);

			if ($n === false) {
				// A broken pipe, as opposed to a full one.
				return false;
			}
			if ($n === 0) {
				// Full. Keep the rest and wait to be told there is room.
				$this->watchWritable();
				return true;
			}
			$this->outBuffer = substr($this->outBuffer, $n);
			if ($this->sources) $this->lastActivity = microtime(true);
		}

		$this->unwatchWritable();
		// Room again for answers that are read from a file. Not from within
		// flush(), which has not counted yet what it is writing.
		if ($this->sources and !$this->feeding) $this->sendMore();
		return true;
	}

	/**
	 * Count a frame that obliges us to write something back.
	 *
	 * PING and SETTINGS are a few bytes to send and require an answer, so a
	 * peer can make this process do bounded work per frame at a rate limited
	 * only by its own bandwidth. Bounded work, unbounded times, is unbounded.
	 *
	 * @method reflex
	 * @return {boolean} false when the connection should be closed
	 */
	protected function reflex()
	{
		if (++$this->reflexFrames <= $this->limits['reflexFrames']) {
			return true;
		}
		$this->goaway(Q_WebServer_Http2_Frame::ENHANCE_YOUR_CALM);
		return false;
	}

	/**
	 * The next piece of an answer in a file. A file of the site stays open
	 * from its first piece to its last, but only so many of them in the whole
	 * process: 128 streams of one client could otherwise leave the server no
	 * descriptors for other visitors. The rest are opened for each piece. If
	 * another file has the name by then, nothing more is sent: the client
	 * would have half of each.
	 * @param {resource|array} &$source
	 * @return {string} "" when there is none
	 */
	protected static function piece(&$source, $left, $n)
	{
		if (!is_array($source)) return (string) fread($source, $n);
		$h = isset($source['open']) ? $source['open']->file : null;
		if (!$h) {
			$h = @fopen($source['path'], 'rb');
			if (!$h) return '';
			$is = fstat($h);
			if (array($is['mtime'], $is['size']) !== $source['is'] or $is['ino'] !== ($source['ino'] ?? $is['ino'])) return '';
			$source['ino'] = $is['ino'];
			if (Q_WebServer_Http2_OpenFile::$count < self::OPEN_FILES) {
				$source['open'] = new Q_WebServer_Http2_OpenFile($h);
			} else {
				// Opening costs more than reading: not for a few bytes.
				$n = min($left, max($n, 4096));
			}
			if (fseek($h, $is['size'] - $left) !== 0) return '';
		}
		return (string) stream_get_contents($h, $n);
	}

	/** Files of the site that all connections together keep open. */
	const OPEN_FILES = 64;

	/** Of an answer in a file: how much is read ahead of the socket. */
	const AHEAD = 262144;

	/** Whether some stream's answer is read from a file, and whether drain() is at them. */
	protected $sources = false;
	protected $feeding = false;

	/**
	 * Has this connection sat doing nothing for longer than it may?
	 *
	 * A socket held open costs a file descriptor whether or not anything is
	 * travelling over it, and descriptors are the scarcest thing this process
	 * has. A peer that opens connections and says nothing -- slowloris, in its
	 * oldest form -- exhausts them without sending a single valid request.
	 *
	 * Asked by the event loop rather than enforced here, because only the loop
	 * knows about the other connections and can sweep them together.
	 *
	 * @method isIdle
	 * @param {float} $now
	 * @return {boolean}
	 */
	function isIdle($now = null)
	{
		if ($now === null) $now = microtime(true);
		if (!$this->lastActivity) return false;
		// A connection with work in hand is not idle, however quiet the peer:
		// it may be waiting on us.
		foreach ($this->streams as $each) {
			// An answer from a file is one the peer has to go on taking.
			if (isset($each['left'])) continue;
			if (!empty($each['pending'])) return false;
			// Nor is one with an answer being written, or still being worked
			// out: a stream that sends an event a minute, or a request that
			// waits for its worker, is busy however quiet the socket is.
			if (!empty($each['streaming']) or !empty($each['awaiting'])) return false;
		}
		return ($now - $this->lastActivity) > $this->limits['idleSeconds'];
	}

	/**
	 * Release anything the loop is holding for this connection.
	 *
	 * @method shutdown
	 */
	function shutdown()
	{
		foreach (array_keys($this->ifCancelled) as $stream) $this->cancelled($stream);
		$this->unwatchWritable();
	}

	/**
	 * Ask the loop to call drain() when the socket can take more.
	 *
	 * @method watchWritable
	 */
	protected function watchWritable()
	{
		if ($this->writeWatcher !== null) return;
		if (!class_exists('Q_Evented')) return;

		$self = $this;
		$this->writeWatcher = Q_Evented::onWritable(
			$this->socket,
			function () use ($self) { $self->drain(); }
		);
	}

	/**
	 * Stop being told about writability once there is nothing left to send.
	 *
	 * Left in place it would fire on every pass of the loop for the life of the
	 * connection, since an idle socket is always writable.
	 *
	 * @method unwatchWritable
	 */
	protected function unwatchWritable()
	{
		if ($this->writeWatcher === null) return;
		if (class_exists('Q_Evented')) {
			Q_Evented::cancel($this->writeWatcher);
		}
		$this->writeWatcher = null;
	}
}

/**
 * A file of the site while it is being sent. It is closed, and counted no
 * more, when nothing refers to it: its stream has ended, whichever way.
 */
class Q_WebServer_Http2_OpenFile
{
	/** How many there are in this process. */
	static $count = 0;

	/** @var resource */
	public $file;

	function __construct($file)
	{
		$this->file = $file;
		++self::$count;
	}

	function __destruct()
	{
		--self::$count;
		if (is_resource($this->file)) fclose($this->file);
	}
}
