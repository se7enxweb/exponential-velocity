<?php
/**
 * @module Q
 */
/**
 * The purge state an Exponential cluster shares, as a generation marker of
 * the response cache.
 *
 * Exponential's HTTP cache (exphttpcache) writes every purge to its own state
 * file (var/.../exphttpcache/state.ser), which exp:velocity and vcc name as
 * Q.web.cache.generationFile. On a cluster it also writes the purge to a
 * state every server sees (httpcache.ini [HttpCacheSettings] SharedStateDir,
 * on the shared disk), and every server's application cache reads it. This
 * server's own response cache did not: a purge made on another server left
 * this server's copy of the page in place until the server's own state file
 * moved, so a changed page was still served from here (28 s on
 * exponential.earth, 2026-12-10).
 *
 * This names that shared state file as one more marker, so a purge on any
 * server of the cluster empties this cache within the second it is checked.
 * The path comes from the application's own contract (its 'sharedDir'), so
 * it follows the setting wherever it points and is nothing on a single
 * server.
 *
 * Registered by Q_WebServer_Distribution_Vc::register() through
 * Q_WebServer_Cache::addGenerationSource(); asked at start and then at most
 * once a minute.
 *
 * @class Q_WebServer_Distribution_Vc_SharedPurge
 * @static
 */
class Q_WebServer_Distribution_Vc_SharedPurge
{
	/** The application cache class whose contract carries the shared state. */
	const CONTRACT_CLASS = 'ezpHttpCacheContract';

	/**
	 * The shared purge state file of the application's cache, when it has one.
	 * @method markers
	 * @static
	 * @param {array} $cacheConfig Q.web.cache (unused; the application cache is read from Q.web.appCache)
	 * @param {array|null} $appCache Q.web.appCache (default: from the configuration)
	 * @return {array} zero or one path
	 */
	static function markers($cacheConfig = array(), $appCache = null)
	{
		if ($appCache === null) {
			$appCache = class_exists('Q_Config') ? Q_Config::get('Q', 'web', 'appCache', array()) : array();
		}
		if (!is_array($appCache)) return array();
		$class = isset($appCache['class']) ? (string) $appCache['class'] : '';
		$dir = isset($appCache['dir']) ? rtrim((string) $appCache['dir'], '/\\') : '';
		if (strcasecmp($class, self::CONTRACT_CLASS) !== 0 or $dir === '') return array();
		$path = self::fromContract($dir);
		return $path === '' ? array() : array($path);
	}

	/**
	 * The shared state path the contract under $dir names, '' for none. The
	 * application's own answer when its class is loaded (sharedStatePath()),
	 * else the contract file's 'sharedDir' as the application reads it.
	 */
	static function fromContract($dir)
	{
		$class = self::CONTRACT_CLASS;
		if (class_exists($class, false) and method_exists($class, 'fromDir') and method_exists($class, 'sharedStatePath')) {
			$contract = call_user_func(array($class, 'fromDir'), $dir);
			if (!is_object($contract)) return '';
			$path = $contract->sharedStatePath();
			return is_string($path) ? $path : '';
		}
		$file = $dir . '/contract.php';
		if (!is_file($file) or @filesize($file) > 1048576) return '';
		$config = (static function ($file) { return @include $file; })($file);
		if (!is_array($config) or empty($config['enabled'])) return '';
		$shared = isset($config['sharedDir']) ? trim((string) $config['sharedDir']) : '';
		return $shared === '' ? '' : rtrim($shared, '/') . '/state.ser';
	}
}
