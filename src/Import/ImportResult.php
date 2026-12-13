<?php

declare(strict_types=1);

namespace ParcelMap\Import;

/**
 * Outcome of importing one cadastral unit.
 */
final class ImportResult
{
    /**
     * @param int $parcelCount parcels the database now holds for the unit
     */
    public function __construct(
        public readonly ImportStatus $status,
        public readonly int $parcelCount,
    ) {
    }
}
