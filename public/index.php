<?php

use App\Http\Support\EarlyBodyGuard;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Refuse an oversized JSON body before Laravel decodes it (see App\Http\Support\EarlyBodyGuard).
if (EarlyBodyGuard::tooLarge($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null,
    static fn (int $max) => file_get_contents('php://input', false, null, 0, $max))) {
    EarlyBodyGuard::refuse();

    return;
}

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
