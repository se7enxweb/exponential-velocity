#!/usr/bin/env php
<?php

/**
 * Q_WebServer::isBlocked() without a server: the folders and files that are never sent, whatever their type, and the
 * neighbours that still are.
 *
 *   php tests/unit-blocked-paths.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer.php';

$pass = 0; $fail = 0;
foreach (array(
	'/local/logs/access.log' => true,
	'/local/logs/access.log.2026-01-01.zip' => true,
	'/local/logs/error.log.2026-01-01.zip' => true,
	'/settings/site.ini' => true,
	'/composer.json' => true,
	'/.env' => true,
	'/local/templates/main/style.css' => false,
	'/local/logs.css' => false,
	'/other.example/local/logs/access.log.2026-01-01.zip' => true,
	'/downloads/local/logs/a.zip' => false,
	'/.well-known/security.txt' => false,
	'/var/site/storage/images/a.png' => false,
) as $path => $want) {
	if (Q_WebServer::isBlocked($path) === $want) { ++$pass; continue; }
	++$fail;
	echo "  FAIL  $path: " . ($want ? 'must not be sent' : 'must be sent') . "\n";
}
echo ($fail ? 'FAIL' : 'PASS') . ": unit-blocked-paths, $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
