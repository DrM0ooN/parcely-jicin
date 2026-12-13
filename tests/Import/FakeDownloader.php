<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Import;

use ParcelMap\Import\Downloader;
use ParcelMap\Import\DownloadException;
use ParcelMap\Import\DownloadResult;
use ZipArchive;

/**
 * Stands in for the CUZK server in tests: "publishes" CPX files per unit
 * code and behaves like HttpDownloader towards the importer, including the
 * "not modified" answer for a file the client already has.
 */
final class FakeDownloader implements Downloader
{
    /** @var list<string> every URL that was asked for, in order */
    public array $requestedUrls = [];

    /** @var array<int, array{zip: string, lastModified: string}> published files by unit code */
    private array $published = [];

    /** @var array<string, string> Last-Modified of the copy each target path received */
    private array $delivered = [];

    private int $publications = 0;

    /**
     * @param string $serverDirectory where the published ZIP files are kept
     */
    public function __construct(private readonly string $serverDirectory)
    {
    }

    /**
     * Publishes $xml as the file of a cadastral unit, zipped the way the CUZK does it.
     */
    public function publish(int $unitCode, string $xml, string $lastModified): void
    {
        // A new name for every publication, so a file already handed out is never overwritten.
        $zipPath = sprintf('%s/%d-v%d.zip', $this->serverDirectory, $unitCode, ++$this->publications);

        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($unitCode . '.xml', $xml);
        $zip->close();

        $this->published[$unitCode] = ['zip' => $zipPath, 'lastModified' => $lastModified];
    }

    /**
     * Publishes bytes that are not a ZIP archive at all, like a truncated transfer or an error page.
     */
    public function publishGarbage(int $unitCode, string $lastModified): void
    {
        $path = sprintf('%s/%d-garbage.zip', $this->serverDirectory, $unitCode);
        file_put_contents($path, 'this is not a zip archive');

        $this->published[$unitCode] = ['zip' => $path, 'lastModified' => $lastModified];
    }

    public function download(string $url, string $targetPath, bool $force = false): DownloadResult
    {
        $this->requestedUrls[] = $url;

        $unitCode = preg_match('~/(\d+)\.zip$~', $url, $matches) === 1 ? (int) $matches[1] : null;
        $file = $this->published[$unitCode] ?? throw new DownloadException($url, 'expected status 200', 404);

        if (!$force && is_file($targetPath) && ($this->delivered[$targetPath] ?? null) === $file['lastModified']) {
            return new DownloadResult(false, $file['lastModified']);
        }

        if (!is_dir(dirname($targetPath))) {
            mkdir(dirname($targetPath), 0775, true);
        }

        copy($file['zip'], $targetPath);
        $this->delivered[$targetPath] = $file['lastModified'];

        return new DownloadResult(true, $file['lastModified']);
    }
}
