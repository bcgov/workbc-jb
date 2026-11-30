<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use WorkBC\AdminV2\App;
use WorkBC\AdminV2\Http\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

// PHP's built-in server (local development): let it serve the built assets itself.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($file) && !str_ends_with($file, '.php')) {
        return false;
    }
}

Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

// The timestamp columns hold Pacific wall-clock time, so the process must run in that zone.
date_default_timezone_set(getenv('TZ') ?: 'America/Vancouver');

(new App(__DIR__))->handle(Request::fromGlobals())->send();
