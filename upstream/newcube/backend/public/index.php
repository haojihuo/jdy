<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
(require_once __DIR__.'/../bootstrap/app.php')
// jdy2-partner: I terminate tripwire —— Jdy2ActivityPing 在 terminate 阶段打点，依赖 handleRequest 先 send 响应再 terminate
    ->handleRequest(Request::capture());
