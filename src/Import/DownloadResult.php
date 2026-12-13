<?php

declare(strict_types=1);

namespace ParcelMap\Import;

/**
 * Outcome of Downloader::download().
 */
final class DownloadResult
{
    /**
     * @param bool        $downloaded   true when the file was transferred; false when the server confirmed
     *                                  that the copy on disk is still current
     * @param string|null $lastModified the Last-Modified header of the file on disk, as sent by the server
     */
    public function __construct(
        public readonly bool $downloaded,
        public readonly ?string $lastModified,
    ) {
    }
}
