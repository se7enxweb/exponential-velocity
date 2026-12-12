<?php
/**
 * Q.web.cache.skip.sessionCookies: a session cookie alone does not keep a
 * request away from the response cache; a sign-in does.
 *
 * A browser keeps the anonymous session cookie of a visit long after it
 * signed out, or after it only looked at a sign-in form. Every page it asked
 * for skipped this cache and was rendered (3 to 10 seconds on one
 * installation, against 0.09 from the cache). Exponential sets is_logged_in
 * for a signed-in visitor, so that cookie, credentials and the session's own
 * paths are what keep a request away now:
 *
 *   - a request with only a session cookie is answered from this cache;
 *   - with is_logged_in, or Authorization, the application's cache answers;
 *   - with a session cookie on a path of skip.sessionPaths, the application's;
 *   - nothing rendered for a request with any skip cookie is stored here,
 *     session cookie included, so nothing of one session reaches another;
 *   - not configured (no sessionCookies), every skip cookie bypasses, as
 *     before.
 *
 *   php tests/unit-cache-session-cookies.php
 */

require __DIR__ . '/fixtures/cache-stubs.php';
require __DIR__ . '/../src/Q/WebServer/AppCache.php';

$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what,
		var_export($got, true), var_export($want, true));
}

class SessionAppCache
{
	static $asked = 0;
	static function fromDir($dir) { return new self(); }
	function serve(array $request)
	{
		self::$asked++;
		return array(200, array('X-From' => 'app', 'Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=300'),
			'app page');
	}
}

$C = 'Q_WebServer_Cache';
$session = array('cookie' => 'lang=en; eZSESSID6f8a9b2c=abc');
$signedIn = array('cookie' => 'eZSESSID6f8a9b2c=abc; is_logged_in=true');

// ── Configured as the Exponential kernel configures it ──────────

cache_init(array('dir' => cache_tmpdir('session-cookies'), 'skip' => array(
	'cookies' => array('eZSESSID', 'is_logged_in'),
	'sessionCookies' => array('eZSESSID'),
	'sessionPaths' => array('/user/', '/shop/'),
)));
Q_WebServer_AppCache::$class = 'SessionAppCache';
Q_WebServer_AppCache::$dir = '/unused';

check('a session cookie alone is no sign-in', $C::hasSignedInCookie($session), false);
check('is_logged_in is', $C::hasSignedInCookie($signedIn), true);
check('...also alone', $C::hasSignedInCookie(array('cookie' => 'is_logged_in=true')), true);
check('a session cookie is still a skip cookie (nothing stored)', $C::hasSkipCookie($session), true);

$C::put(cache_req('/stored'), cache_page());

SessionAppCache::$asked = 0;
$r = $C::get(cache_req('/stored', $session));
check('only a session cookie: this cache answers', $r['headers']['X-From'] ?? 'server', 'server');
check('...as a HIT', $r['headers']['X-Cache'] ?? null, 'HIT');
check('...and the application cache is not asked', SessionAppCache::$asked, 0);

SessionAppCache::$asked = 0;
$r = $C::get(cache_req('/stored', $signedIn));
check('signed in: the application cache answers', $r['headers']['X-From'] ?? null, 'app');

$r = $C::get(cache_req('/stored', array('authorization' => 'Bearer x')));
check('credentials: the application cache answers', $r['headers']['X-From'] ?? null, 'app');

$C::put(cache_req('/user/settings'), cache_page());
$C::put(cache_req('/site/shop/basket'), cache_page());
$r = $C::get(cache_req('/user/settings', $session));
check('a session on its own path (/user/): the application cache answers', $r['headers']['X-From'] ?? null, 'app');
$r = $C::get(cache_req('/site/shop/basket', $session));
check('...also behind a siteaccess prefix', $r['headers']['X-Cache'] ?? null, null);
$r = $C::get(cache_req('/user/settings'));
check('...while a request without a session is answered from here', $r['headers']['X-Cache'] ?? null, 'HIT');

// Nothing rendered for a session is stored, and the application's answer to
// it is not copied here either.
$C::put(cache_req('/rendered-for-session', $session), cache_page());
$r = $C::get(cache_req('/rendered-for-session'));
check('a page rendered for a session is not stored', $r['headers']['X-Cache'] ?? null, null);
check('...the application answered instead', $r['headers']['X-From'] ?? null, 'app');

SessionAppCache::$asked = 0;
$C::get(cache_req('/app-for-session', $session));
$C::get(cache_req('/app-for-session', $session));
check('the application\'s answer to a session is not kept here', SessionAppCache::$asked, 2);

// ── Not configured: every skip cookie bypasses, as before ───────

cache_init(array('dir' => cache_tmpdir('session-cookies-old'), 'skip' => array(
	'cookies' => array('eZSESSID', 'is_logged_in'),
)));
$C::put(cache_req('/stored'), cache_page());
check('without sessionCookies a session cookie is a sign-in', $C::hasSignedInCookie($session), true);
$r = $C::get(cache_req('/stored', $session));
check('...and the application cache answers', $r['headers']['X-From'] ?? null, 'app');

if ($fail) {
	printf("\n  FAIL - %d of %d case(s)\n", $fail, $pass + $fail);
	exit(1);
}
printf("  PASS - %d case(s)\n", $pass);
