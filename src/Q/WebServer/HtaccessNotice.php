<?php
/**
 * @module Q
 */
/**
 * Says at the start which sites have a .htaccess file with rules that are not in
 * the server's settings. The server does not read .htaccess files: a site moved
 * from Apache keeps the file, and nothing else would tell that a folder it closes
 * is open. One line per site; nothing is applied.
 *
 * Only the file in the document root is looked at. Rules that lead to index.php
 * are left out, since the server does that by itself, and so is a host whose
 * settings have rules of the same kind (rewrite, serverRewrite; access).
 *
 * @class Q_WebServer_HtaccessNotice
 * @static
 */
class Q_WebServer_HtaccessNotice
{
	/**
	 * @method lines
	 * @static
	 * @param {string} $root the document root of the server
	 * @return {array} one line per site
	 */
	static function lines($root)
	{
		$hosts = (array) Q_Config::get('Q', 'webserver', 'hosts', array());
		$sites = array();
		foreach (array($hosts, (array) Q_Config::get('Q', 'webserver', 'domains', array())) as $list) {
			foreach ($list as $host => $c) {
				if (is_array($c) and !empty($c['root']) and is_string($c['root'])) $sites[rtrim($c['root'], '/\\')][$host] = true;
			}
		}
		if ($root) $sites += array(rtrim((string) $root, '/\\') => array());
		$lines = array();
		foreach ($sites as $dir => $names) {
			$file = $dir . '/.htaccess';
			if (!@is_file($file)) continue;
			$found = self::rules((string) @file_get_contents($file, false, null, 0, 1048576));
			foreach ($names as $host => $x) {
				if (!empty($hosts[$host]['rewrite']) or !empty($hosts[$host]['serverRewrite'])) $found['rewrite'] = 0;
				if (!empty($hosts[$host]['access'])) $found['access'] = 0;
			}
			$what = array();
			if ($found['rewrite']) $what[] = $found['rewrite'] . ' rewrite rule' . ($found['rewrite'] > 1 ? 's' : '');
			if ($found['access']) $what[] = $found['access'] . ' access rule' . ($found['access'] > 1 ? 's' : '');
			if ($what) $lines[] = "$file has " . implode(' and ', $what) . ' that are not applied; see docs/migrate-apache.md';
		}
		return $lines;
	}

	/**
	 * How many rules of a .htaccess file ask for something the server does not do by itself.
	 * @method rules
	 * @static
	 * @param {string} $text
	 * @return {array} "rewrite" and "access" => number
	 */
	static function rules($text)
	{
		$n = array('rewrite' => 0, 'access' => 0);
		foreach (preg_split('/\r\n|\r|\n/', preg_replace('/\\\\\r?\n/', ' ', $text)) as $line) {
			$line = trim($line);
			if (preg_match('/^RewriteRule\s+(?:"[^"]*"|\S+)\s+("[^"]*"|\S+)(?:\s+\[([^\]]*)\])?/i', $line, $m)) {
				$flags = $m[2] ?? '';
				$stops = preg_match('/(?:^|,)\s*(?:F|forbidden|G|gone|R|redirect)\s*(?:=|,|$)/i', $flags);
				$target = trim($m[1], '"');
				if ($stops or ($target !== '-' and !preg_match('#(?:^|/)index\.php(?:[/?].*)?$#', $target))) ++$n['rewrite'];
			} elseif (preg_match('/^(?:AuthType\s|Deny\s+from\s|Require\s+(?!all\s+granted))/i', $line)) {
				++$n['access'];
			}
		}
		return $n;
	}
}
