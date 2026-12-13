<?php

/**
 * The server's own classes come from the server's own files.
 *
 * An application served here may carry a copy of this engine in its vendor/
 * directory (an Exponential installation requires the package), and its
 * Composer autoloader maps every Q_WebServer_* class to that copy. Composer
 * registers itself in front of every other autoloader, so once an
 * application's autoloader is loaded -- by the warm-up, in the server process,
 * or by the first request -- any server class not loaded yet came from the
 * application's copy, whatever version it was. The two copies then ran side
 * by side: v0.0.4.95's Compat called Q_WebServer_State::headersList(), the
 * State loaded was the site's v0.0.4.88 copy without it, and every request
 * answered 500 (2026-12-12).
 *
 * claim() puts a loader for the server's own names in front of every other,
 * and is called again wherever an application may have put its own in front:
 * after the project's autoloader, after the warm-up, and whenever a script
 * registers an autoloader with prepend.
 *
 * @class Q_WebServer_OwnClasses
 */
class Q_WebServer_OwnClasses
{
	/** @var callable|null The loader, once registered */
	protected static $loader = null;

	/** Class names that are the server's alone, besides the Q_WebServer_ prefix. */
	protected static $names = array(
		'Q_WebServer' => true,
		'Q_WebSocket' => true,
		'Q_Scheduler' => true,
		'Q_FileCache' => true,
		'Q_HotReload' => true,
	);

	/** The directory the server's classes are in (src/). */
	static function srcDir()
	{
		return dirname(dirname(__DIR__));
	}

	/** Is this class name the server's own? */
	static function owns($className)
	{
		$className = ltrim((string) $className, '\\');
		return isset(self::$names[$className]) or strncmp($className, 'Q_WebServer_', 12) === 0;
	}

	/** The server's file for a class name of its own; null if it has none. */
	static function fileFor($className)
	{
		$className = ltrim((string) $className, '\\');
		if (!self::owns($className)) return null;
		$file = self::srcDir() . DIRECTORY_SEPARATOR
			. str_replace('_', DIRECTORY_SEPARATOR, $className) . '.php';
		return is_file($file) ? $file : null;
	}

	/** The autoloader: the server's names from the server's files, nothing else. */
	static function load($className)
	{
		$file = self::fileFor($className);
		if ($file !== null) {
			require_once $file;
		}
	}

	/**
	 * Put the loader first (again). Cheap when it is already first.
	 * @return bool
	 */
	static function claim()
	{
		if (self::$loader === null) {
			self::$loader = array(__CLASS__, 'load');
		}
		$loaders = spl_autoload_functions();
		if ($loaders and $loaders[0] === self::$loader) {
			return true;
		}
		// Natively, never through the compat layer's uopz hook: that would
		// count the loader as the request's own and drop it when it ends.
		$live = class_exists('Q_WebServer_Compat', false) && !empty(Q_WebServer_Compat::$uopzLive);
		if ($live) Q_WebServer_Compat::$uopzLive = false;
		try {
			@\spl_autoload_unregister(self::$loader);
			return \spl_autoload_register(self::$loader, true, true);
		} finally {
			if ($live) Q_WebServer_Compat::$uopzLive = true;
		}
	}

	/**
	 * The server's classes that were loaded from somewhere else (an
	 * application's copy of the engine): class name => file. Empty when all is
	 * well.
	 * @return array
	 */
	static function foreign()
	{
		$src = realpath(self::srcDir());
		$found = array();
		foreach (get_declared_classes() as $class) {
			if (!self::owns($class)) continue;
			$file = (new ReflectionClass($class))->getFileName();
			if (!$file or strpos($file, 'phar://') === 0) continue;
			$real = realpath($file);
			if ($src !== false and $real !== false and strpos($real, $src . DIRECTORY_SEPARATOR) !== 0) {
				$found[$class] = $file;
			}
		}
		return $found;
	}
}
