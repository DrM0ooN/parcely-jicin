<?php

declare(strict_types=1);

namespace ParcelMap\Import;

/**
 * Fetches a remote file to disk.
 *
 * An interface because the importer must be testable without the network:
 * tests plug in a downloader that copies a prepared file instead.
 */
interface Downloader
{
    /**
     * Makes sure $targetPath holds the current content of $url.
     *
     * A file that is already there is only transferred again when the server
     * says it has changed - unless $force is set.
     *
     * @throws DownloadException when the file cannot be fetched
     */
    public function download(string $url, string $targetPath, bool $force = false): DownloadResult;
}
