<?php

declare(strict_types=1);

namespace ParcelMap\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * For tests that need real files: a private directory under the system temp
 * folder, removed again with everything in it.
 */
trait TemporaryDirectory
{
    private function createTemporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/parcelmap-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($directory);
    }
}
