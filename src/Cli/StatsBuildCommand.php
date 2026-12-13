<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

use InvalidArgumentException;
use ParcelMap\Storage\UnitStatistics;

/**
 * `php bin/console stats:build` - computes the statistics of every imported
 * cadastral unit again, from the parcels in the database.
 *
 * The import does this by itself for each unit it writes. The command is for
 * a database that was imported before the statistics existed: it brings the
 * database up to date without downloading anything.
 */
final class StatsBuildCommand implements Command
{
    private const USAGE = 'Usage: php bin/console stats:build';

    public function __construct(private readonly UnitStatistics $statistics)
    {
    }

    public function name(): string
    {
        return 'stats:build';
    }

    public function description(): string
    {
        return 'Compute the statistics of the imported cadastral units again (the import does it by itself)';
    }

    public function run(array $args, Output $output): int
    {
        if ($args !== []) {
            throw new InvalidArgumentException(sprintf('Unknown argument "%s". %s', $args[0], self::USAGE));
        }

        $startedAt = hrtime(true);
        $unitCount = $this->statistics->refreshAll();

        if ($unitCount === 0) {
            $output->line('There are no cadastral units in the database yet. Run first: php bin/console import');

            return 1;
        }

        $output->line(sprintf(
            'Statistics computed for %d cadastral unit(s) in %.1f s.',
            $unitCount,
            (hrtime(true) - $startedAt) / 1e9,
        ));

        return 0;
    }
}
