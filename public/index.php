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
use ParcelMap\Tiles\CachedTileEndpoint;
use ParcelMap\Tiles\TileCache;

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

$config = new Config();
$request = Request::fromGlobals();

// A map tile that is already in the cache is answered here, before the application with its
// routes is put together: a map view asks for about twenty tiles and each one should cost as
// little as possible. Every other request goes the regular way.
$response = str_starts_with($request->path, '/tiles/')
    ? (new CachedTileEndpoint(new TileCache($config->tileCacheDir())))->handle($request)
    : null;

$response ??= (new App($config))->handle($request);

$response->send();
