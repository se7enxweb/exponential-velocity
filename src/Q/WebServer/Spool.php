<?php

/**
 * The output of another program while it comes in: in memory at first, in a
 * file of Q_WebServer_AnswerFile's kind once it is over LIMIT bytes there.
 *
 * @class Q_WebServer_Spool
 */
class Q_WebServer_Spool
{
	/** Bytes taken so far. */
	public $size = 0;

	/** Whether there was no room for all of it. */
	public $lost = false;

	private $text = '';
	private $handle = null;
	private $name = null;

	/** @param {string} $bytes */
	function add($bytes)
	{
		if ($bytes === '' or $this->lost) return;
		$this->size += strlen($bytes);
		if (!$this->handle) {
			if ($this->size <= Q_WebServer_AnswerFile::LIMIT or !($made = Q_WebServer_AnswerFile::create())) {
				$this->text .= $bytes;
				return;
			}
			list($this->handle, $this->name) = $made;
			$bytes = $this->text . $bytes;
			$this->text = '';
		}
		if (!Q_WebServer_AnswerFile::room(strlen($bytes))
			or @fwrite($this->handle, $bytes) !== strlen($bytes)) $this->lost = true;
	}

	function inFile()
	{
		return $this->handle !== null;
	}

	/** All of it, when it is not in a file. */
	function text()
	{
		return $this->text;
	}

	/** The file, to be read from the beginning. It goes with this object. */
	function handle()
	{
		fflush($this->handle);
		rewind($this->handle);
		return $this->handle;
	}

	/** Hand the file over: its name and size, for Q_WebServer_AnswerFile::take(). */
	function release()
	{
		fclose($this->handle);
		$file = array($this->name, $this->size);
		$this->handle = $this->name = null;
		return $file;
	}

	/** The file without its name, which is removed now; it goes when the handle does. */
	function detach()
	{
		$h = $this->handle();
		if (@unlink(Q_WebServer_AnswerFile::path($this->name))) $this->name = null;
		$this->handle = null;
		return $h;
	}

	function __destruct()
	{
		if (is_resource($this->handle)) fclose($this->handle);
		if ($this->name !== null) @unlink(Q_WebServer_AnswerFile::path($this->name));
	}
}
