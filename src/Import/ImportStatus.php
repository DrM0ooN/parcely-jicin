<?php

declare(strict_types=1);

namespace ParcelMap\Import;

/**
 * What an import run did for one cadastral unit. The value is the word shown on the console.
 */
enum ImportStatus: string
{
    /** A new file was fetched from the CUZK and imported. */
    case Downloaded = 'downloaded';

    /** The file on disk was still current, but the database did not have it yet; imported from disk. */
    case Cached = 'cached';

    /** Both the file on disk and the database are current; nothing was done. */
    case Unchanged = 'unchanged';
}
