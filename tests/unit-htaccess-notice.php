<?php

/**
 * The start names a site whose .htaccess has rules that the settings do not have.
 *
 *   php tests/unit-htaccess-notice.php
 */

require __DIR__ . '/fixtures/race-harness.php';
require_once dirname(__DIR__) . '/src/Q/WebServer/HtaccessNotice.php';
$n = function ($t) { return array_values(Q_WebServer_HtaccessNotice::rules($t)); };
$front = "RewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule . /index.php [L]\n";
check('a front controller needs nothing', $n($front), array(0, 0));
check('...with a query', $n("RewriteRule ^(.*)$ index.php?q=$1 [L,QSA]\nRewriteRule .* - [E=A:%{HTTP:Authorization}]"), array(0, 0));
check('a block, gone, a redirect, another script', $n("RewriteRule ^a - [F]\r\n rewriterule ^b - [NC,G]\nRewriteRule ^c /index.php [R=301,L]\nRewriteRule ^d e.php"), array(4, 0));
check('a comment is no rule', $n("# RewriteRule ^a - [F]\n#Require all denied"), array(0, 0));
check('access', $n("AuthType Basic\nRequire valid-user\nDeny from all\nRequire all granted\nRequire all denied"), array(0, 4));

list($base, $root) = rh_setup('htn');
file_put_contents("$root/index.html", 'ok');
file_put_contents("$root/.htaccess", $front);
rh_get(rh_start('front', array('Q' => array('x' => 1)), 1), '/');   // answered: the start is over
check('no line for a front controller', strpos(rh_log('front'), 'Notice:'), false);
file_put_contents("$root/.htaccess", $front . "RewriteRule ^private/ - [F]\nRequire all denied\n");
mkdir("$base/two");
file_put_contents("$base/two/.htaccess", "RewriteRule ^x - [F]\n");
rh_start('two', array('Q' => array('webserver' => array('hosts' => array('two.test' => array('root' => "$base/two"))))), 1);
rh_says('two', 'Notice:', 2);
$log = rh_log('two');
check('one line for each site', substr_count($log, 'Notice:'), 2);
check('the numbers', strpos($log, '/.htaccess has 1 rewrite rule and 1 access rule that are not applied') !== false, true);
rh_get(rh_start('set', array('Q' => array('webserver' => array('hosts' => array('a.test' => array('root' => $root,
	'access' => array('deny' => array(array('dir' => 'private/'))), 'rewrite' => array(array('dir' => '', 'rules' => array()))))))), 1), '/');
check('no line where the settings have such rules', strpos(rh_log('set'), 'Notice:'), false);
rh_finish();
