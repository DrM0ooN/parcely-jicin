<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use RuntimeException;

/**
 * A file could not be downloaded. The message always says which URL and,
 * when the server answered at all, with which HTTP status.
 */
final class DownloadException extends RuntimeException
{
    public function __construct(
        public readonly string $url,
        string $reason,
        public readonly ?int $status = null,
    ) {
        parent::__construct($status === null
            ? sprintf('Download of %s failed: %s', $url, $reason)
            : sprintf('Download of %s failed with HTTP %d: %s', $url, $status, $reason));
    }
}
