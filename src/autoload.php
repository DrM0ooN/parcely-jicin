<?php

declare(strict_types=1);

/**
 * Class loading for the whole application.
 *
 * The app has no runtime dependencies, so it must start with plain PHP and no
 * `composer install`. Composer's autoloader is used when it exists (it is only
 * needed for dev tools such as PHPUnit); otherwise a minimal PSR-4 loader maps
 * `ParcelMap\Foo\Bar` to `src/Foo/Bar.php`.
 */

$composerAutoload = __DIR__ . '/../vendor/autoload.php';

if (is_file($composerAutoload)) {
    require $composerAutoload;

    return;
}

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
