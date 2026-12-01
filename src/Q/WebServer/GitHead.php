<?php
/**
 * @module Q
 */

/**
 * The commit and release tag of a source checkout, read from its .git files without running git.
 *
 * @class Q_WebServer_GitHead
 * @static
 */
class Q_WebServer_GitHead
{
	/**
	 * The commit at HEAD of the checkout $dir and the highest release tag
	 * (v0.0.*) pointing at it, read from its .git files: no git process. A
	 * server start ran git rev-parse, git status and git describe, and under
	 * load (a node at load 30, 23 GB in swap) those took minutes, so an
	 * instance missed its readiness time (2026-12-01). Returns [sha, tag];
	 * '' for what the files do not say (the caller asks git then).
	 */
	static function read($dir)
	{
		$g = $dir . '/.git';
		if (is_file($g) && preg_match('/^gitdir:\s*(.+)$/m', (string) @file_get_contents($g), $m)) {
			$g = trim($m[1]);
			if ($g !== '' && $g[0] !== '/' && !preg_match('#^[A-Za-z]:#', $g)) $g = $dir . '/' . $g;
		}
		$common = $g;
		if (is_file($g . '/commondir')) {
			$c = trim((string) @file_get_contents($g . '/commondir'));
			$common = ($c !== '' && ($c[0] === '/' || preg_match('#^[A-Za-z]:#', $c))) ? $c : $g . '/' . $c;
		}
		$head = trim((string) @file_get_contents($g . '/HEAD'));
		if ($head === '') return array('', '');
		$packed = (string) @file_get_contents($common . '/packed-refs');
		$sha = $head;
		if (strpos($head, 'ref: ') === 0) {
			$ref = trim(substr($head, 5));
			$sha = trim((string) @file_get_contents($common . '/' . $ref));
			if ($sha === '' && preg_match('/^([0-9a-f]{40,64}) ' . preg_quote($ref, '/') . '$/m', $packed, $m)) $sha = $m[1];
		}
		if (!preg_match('/^[0-9a-f]{40,64}$/', $sha)) return array('', '');
		// Tags at that commit: packed ones (an annotated tag's commit is on the "^" line after it), then loose
		// ones (a lightweight tag holds the commit; an annotated one a tag object, read when it is loose).
		$tags = array();
		$last = '';
		foreach (preg_split('/\r?\n/', $packed) as $l) {
			if (preg_match('#^([0-9a-f]{40,64}) refs/tags/(v0\.0\.\S+)$#', $l, $m)) {
				$last = $m[2];
				if ($m[1] === $sha) $tags[] = $last;
			} elseif ($last !== '' && $l === '^' . $sha) {
				$tags[] = $last;
			} elseif ($l !== '' && $l[0] !== '^') {
				$last = '';
			}
		}
		foreach ((array) @glob($common . '/refs/tags/v0.0.*') as $f) {
			$t = trim((string) @file_get_contents((string) $f));
			if ($t !== $sha && preg_match('/^[0-9a-f]{40}$/', $t) && function_exists('gzuncompress')) {
				$o = @gzuncompress((string) @file_get_contents($common . '/objects/' . substr($t, 0, 2) . '/' . substr($t, 2)));
				$t = is_string($o) && preg_match('/^tag \d+\0object ([0-9a-f]{40})\n/', $o, $m) ? $m[1] : '';
			}
			if ($t === $sha) $tags[] = basename((string) $f);
		}
		usort($tags, 'version_compare');
		return array(substr($sha, 0, 7), $tags ? (string) end($tags) : '');
	}
}
