<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

use InvalidArgumentException;
use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Import\CadastralUnitCatalog;
use ParcelMap\Import\ParcelImporter;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Tiles\TileCache;
use RuntimeException;

/**
 * `bin/console import` - downloads the parcels of the chosen cadastral units
 * from the CUZK and stores them in the database.
 *
 *   php bin/console import                         Jicin and three neighbouring units
 *   php bin/console import --units=659541,641243   the given units
 *   php bin/console import --all                   the whole district (240 units)
 *   php bin/console import --force                 download and import even if nothing changed
 *
 * It can be run again at any time: units whose file has not changed on the
 * server are skipped. When something did change, the map tiles built from
 * the previous data are deleted.
 */
final class ImportCommand implements Command
{
    private const USAGE = 'Usage: php bin/console import [--units=<code>,<code>,... | --all] [--force]';

    /**
     * @param int $pauseMilliseconds wait between two units, so the CUZK server gets requests one at a time
     *                               with a short break in between; tests set it to 0
     */
    public function __construct(
        private readonly CadastralUnitCatalog $catalog,
        private readonly ParcelImporter $importer,
        private readonly Database $database,
        private readonly ParcelRepository $parcels,
        private readonly TileCache $tiles,
        private readonly int $pauseMilliseconds = 200,
    ) {
    }

    public function name(): string
    {
        return 'import';
    }

    public function description(): string
    {
        return 'Download parcels from CUZK into the database (--units=<codes>, --all, --force)';
    }

    public function run(array $args, Output $output): int
    {
        // Wrong arguments throw before anything is downloaded; Application prints the message.
        [$units, $force] = $this->parseArguments($args);

        $output->line(sprintf('Importing %d cadastral unit(s)%s', count($units), $force ? ' (forced)' : ''));
        $output->line();

        $position = 0;
        $failed = 0;
        $parcels = 0;
        $started = microtime(true);
        $progressWidth = strlen((string) count($units));
        $nameWidth = max(array_map(static fn (CadastralUnit $unit): int => strlen(Ascii::fold($unit->name)), $units));

        foreach ($units as $unit) {
            if ($position++ > 0) {
                usleep($this->pauseMilliseconds * 1000);
            }

            $prefix = sprintf(
                '  [%*d/%d] %d %-*s',
                $progressWidth,
                $position,
                count($units),
                $unit->code,
                $nameWidth,
                Ascii::fold($unit->name),
            );
            $unitStarted = microtime(true);

            try {
                $result = $this->importer->import($unit, $force);
            } catch (RuntimeException $e) {
                // Download, file and database problems are RuntimeExceptions. One unit failing
                // (say, a network hiccup) must not throw away the work on the other 239.
                $failed++;
                $output->line(sprintf('%s  FAILED: %s', $prefix, Ascii::fold($e->getMessage())));

                continue;
            }

            $parcels += $result->parcelCount;
            $output->line(sprintf(
                '%s  %6d parcels  %5.1f s  %s',
                $prefix,
                $result->parcelCount,
                microtime(true) - $unitStarted,
                $result->status->value,
            ));
        }

        $output->line();
        $output->line(sprintf(
            '%d unit(s) done, %d failed, %d parcels, %.1f s',
            count($units) - $failed,
            $failed,
            $parcels,
            microtime(true) - $started,
        ));
        $output->line(sprintf(
            // "true" asks for the memory taken from the system, which is what memory_limit is compared with.
            'Peak memory %.1f MiB, database %.1f MiB',
            memory_get_peak_usage(true) / 1024 / 1024,
            $this->database->sizeInBytes() / 1024 / 1024,
        ));

        // Tiles are stored under the data version they were built from. If this import changed
        // anything, the version is a new one and the old tiles can never be served again;
        // deleting them here only frees the disk.
        $outdatedTiles = $this->tiles->prune($this->parcels->dataVersion());

        if ($outdatedTiles > 0) {
            $output->line(sprintf(
                'Removed %d map tile(s) built from the previous data. Build new ones with: php bin/console tiles:build',
                $outdatedTiles,
            ));
        }

        return $failed === 0 ? 0 : 1;
    }

    /**
     * @param list<string> $args
     *
     * @return array{list<CadastralUnit>, bool} the units to import and the --force flag
     */
    private function parseArguments(array $args): array
    {
        $all = false;
        $force = false;
        $codes = null;

        foreach ($args as $arg) {
            if ($arg === '--all') {
                $all = true;
            } elseif ($arg === '--force') {
                $force = true;
            } elseif (str_starts_with($arg, '--units=')) {
                $codes = $this->parseCodes(substr($arg, strlen('--units=')));
            } else {
                throw new InvalidArgumentException(sprintf('Unknown option "%s". %s', $arg, self::USAGE));
            }
        }

        if ($all && $codes !== null) {
            throw new InvalidArgumentException('Use either --all or --units, not both. ' . self::USAGE);
        }

        $units = match (true) {
            $all => $this->catalog->all(),
            $codes !== null => array_map($this->catalog->get(...), $codes),
            default => $this->catalog->defaultSelection(),
        };

        return [$units, $force];
    }

    /**
     * @return list<int> unit codes without duplicates, in the order given
     */
    private function parseCodes(string $list): array
    {
        $codes = [];

        foreach (explode(',', $list) as $code) {
            $code = trim($code);

            if (!ctype_digit($code)) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is not a cadastral unit code. Example: --units=659541,641243',
                    $code,
                ));
            }

            $codes[(int) $code] = (int) $code;
        }

        return array_values($codes);
    }
}
