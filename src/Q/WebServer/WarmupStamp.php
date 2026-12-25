<?php
/**
 * Files the warm-up loaded and a restart is needed to pick up again.
 *
 * The warm-up runs once, in the parent, and every worker inherits what it
 * loaded. A file it read into memory -- a generated class map, a compiled
 * settings array -- and that is rewritten afterwards keeps its old contents in
 * every worker until the server restarts, and nothing says so: the change
 * seems to have done nothing.
 *
 * The application's warm-up script names such files with watch(). The pool
 * calls check() every few seconds in the parent: a watched file whose contents
 * differ from what the warm-up saw is logged once per new content, as
 * "warm-up stale", naming the file and the label the application gave it.
 * Nothing is reloaded; the log says a restart is needed.
 *
 * The cost is one stat per watched file per check, and a hash only when the
 * stat changed.
 *
 * @class Q_WebServer_WarmupStamp
 * @static
 */
class Q_WebServer_WarmupStamp
{
	/** @var array path => array('label', 'hash', 'stat', 'reported') */
	protected static $files = array();

	/**
	 * Watch a file the warm-up loaded. Called by the application's warm-up
	 * script, after it has read the file.
	 * @method watch
	 * @static
	 * @param {string} $file
	 * @param {string} [$label] what the file is, for the log
	 * @return {boolean} false when the file does not exist
	 */
	static function watch($file, $label = null)
	{
		$file = (string) $file;
		clearstatcache(true, $file);
		$hash = is_file($file) ? sha1_file($file) : null;
		self::$files[$file] = array(
			'label' => ($label === null or $label === '') ? basename($file) : (string) $label,
			'hash' => $hash,
			'stat' => self::stat($file),
			'reported' => $hash,
		);
		return $hash !== null;
	}

	/**
	 * The watched files: path => array('label', 'hash') as the warm-up saw them.
	 * @method watched
	 * @static
	 * @return {array}
	 */
	static function watched()
	{
		$out = array();
		foreach (self::$files as $file => $entry) {
			$out[$file] = array('label' => $entry['label'], 'hash' => $entry['hash']);
		}
		return $out;
	}

	/**
	 * The watched files whose contents differ now from what the warm-up saw.
	 * @method stale
	 * @static
	 * @return {array} path => array('label', 'was', 'now'); 'now' is null for a file that has gone
	 */
	static function stale()
	{
		$out = array();
		foreach (self::$files as $file => &$entry) {
			clearstatcache(true, $file);
			$stat = self::stat($file);
			// Hashed again only when the stat moved since the last look
			if ($stat !== $entry['stat']) {
				$entry['stat'] = $stat;
				$entry['current'] = ($stat !== null and is_file($file)) ? sha1_file($file) : null;
			}
			$now = array_key_exists('current', $entry) ? $entry['current'] : $entry['hash'];
			if ($now !== $entry['hash']) {
				$out[$file] = array('label' => $entry['label'], 'was' => $entry['hash'], 'now' => $now);
			}
		}
		unset($entry);
		return $out;
	}

	/**
	 * Log each watched file that changed since the warm-up, once per new
	 * content. Called by the pool in the parent.
	 * @method check
	 * @static
	 * @return {array} the files reported by this call: path => array('label', 'was', 'now')
	 */
	static function check()
	{
		$reported = array();
		$stale = self::stale();
		// A file put back as the warm-up saw it is reported again if it changes again
		foreach (self::$files as $file => $entry) {
			if (!isset($stale[$file])) {
				self::$files[$file]['reported'] = $entry['hash'];
			}
		}
		foreach ($stale as $file => $change) {
			if (self::$files[$file]['reported'] === $change['now']) {
				continue;
			}
			self::$files[$file]['reported'] = $change['now'];
			$reported[$file] = $change;
			$message = 'warm-up stale: ' . $change['label'] . ' (' . $file . ') '
				. ($change['now'] === null ? 'was removed' : 'changed')
				. ' after the warm-up; the workers still run the version it loaded. Restart the server to load it.';
			fwrite(STDERR, '  ' . $message . "\n");
			if (class_exists('Q_WebServer_Log', false)) {
				Q_WebServer_Log::error($message);
			}
		}
		return $reported;
	}

	/**
	 * Forget every watched file (tests, and a warm-up that is run again).
	 * @method reset
	 * @static
	 */
	static function reset()
	{
		self::$files = array();
	}

	/**
	 * mtime, size and inode of a file, null when it does not exist.
	 * @method stat
	 * @static
	 * @protected
	 * @param {string} $file
	 * @return {string|null}
	 */
	protected static function stat($file)
	{
		$s = @stat($file);
		return $s === false ? null : $s['mtime'] . ':' . $s['size'] . ':' . $s['ino'];
	}
}
