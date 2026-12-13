<?php

declare(strict_types=1);

namespace ParcelMap;

/**
 * Filesystem layout of the project in one place.
 *
 * Everything the application generates (downloads, database, tile cache)
 * lives under `var/`, which is not versioned. The location can be moved with
 * the PARCELMAP_VAR_DIR environment variable, e.g. to a faster disk.
 */
final class Config
{
    public readonly string $projectDir;
    public readonly string $varDir;

    public function __construct(?string $projectDir = null, ?string $varDir = null)
    {
        $this->projectDir = $projectDir ?? dirname(__DIR__);

        $envVarDir = getenv('PARCELMAP_VAR_DIR');
        $this->varDir = $varDir
            ?? ($envVarDir !== false && $envVarDir !== '' ? $envVarDir : $this->projectDir . '/var');
    }

    public function publicDir(): string
    {
        return $this->projectDir . '/public';
    }

    /** Small versioned data files: the list of cadastral units and the code lists. */
    public function resourcesDir(): string
    {
        return $this->projectDir . '/resources';
    }

    /** Raw files downloaded from ČÚZK, kept so a re-import does not download again. */
    public function downloadDir(): string
    {
        return $this->varDir . '/downloads';
    }

    public function databasePath(): string
    {
        return $this->varDir . '/parcels.sqlite';
    }

    public function tileCacheDir(): string
    {
        return $this->varDir . '/tiles';
    }
}
