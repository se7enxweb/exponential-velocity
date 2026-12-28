<?php
/**
 * @module Q
 */

/**
 * Who may ask for the server's own addresses, everything under /Q/ and the
 * description of its API below /.well-known/.
 *
 * One list, VISITORS: what is meant for whoever visits the server. Every other
 * address under /Q/ answers only an administrator: this machine
 * (Q_WebServer::isLocalRequest()), the dashboard token, or a control panel
 * session (Q_WebServer::adminAllowed()). An address added to the server later
 * is therefore closed until it is put on the list.
 *
 * Asked once per request by both protocols, after the host's own rules:
 * Q_WebServer::handleRequest() for HTTP/1.1, Q_WebServer::route() for HTTP/2
 * and for requests relayed by a mesh peer.
 *
 * A server opens more with Q.webserver.builtin.visitors, for example
 * {"/Q/docs": true, "/Q/docs/": true}; false takes one of the list below away.
 * A name that ends in "/" stands for everything below it.
 *
 * @class Q_WebServer_Builtin
 */
class Q_WebServer_Builtin
{
	/** @var array address => what stands behind it, for whoever reads this list */
	const VISITORS = array(
		// Alive or not, and nothing else; the figures are for an administrator.
		'/Q/health' => 'status only',
		// The panel's page (a sign-in form until there is a session) and its
		// calls, each of which asks for the session in Q_WebServer_Panel::respond().
		'/Q/panel' => 'sign-in',
		'/Q/panel/' => 'sign-in',
		'/Q/api/' => 'session',
		// The dashboard's and the terminal's sockets check who is asking.
		'/Q/ws' => 'session',
		'/Q/ws/shell' => 'session',
		// Messages of other servers, signed or with the shared secret.
		'/Q/event' => 'signed',
		'/Q/cluster/join' => 'secret',
		'/Q/sync/' => 'peers',
		// Files of the server that pages use; the same for everyone.
		'/Q/socket.js' => 'file',
		'/Q/logo.svg' => 'file',
		'/Q/logo.png' => 'file',
		'/Q/prism.js' => 'file',
		'/Q/prism.css' => 'file',
		'/Q/shell/' => 'file',
		'/Q/plugins/' => 'file',
		// What the server offers to API tools: its events and the names of the application's handlers.
		'/.well-known/openapi.json' => 'description',
		'/.well-known/mcp.json' => 'description',
	);

	/** @var array another name of an address => the one the list has */
	const ALSO = array('/.well-known/openapi' => '/.well-known/openapi.json', '/.well-known/mcp' => '/.well-known/mcp.json');

	/** @var array below an address of the list, yet not for visitors */
	const NOT_VISITORS = array('/Q/api/images/');

	/**
	 * The answer to a request that may not have this address, or null when the
	 * request goes on.
	 * @method refusal
	 * @static
	 * @param {array} $parsed the request; "path" is the canonical path
	 * @return {array|null} status, headers, body
	 */
	static function refusal(array $parsed)
	{
		$path = (string) ($parsed['path'] ?? '');
		$path = self::ALSO[$path] ?? $path;
		if (strncmp($path, '/Q/', 3) !== 0
			and (strncmp($path, '/.well-known/', 13) !== 0 or !isset(self::VISITORS[$path]))) return null;
		if (self::forVisitors($path) or Q_WebServer::adminAllowed($parsed)) return null;
		return Q_WebServer::adminRefusal($parsed);
	}

	/**
	 * Whether a visitor may ask for an address.
	 * @method forVisitors
	 * @static
	 * @param {string} $path
	 * @return {boolean}
	 */
	static function forVisitors($path)
	{
		$own = Q_Config::get('Q', 'webserver', 'builtin', 'visitors', array());
		if (is_array($own) and $own) {
			$said = self::longest($path, $own);
			if ($said !== null) return (bool) $own[$said];
		}
		foreach (self::NOT_VISITORS as $prefix) if (strncmp($path, $prefix, strlen($prefix)) === 0) return false;
		if (self::longest($path, self::VISITORS) !== null or isset(Q_WebServer_Brand::ROUTES[$path])) return true;
		// A file the site itself keeps in a Q directory of its document root is the site's, under the site's rules.
		return !self::isOwn($path) and Q_WebServer::isSiteFile($path);
	}

	/** Whether the server answers this address itself, so that no file of a site stands for it. */
	private static function isOwn($path)
	{
		return (bool) preg_match('#^/Q/(?:api|cluster|docs|sync)/|^/Q/(?:docs|dashboard|stats|metrics|attestation|phpinfo|trust|event|ws|health|panel)/?$#', $path);
	}

	/** The longest entry of a list that covers a path, or null. */
	private static function longest($path, array $list)
	{
		if (isset($list[$path])) return $path;
		$best = null;
		foreach ($list as $name => $x) {
			$name = (string) $name;
			if ($name !== '' and substr($name, -1) === '/' and strncmp($path, $name, strlen($name)) === 0
				and ($best === null or strlen($name) > strlen($best))) $best = $name;
		}
		return $best;
	}
}
