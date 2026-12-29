<?php
/**
 * What $see() gives, asked again until it is $want, for at most $secs: for
 * what a server writes, starts or ends at a moment of its own. Give the result
 * to check() with the same $want, so that a red case shows what was there.
 */
function eventually($see, $want = true, $secs = 30)
{
	for ($until = microtime(true) + $secs; ; usleep(50000)) {
		clearstatcache();
		$got = $see();
		if ($got === $want or microtime(true) > $until) return $got;
	}
}
