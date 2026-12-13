<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

use InvalidArgumentException;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Tiles\Tile;
use ParcelMap\Tiles\TileBuilder;
use ParcelMap\Tiles\TileCache;
use ParcelMap\Tiles\ZoomPolicy;

/**
 * `bin/console tiles:build` - builds every map tile of the imported area ahead of time.
 *
 *   php bin/console tiles:build           build the tiles that are not in the cache yet
 *   php bin/console tiles:build --force   build all of them again
 *
 * The web application can build a missing tile on request, but PHP's
 * built-in server handles one request at a time: twenty tiles of a first map
 * view built one after another would be felt. With the tiles prepared, every
 * request is a file read.
 *
 * The command also prints how many tiles each zoom has and how large they
 * are. Those numbers are what the zoom rules in ZoomPolicy are tuned by.
 *
 * A zoom of a whole district takes minutes, so while one is being built a
 * line now and then says how far it is.
 */
final class TilesBuildCommand implements Command
{
    private const USAGE = 'Usage: php bin/console tiles:build [--force]';

    /** How many of the largest tiles are listed at the end. */
    private const LARGEST_LISTED = 5;

    /** A tile above this size (before compression) is slow to draw; the summary points such tiles out. */
    private const LARGE_TILE_BYTES = 500 * 1024;

    /**
     * @param float $progressSeconds after this long without a printed line, the next finished tile prints one
     */
    public function __construct(
        private readonly ParcelRepository $parcels,
        private readonly TileBuilder $builder,
        private readonly TileCache $cache,
        private readonly ZoomPolicy $policy,
        private readonly float $progressSeconds = 10.0,
    ) {
    }

    public function name(): string
    {
        return 'tiles:build';
    }

    public function description(): string
    {
        return 'Build all map tiles of the imported area ahead of time (--force rebuilds existing ones)';
    }

    public function run(array $args, Output $output): int
    {
        $force = $this->parseArguments($args);

        $version = $this->parcels->dataVersion();
        $extent = $this->parcels->summary()['extent'];

        if ($version === null || $extent === null) {
            $output->line('There are no parcels in the database yet. Run first: php bin/console import');

            return 1;
        }

        $output->line(sprintf(
            'Building tiles for zooms %d-%d, data version %s%s',
            $this->policy->minZoom,
            $this->policy->maxZoom,
            $version,
            $force ? ' (forced)' : '',
        ));

        $removed = $this->cache->prune($version);

        if ($removed > 0) {
            $output->line(sprintf('Removed %d tile(s) built from older data.', $removed));
        }

        $output->line();
        $output->line('  zoom   tiles   empty   built    raw KiB   gzip KiB   largest KiB   seconds');

        $started = microtime(true);
        $total = ['tiles' => 0, 'empty' => 0, 'built' => 0, 'raw' => 0, 'gzip' => 0, 'largest' => 0];
        $largest = [];

        for ($zoom = $this->policy->minZoom; $zoom <= $this->policy->maxZoom; $zoom++) {
            $zoomStarted = microtime(true);
            $lastLineAt = $zoomStarted;
            $tileCount = iterator_count(Tile::covering($extent, $zoom));
            $row = ['tiles' => 0, 'empty' => 0, 'built' => 0, 'raw' => 0, 'gzip' => 0, 'largest' => 0];

            foreach (Tile::covering($extent, $zoom) as $tile) {
                $compressed = $force ? null : $this->cache->read($version, $tile->zoom, $tile->x, $tile->y);

                if ($compressed === null) {
                    $raw = $this->builder->build($tile);
                    $compressed = $this->cache->write($version, $tile->zoom, $tile->x, $tile->y, $raw);
                    $rawSize = strlen($raw);
                    $row['built']++;
                } else {
                    // Cached by an earlier run or by the web application; only its size is needed here.
                    $rawSize = $compressed === '' ? 0 : strlen((string) gzdecode($compressed));
                }

                $row['tiles']++;
                $row['empty'] += $rawSize === 0 ? 1 : 0;
                $row['raw'] += $rawSize;
                $row['gzip'] += strlen($compressed);
                $row['largest'] = max($row['largest'], $rawSize);

                $largest[] = [$rawSize, strlen($compressed), sprintf('%d/%d/%d', $tile->zoom, $tile->x, $tile->y)];

                if (count($largest) > 2 * self::LARGEST_LISTED) {
                    $largest = $this->keepLargest($largest);
                }

                $now = microtime(true);

                if ($row['tiles'] < $tileCount && $now - $lastLineAt >= $this->progressSeconds) {
                    $output->line(sprintf(
                        '       ... zoom %d: %d of %d tiles, %.0f s',
                        $zoom,
                        $row['tiles'],
                        $tileCount,
                        $now - $zoomStarted,
                    ));
                    $lastLineAt = $now;
                }
            }

            $output->line($this->formatRow(sprintf('%6d', $zoom), $row, microtime(true) - $zoomStarted));

            foreach ($row as $key => $value) {
                $total[$key] = $key === 'largest' ? max($total[$key], $value) : $total[$key] + $value;
            }
        }

        $output->line($this->formatRow(' total', $total, microtime(true) - $started));
        $output->line();
        $output->line('Largest tiles before compression:');

        $tooLarge = 0;

        foreach ($this->keepLargest($largest) as [$rawSize, $gzipSize, $address]) {
            $output->line(sprintf('  %-16s %8.1f KiB   (%.1f KiB gzip)', $address, $rawSize / 1024, $gzipSize / 1024));
            $tooLarge += $rawSize > self::LARGE_TILE_BYTES ? 1 : 0;
        }

        if ($tooLarge > 0) {
            $output->line(sprintf(
                'Note: at least %d tile(s) exceed %d KiB before compression; consider stricter zoom rules.',
                $tooLarge,
                self::LARGE_TILE_BYTES / 1024,
            ));
        }

        $output->line();
        // "true" asks for the memory taken from the system, which is what memory_limit is compared with.
        $output->line(sprintf('Peak memory %.1f MiB', memory_get_peak_usage(true) / 1024 / 1024));

        return 0;
    }

    /**
     * @param list<string> $args
     *
     * @return bool the --force flag
     */
    private function parseArguments(array $args): bool
    {
        $force = false;

        foreach ($args as $arg) {
            if ($arg !== '--force') {
                throw new InvalidArgumentException(sprintf('Unknown option "%s". %s', $arg, self::USAGE));
            }

            $force = true;
        }

        return $force;
    }

    /**
     * @param array{tiles: int, empty: int, built: int, raw: int, gzip: int, largest: int} $row
     */
    private function formatRow(string $label, array $row, float $seconds): string
    {
        return sprintf(
            '%s %7d %7d %7d %10.1f %10.1f %13.1f %9.1f',
            $label,
            $row['tiles'],
            $row['empty'],
            $row['built'],
            $row['raw'] / 1024,
            $row['gzip'] / 1024,
            $row['largest'] / 1024,
            $seconds,
        );
    }

    /**
     * @param list<array{int, int, string}> $tiles [size before compression, size after, address]
     *
     * @return list<array{int, int, string}> the largest few, largest first
     */
    private function keepLargest(array $tiles): array
    {
        usort($tiles, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_slice($tiles, 0, self::LARGEST_LISTED);
    }
}
