<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Finished tiles on disk: <directory>/<data version>/<zoom>/<x>/<y>.mvt.gz
 *
 * Tiles are stored already gzip-compressed, exactly as they are sent, so
 * serving one is a single file read.
 *
 * The data version is part of the path. After an import the version is a
 * new one, and with it the folder: tiles built from older data can then
 * never be served by mistake, even if nobody deleted them yet.
 *
 * A tile with nothing in it is stored as a file of zero bytes. Remembering
 * "empty" is as valuable as remembering a full tile, because finding it out
 * costs the same database query.
 *
 * Positions are plain integers here, not Tile objects: this class sits on
 * the shortest path of the application (see public/index.php) and is kept
 * free of anything that would have to be loaded with it.
 */
final class TileCache
{
    /**
     * Measured on real tiles: level 9 makes them 0.2 % smaller than level 6 and takes 2.5 times as long.
     */
    private const GZIP_LEVEL = 6;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * @return string|null the compressed tile; an empty string for a tile known to be empty; null when not cached
     */
    public function read(string $version, int $zoom, int $x, int $y): ?string
    {
        $path = $this->path($version, $zoom, $x, $y);

        if (!is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);

        return $bytes === false ? null : $bytes;
    }

    public function has(string $version, int $zoom, int $x, int $y): bool
    {
        return is_file($this->path($version, $zoom, $x, $y));
    }

    /**
     * Compresses a tile and stores it.
     *
     * @param string $tile the tile as TileBuilder made it; an empty string for an empty tile
     *
     * @return string what was stored and what read() will return from now on
     */
    public function write(string $version, int $zoom, int $x, int $y, string $tile): string
    {
        $compressedTile = $tile === '' ? '' : gzencode($tile, self::GZIP_LEVEL);
        $path = $this->path($version, $zoom, $x, $y);
        $folder = dirname($path);

        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException('Cannot create the tile cache folder: ' . $folder);
        }

        // Written under another name and renamed, so a reader never sees a half-written tile.
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.part';

        if (file_put_contents($temporary, $compressedTile) === false || !rename($temporary, $path)) {
            throw new RuntimeException('Cannot write the tile: ' . $path);
        }

        return $compressedTile;
    }

    /**
     * Deletes the tiles of every data version except $keepVersion.
     *
     * @param string|null $keepVersion null deletes everything
     *
     * @return int number of tiles deleted
     */
    public function prune(?string $keepVersion): int
    {
        if (!is_dir($this->directory)) {
            return 0;
        }

        $deleted = 0;

        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            // Only folders named like a data version are touched; anything else was not put here by this class.
            if (!$entry->isDir() || !ctype_digit($entry->getFilename()) || $entry->getFilename() === $keepVersion) {
                continue;
            }

            $deleted += $this->deleteFolder($entry->getPathname());
        }

        return $deleted;
    }

    private function path(string $version, int $zoom, int $x, int $y): string
    {
        // The version arrives from a URL. Digits only means it can never point outside the cache folder.
        if (!ctype_digit($version) || $zoom < 0 || $x < 0 || $y < 0) {
            throw new InvalidArgumentException('Not a valid tile address.');
        }

        return sprintf('%s/%s/%d/%d/%d.mvt.gz', $this->directory, $version, $zoom, $x, $y);
    }

    /**
     * @return int number of files deleted
     */
    private function deleteFolder(string $folder): int
    {
        $files = 0;
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
                $files++;
            }
        }

        rmdir($folder);

        return $files;
    }
}
