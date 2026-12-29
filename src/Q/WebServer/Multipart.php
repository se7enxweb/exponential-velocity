<?php

/**
 * A multipart/form-data body read from a stream, a piece at a time: a file in
 * it goes straight to its temporary file, however large it is.
 *
 * What comes out is what Q_WebServer::parseMultipart() makes of a body in
 * memory: the same limits (upload_max_filesize, max_file_uploads,
 * file_uploads), names, $_POST and $_FILES.
 *
 * @class Q_WebServer_Multipart
 */
class Q_WebServer_Multipart
{
	const PIECE = 262144;
	/** Longest head of a part; a longer one ends the parsing. */
	const HEAD = 65536;

	protected $in;
	protected $buf = "\r\n";   // the first boundary has no line end of its own before it
	protected $eof = false;

	protected function __construct($in)
	{
		$this->in = $in;
	}

	/**
	 * @method parse
	 * @static
	 * @param {resource} $in at the beginning of the body
	 * @param {string} $contentType the request's Content-Type
	 * @param {array} &$post
	 * @param {array} &$files
	 * @return {boolean} false when its fields are more than this process can hold; nothing is set then
	 */
	static function parse($in, $contentType, &$post, &$files)
	{
		if (!preg_match('/boundary=(?:"([^"]+)"|([^\s;]+))/i', $contentType, $bm)) return true;
		if (!class_exists('Q_WebServer_FormData', false)) require_once __DIR__ . '/FormData.php';
		$delimiter = "\r\n--" . ($bm[1] ?: $bm[2]);
		$r = new self($in);
		$postFields = $fileFields = array();
		$fileCount = 0;
		$skipFiles = false;
		$held = 0;       // bytes of fields in memory; a file never is
		$made = array();

		$more = $r->until($delimiter, null);
		while ($more) {
			// After the boundary: "--" ends the body, a line end starts a part.
			$line = $r->text("\r\n", self::HEAD);
			if ($line === null or strncmp($line, '--', 2) === 0) break;
			// A part without any header starts with its empty line.
			$head = '';
			if ($r->startsWith("\r\n")) $r->until("\r\n", null);
			elseif (($head = $r->text("\r\n\r\n", self::HEAD)) === null) break;
			$headers = array();
			foreach (explode("\r\n", $head) as $l) {
				$colon = strpos($l, ':');
				if ($colon !== false) $headers[strtolower(trim(substr($l, 0, $colon)))] = trim(substr($l, $colon + 1));
			}
			$disp = $headers['content-disposition'] ?? '';
			$name = strpos($disp, 'form-data') === false ? null : self::parameter($disp, 'name');
			$filename = $name === null ? null : self::parameter($disp, 'filename');
			if ($name === null) {
				$more = $r->until($delimiter, null);
				continue;
			}
			if ($filename === null) {
				$value = '';
				$full = false;
				$held += 512;   // what a field takes beside its text
				$more = $r->until($delimiter, function ($bytes) use (&$value, &$held, &$full) {
					if ($full or ($full = !Q_WebServer_Body::fits($held + strlen($bytes), $held))) return false;
					$held += strlen($bytes);
					$value .= $bytes;
				});
				if ($full or !Q_WebServer_Body::fits($held, $held)) {
					foreach ($made as $tmp) {
						@unlink($tmp);
						if (class_exists('Q_WebServer_Compat', false)) unset(Q_WebServer_Compat::$uploadedFiles[$tmp]);
					}
					Q_WebServer::$uploadTempFiles = array_values(array_diff(Q_WebServer::$uploadTempFiles, $made));
					return false;
				}
				$postFields[] = array($name, $value);
				continue;
			}
			// Uploads disabled, one file too many, or a field name with broken
			// brackets: this file and every file after it is left out, as in PHP.
			if ($skipFiles or !Q_WebServer::$fileUploads or $fileCount >= Q_WebServer::$maxFileUploads
				or !Q_WebServer_FormData::fileNameIsWellFormed($name)) {
				$skipFiles = true;
				$more = $r->until($delimiter, null);
				continue;
			}
			if ($filename === '') {
				$fileFields[] = array($name, Q_WebServer_FormData::entry('', '', '', '', UPLOAD_ERR_NO_FILE, 0));
				$more = $r->until($delimiter, null);
				continue;
			}
			++$fileCount;
			$tmp = @tempnam(sys_get_temp_dir(), 'qbix_upload_');
			$out = $tmp ? @fopen($tmp, 'wb') : false;
			$error = $out ? UPLOAD_ERR_OK : UPLOAD_ERR_CANT_WRITE;
			$size = 0;
			$more = $r->until($delimiter, function ($bytes) use (&$out, &$error, &$size) {
				if ($error !== UPLOAD_ERR_OK) return;
				$size += strlen($bytes);
				if ($size > Q_WebServer::$maxUploadSize) $error = UPLOAD_ERR_INI_SIZE;
				elseif (@fwrite($out, $bytes) !== strlen($bytes)) $error = UPLOAD_ERR_CANT_WRITE;
			});
			if ($out and !@fclose($out) and $error === UPLOAD_ERR_OK) $error = UPLOAD_ERR_CANT_WRITE;
			if (!$more and $error === UPLOAD_ERR_OK) $error = UPLOAD_ERR_PARTIAL;
			if ($error === UPLOAD_ERR_OK) {
				Q_WebServer::$uploadTempFiles[] = $made[] = $tmp;
				// is_uploaded_file() and move_uploaded_file() answer from this list.
				if (class_exists('Q_WebServer_Compat', false)) Q_WebServer_Compat::$uploadedFiles[$tmp] = true;
			} else {
				if ($tmp) @unlink($tmp);
				$tmp = '';
				$size = 0;
			}
			$fileFields[] = array($name, Q_WebServer_FormData::entry(
				Q_WebServer_FormData::baseName($filename), $filename,
				$headers['content-type'] ?? '', $tmp, $error, $size));
		}

		$builtPost = Q_WebServer_FormData::post($postFields);
		$builtFiles = Q_WebServer_FormData::files($fileFields);
		$post = $post ? array_replace_recursive($post, $builtPost) : $builtPost;
		$files = $files ? array_replace_recursive($files, $builtFiles) : $builtFiles;
		return true;
	}

