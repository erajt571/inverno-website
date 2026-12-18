<?php

// Local browser fixture behind a loopback-only test proxy. Never use as a deployment entry point.
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== 'sql' || getenv('DB_DATABASE') !== 'inverno_testing') {
    exit;
}
if (! in_array($_SERVER['HTTP_HOST'], ['shop.inverno.test', 'studio.inverno.test'], true)) {
    http_response_code(404);
    exit;
}
if (preg_match('#^/build/assets/[\w-]+\.(css|js)$#', $_SERVER['REQUEST_URI'], $m)) {
    header('Content-Type: '.($m[1] === 'css' ? 'text/css' : 'text/javascript'));
    readfile(__DIR__.'/../public'.$_SERVER['REQUEST_URI']);
    exit;
}
// The host serves public/ directly; this stands in for it for the one static file there.
if ($_SERVER['REQUEST_URI'] === '/favicon.ico') {
    header('Content-Type: image/x-icon');
    readfile(__DIR__.'/../public/favicon.ico');
    exit;
}
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = '443';
require __DIR__.'/../public/index.php';
