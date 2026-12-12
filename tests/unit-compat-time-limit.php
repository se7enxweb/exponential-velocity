<?php

/**
 * What ini_get('max_execution_time') answers an application under compat:
 * the limit the server was started with (QBIX_MAX_EXECUTION_TIME, kept by
 * sbin/qbixserver.php before it lifts its own limit), unless the application
 * changed it with ini_set() or set_time_limit().
 *
 *   php tests/unit-compat-time-limit.php
 */

if (!defined('DS')) define('DS', DIRECTORY_SEPARATOR);
define('QBIX_MAX_EXECUTION_TIME', 600);
set_time_limit(0);
require __DIR__ . '/../src/Q.php';
require_once __DIR__ . '/../src/Q/WebServer/Compat.php';

$pass = 0;
$fail = 0;
function check($what, $got, $want)
{
	global $pass, $fail;
	if ($got === $want) { ++$pass; return; }
	++$fail;
	printf("  FAIL  %s\n        got  %s\n        want %s\n", $what, var_export($got, true), var_export($want, true));
}

check('the process itself has no limit', ini_get('max_execution_time'), '0');
check('an application is told the configured limit', Q_WebServer_Compat::_ini_get('max_execution_time'), '600');
check('other keys are the real value', Q_WebServer_Compat::_ini_get('memory_limit'), ini_get('memory_limit'));
Q_WebServer_Compat::_set_time_limit(30);
check('set_time_limit() by the application wins', Q_WebServer_Compat::_ini_get('max_execution_time'), '30');
if (function_exists('pcntl_alarm')) pcntl_alarm(0);
check('the process still has no limit', ini_get('max_execution_time'), '0');

printf("unit-compat-time-limit: %d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
