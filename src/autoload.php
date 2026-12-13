<?php

declare(strict_types=1);

/**
 * Class loading for the application: maps `ParcelMap\Foo\Bar` to `src/Foo/Bar.php` (PSR-4).
 *
 * The app has no runtime dependencies, so this handful of lines is all it
 * needs, and it starts without `composer install`.
 *
 * Composer's own autoloader is deliberately not used here, even when
 * `vendor/` exists. It is there for PHPUnit, and loading it costs every web
 * request about 5 ms: without an opcode cache PHP compiles Composer's class
 * map and PHPUnit's file of helper functions each time. The tests load
 * Composer's autoloader themselves (see phpunit.xml.dist).
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'ParcelMap\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativePath = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relativePath . '.php';

    if (is_file($file)) {
        require $file;
    }
});
