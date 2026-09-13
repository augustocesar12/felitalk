<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$releasePath = dirname(__DIR__).'/.current-release';

if (file_exists($maintenance = dirname(__DIR__).'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $releasePath.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $releasePath.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
