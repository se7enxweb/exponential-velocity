<?php
/**
 * @module Q
 */

/**
 * The opcode cache's timestamp checks, done by the server for its workers
 * when the cache cannot do them itself.
 *
 * With opcache.revalidate_freq above 0 the cache looks at a file at most
 * every revalidate_freq seconds of request time, and a command-line process
 * has one request time: when it started. A persistent worker therefore never
 * looked at a file again, and a PHP file an application rewrites under the
 * same name while it runs -- a cache's expiry list, a compiled template --
 * was served as first compiled until the server restarted. In wrapper mode
 * the file wrapper sees every include and drops a changed file's compile
 * (Q_WebServer_CompatFileWrapper::forgetStats()); with uopz, or with no
 * compat layer, nothing did.
 *
 * Here the server process, which shares the cache with every worker, goes
 * through the scripts the cache holds every Q.webserver.opcacheSweep seconds
 * (default: opcache.revalidate_freq) and drops the compile of each whose
 * file changed or went away. One stat per cached script per interval, in one
 * process, instead of one per include in every worker: what
 * revalidate_freq above 0 is for, with the freshness it promises.
 *
 * @class Q_WebServer_OpcacheSweep
 * @static
 */
class Q_WebServer_OpcacheSweep
{
	/**
	 * Seconds between sweeps, 0 when none is needed: the cache is off,
	 * checks on every include (revalidate_freq 0) or never (the operator
	 * chose validate_timestamps=0), or the file wrapper already does it.
	 * @method interval
	 * @static
	 * @param {boolean|null} $wrapper whether the compat file wrapper is in
	 *   use; null asks Q_WebServer_Compat
	 * @return {integer}
	 */
	static function interval($wrapper = null)
	{
		if (!function_exists('opcache_get_status') or !function_exists('opcache_invalidate')) return 0;
		if (!filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) return 0;
		if (!filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN)) return 0;
		if (!filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN)) return 0;
		$freq = (int) ini_get('opcache.revalidate_freq');
		if ($freq <= 0) return 0;
		if ($wrapper === null) {
			$wrapper = (class_exists('Q_WebServer_Compat', false)
				&& Q_WebServer_Compat::isEnabled()
				&& Q_WebServer_Compat::mode() === 'wrapper');
		}
		if ($wrapper) return 0;
		$configured = class_exists('Q_Config', false)
			? Q_Config::get('Q', 'webserver', 'opcacheSweep', null) : null;
		if ($configured !== null and $configured !== '') {
			return max(0, (int) $configured);
		}
		return $freq;
	}

	/**
	 * Drop the compile of every cached script whose file changed or is gone.
	 * @method sweep
	 * @static
	 * @return {array} ['scripts' => looked at, 'dropped' => list of paths]
	 */
	static function sweep()
	{
		$status = @opcache_get_status(true);
		$dropped = array();
		if (!is_array($status) or empty($status['scripts'])) {
			return array('scripts' => 0, 'dropped' => $dropped);
		}
		clearstatcache();
		foreach ($status['scripts'] as $path => $info) {
			$path = isset($info['full_path']) ? $info['full_path'] : $path;
			if (!isset($info['timestamp']) or strncmp($path, 'phar://', 7) === 0) continue;
			$mtime = @filemtime($path);
			if ($mtime === false or (int) $mtime !== (int) $info['timestamp']) {
				@opcache_invalidate($path, true);
				$dropped[] = $path;
			}
		}
		return array('scripts' => count($status['scripts']), 'dropped' => $dropped);
	}

	/**
	 * Start the sweep in the server's event loop, if one is needed.
	 * @method install
	 * @static
	 * @return {integer} the interval, 0 for none
	 */
	static function install()
	{
		$every = self::interval();
		if ($every <= 0) return 0;
		Q_Evented::repeat($every, function () {
			Q_WebServer_OpcacheSweep::sweep();
		});
		return $every;
	}
}
