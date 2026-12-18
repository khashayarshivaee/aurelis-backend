<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

// Laravel decodes JSON during capture. Keep this callback opaque until its HMAC passes.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && rtrim(rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0]), '/') === '/api/v1/instagram/webhook') {
    $_SERVER['CONTENT_TYPE'] = 'application/octet-stream';
    unset($_SERVER['HTTP_CONTENT_TYPE']);
}

$app->handleRequest(Request::capture());
