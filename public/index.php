<?php

declare(strict_types=1);

/**
 * Front controller: every request that is not a static file ends up here.
 *
 * Start locally with:
 *   php -S localhost:8080 -t public public/index.php
 */

use ParcelMap\Config;
use ParcelMap\Http\App;
use ParcelMap\Http\Request;

// A warning printed into the response would corrupt the JSON (and later the binary
// map tiles), and the development php.ini prints them. Problems go to the log instead;
// with the built-in server that is the terminal the server was started in.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// PHP's built-in server runs this script for every request. Returning false
// makes it serve an existing file from public/ (JS, CSS, images) by itself.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $file = is_string($path) ? realpath(__DIR__ . rawurldecode($path)) : false;

    if (
        $file !== false
        && $file !== __FILE__
        && is_file($file)
        && str_starts_with($file, __DIR__ . DIRECTORY_SEPARATOR)
    ) {
        return false;
    }
}

require __DIR__ . '/../src/autoload.php';

(new App(new Config()))->handle(Request::fromGlobals())->send();
