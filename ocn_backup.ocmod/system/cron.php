<?php
// Run from the store root. The stock 4.1.0.4 cron entry point omits Composer.
if (PHP_SAPI !== 'cli' || realpath(getcwd() . '/extension/ocn_backup/system') !== __DIR__) {
    exit(1);
}
require_once getcwd() . '/config.php';
require_once DIR_STORAGE . 'vendor/autoload.php';
$_SERVER += [
    'HTTP_HOST' => parse_url(HTTP_SERVER, PHP_URL_HOST),
    'HTTPS' => parse_url(HTTP_SERVER, PHP_URL_SCHEME) === 'https' ? 'on' : '',
    'REQUEST_URI' => '/cron.php', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1',
    'SERVER_PORT' => parse_url(HTTP_SERVER, PHP_URL_SCHEME) === 'https' ? 443 : 80
];
$_SERVER['PHP_SELF'] = '/cron.php';
require getcwd() . '/cron.php';
