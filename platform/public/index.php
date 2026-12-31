<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// The PHP version, and on a new server the folders and address rules
require __DIR__.'/../bootstrap/preflight.php';
if (PHP_SAPI !== 'cli-server' && in_array(strtok($_SERVER['REQUEST_URI'], '?'), ['/', '/index.php'], true)) {
    bingwa_rules(__DIR__, 'public');
}

// Most visits are selling phones that ask for work. Those with nothing to do get their answer before the site has to start.
require __DIR__.'/../bootstrap/phones.php';
bingwa_phones();

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