	/** name="..." or name='...' of a Content-Disposition; null without one. */
	protected static function parameter($disp, $name)
	{
		if (preg_match('/\b' . $name . '="([^"]*)"/', $disp, $m)) return $m[1];
		if (preg_match('/\b' . $name . "='([^']*)'/", $disp, $m)) return $m[1];
		return null;
	}

	protected function read()
	{
		if ($this->eof) return false;
		$bytes = fread($this->in, self::PIECE);
		if ($bytes === false or $bytes === '') {
			$this->eof = true;
			return false;
		}
		$this->buf .= $bytes;
		return true;
	}

	protected function startsWith($s)
	{
		while (strlen($this->buf) < strlen($s) and $this->read());
		return strncmp($this->buf, $s, strlen($s)) === 0;
	}

	/**
	 * Take everything up to $mark, and the mark itself.
	 * @param {string} $mark
	 * @param {callable|null} $to given each piece, false from it: stop; null: it is dropped
	 * @param {integer} [$most] give up past so many bytes
	 * @return {boolean} false when the body ended first
	 */
	protected function until($mark, $to, $most = PHP_INT_MAX)
	{
		$keep = strlen($mark) - 1;   // the mark may be cut by the end of a piece
		$taken = 0;
		while (true) {
			$at = strpos($this->buf, $mark);
			$n = $at !== false ? $at : ($this->eof ? strlen($this->buf) : max(0, strlen($this->buf) - $keep));
			if ($n) {
				$taken += $n;
				if ($taken > $most) return false;
				if ($to and $to($n === strlen($this->buf) ? $this->buf : substr($this->buf, 0, $n)) === false) return false;
			}
			$this->buf = (string) substr($this->buf, $n + ($at !== false ? $keep + 1 : 0));
			if ($at !== false) return true;
			if ($this->eof) return false;
			$this->read();
		}
	}

	/** The same as a string; null when the body ended first or it is longer than $most. */
	protected function text($mark, $most)
	{
		$text = '';
		$ok = $this->until($mark, function ($bytes) use (&$text) { $text .= $bytes; }, $most);
		return $ok ? $text : null;
	}
}
