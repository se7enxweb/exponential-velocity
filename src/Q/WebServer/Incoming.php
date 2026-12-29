<?php

/**
 * An HTTP/1.1 request whose body is arriving: the head as it was read, and
 * the framing that says where the body ends. Each piece is looked at once, as
 * it comes, and goes straight into the body (Q_WebServer_Body).
 *
 * @class Q_WebServer_Incoming
 */
class Q_WebServer_Incoming
{
	/** The request line and headers, with the blank line. */
	public $head;
	/** @var Q_WebServer_Body */
	public $body;
	/** The whole body is here; $left is what came after it. */
	public $done = false;
	public $left = '';
	/** 0, or the status to refuse the request with: 400, 413 or 503. */
	public $fault = 0;

	private $limit;
	private $need = 0;          // bytes of data still to come (of this chunk)
	private $state;             // data, size, crlf, trailers
	private $chunked;
	private $line = '';         // a size or trailer line not complete yet
	private $trailerBytes = 0;

	/**
	 * @method __construct
	 * @param {string} $head
	 * @param {integer|null} $length Content-Length, or null for a chunked body
	 * @param {integer} $limit the largest body taken, 0 for no limit
	 */
	function __construct($head, $length, $limit)
	{
		$this->head = $head;
		$this->limit = $limit;
		$this->body = new Q_WebServer_Body();
		$this->chunked = $length === null;
		$this->state = $this->chunked ? 'size' : 'data';
		if (!$this->chunked) {
			$this->need = $length;
			$this->fault = $this->judge($length);
			$this->done = $length === 0;
		}
	}

	/** The status to refuse $more bytes with, 0 to take them. */
	private function judge($more)
	{
		$size = $this->body->size + $more;
		if ($this->limit > 0 and $size > $this->limit) return 413;
		if (!Q_WebServer_Body::fits($size)) return 413;
		return Q_WebServer_Body::room($more) ? 0 : 503;
	}

	/**
	 * Take the next bytes of the connection.
	 * @method feed
	 * @param {string} $in
	 */
	function feed($in)
	{
		$len = strlen($in);
		$pos = 0;
		while ($pos < $len and !$this->done and !$this->fault) {
			switch ($this->state) {
			case 'data':
				$take = min($this->need, $len - $pos);
				if (!$this->body->append($take === $len ? $in : substr($in, $pos, $take))) {
					$this->fault = 503;
					break;
				}
				$pos += $take;
				$this->need -= $take;
				if ($this->need === 0) {
					if ($this->chunked) $this->state = 'crlf';
					else $this->done = true;
				}
				break;
			case 'crlf':
				// The chunk's own CRLF (or LF).
				$c = $in[$pos++];
				if ($c === "\n") {
					$this->line = '';
					$this->state = 'size';
				} elseif ($c === "\r" and $this->line === '') {
					$this->line = "\r";
				} else {
					$this->fault = 400;
				}
				break;
			default:
				$nl = strpos($in, "\n", $pos);
				$piece = $nl === false ? substr($in, $pos) : substr($in, $pos, $nl - $pos);
				$this->line .= $piece;
				$pos = $nl === false ? $len : $nl + 1;
				// A size line or trailer line longer than any real one is not
				// going to end; nor are trailers without number.
				if ($this->state === 'trailers') $this->trailerBytes += strlen($piece) + 1;
				if (strlen($this->line) > 4096 or $this->trailerBytes > 65536) {
					$this->fault = 400;
					break;
				}
				if ($nl === false) break;
				$line = rtrim($this->line, "\r");
				$this->line = '';
				if ($this->state === 'trailers') {
					// After the last chunk: trailer fields, ended by an empty line.
					if ($line === '') $this->done = true;
					break;
				}
				// chunk-size [; chunk-ext]
				$semi = strpos($line, ';');
				$size = trim($semi === false ? $line : substr($line, 0, $semi));
				if ($size === '' or strlen($size) > 15 or !ctype_xdigit($size)) {
					$this->fault = 400;
					break;
				}
				$this->need = (int) hexdec($size);
				if ($this->need === 0) {
					$this->state = 'trailers';
					break;
				}
				// Judged as soon as it is announced, so a body is refused on
				// the chunk that takes it over the limit, not after it.
				$this->fault = $this->judge($this->need);
				$this->state = 'data';
			}
		}
		if ($this->done and $pos < $len) $this->left .= substr($in, $pos);
	}
}
