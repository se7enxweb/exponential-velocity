<?php

/**
 * A second generation marker (Q.web.cache.generationFiles) empties the
 * response cache of a running server as the first one does.
 *
 * In a cluster each server keeps its own response cache, and its own
 * generationFile is moved only by purges made on that server. The purge state
 * the servers share is named in generationFiles: a purge made on any server
 * rewrites it, and this server's copy of every page is gone within a second.
 *
 * Asserted against a running server with the cache on:
 *   - a page is cached, and a change behind it is not seen (the premise);
 *   - the shared marker is rewritten the way an application writes it (a new
 *     file renamed over the old one): the next request renders afresh;
 *   - the server's own marker untouched all along.
 *
 *   php tests/unit-cache-generation-shared-marker.php
 */

require __DIR__ . '/fixtures/race-harness.php';
rh_require_pool();
list($base, $root) = rh_setup('cache-generation-shared');

$data = $base . DS . 'data.txt';
file_put_contents($root . DS . 'page.php', '<?php header("Cache-Control: public, max-age=300"); echo file_get_contents(' . var_export($data, true) . ');');
file_put_contents($data, 'first');

$cacheDir = $base . DS . 'cache';
$own = $cacheDir . DS . '.generation';
$sharedDir = $base . DS . 'shared';
@mkdir($sharedDir, 0755, true);
$shared = $sharedDir . DS . 'state.ser';
file_put_contents($shared, serialize(array('generation' => 1)));
touch($shared, time() - 60);
$port = rh_start('cgs', array('Q' => array('web' => array('cache' => array(
	'enabled' => true, 'dir' => $cacheDir, 'defaultTtl' => 300,
	'generationFiles' => array($shared),
	'apcu' => array('enabled' => false),
)))), 2);

function page($port) { $r = rh_get($port, '/page.php'); return trim($r['body']) . ' ' . ($r['headers']['x-cache'] ?? 'MISS'); }

check('the first request renders the page', page($port), 'first MISS');
check('the second is served from the cache', page($port), 'first HIT');

file_put_contents($data, 'second');
check('a change behind a cached page is not seen while the entry lives (the premise)', page($port), 'first HIT');

$ownBefore = @filemtime($own);
sleep(1);
// As another server's purge writes it: a new file renamed over the old one.
file_put_contents($shared . '.tmp', serialize(array('generation' => 2)));
rename($shared . '.tmp', $shared);
clearstatcache();
sleep(1);   // the server reads the markers at most once a second
check('after the shared marker is rewritten the next request renders afresh', page($port), 'second MISS');
check('...and the new version is what is cached from then on', page($port), 'second HIT');
clearstatcache();
check('the server\'s own marker was not touched', @filemtime($own), $ownBefore);

file_put_contents($data, 'third');
check('an untouched shared marker changes nothing', page($port), 'second HIT');

rh_finish();
