<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use ZipArchive;

/**
 * Imports one cadastral unit: download the file, read it, store the parcels.
 *
 * The three collaborators do the real work; this class only decides what
 * needs doing. The downloaded ZIP stays in the download directory, so later
 * runs can ask the server "has it changed?" instead of fetching it again.
 */
final class ParcelImporter
{
    /** "Katastralni parcely - narodni rozsireni" (CPX), one ZIP per cadastral unit, coordinates in ETRS89. */
    private const SOURCE_URL = 'https://services.cuzk.gov.cz/gml/inspire/cpx/epsg-4258/%d.zip';

    public function __construct(
        private readonly Downloader $downloader,
        private readonly CpxReader $reader,
        private readonly Database $database,
        private readonly ParcelRepository $repository,
        private readonly UnitStatistics $statistics,
        private readonly string $downloadDir,
    ) {
    }

    /**
     * @param bool $force download and import even when nothing has changed
     *
     * @throws DownloadException  when the file cannot be fetched
     * @throws CpxFormatException when the file cannot be read; the unit's previous data stays in the database
     */
    public function import(CadastralUnit $unit, bool $force = false): ImportResult
    {
        $zipPath = sprintf('%s/%d.zip', $this->downloadDir, $unit->code);
        $download = $this->downloader->download(sprintf(self::SOURCE_URL, $unit->code), $zipPath, $force);

        // "Not downloaded" alone does not mean the database is current: it may have been deleted,
        // or an earlier run may have fetched the file and then failed to import it. So the version
        // of the file is compared with the version the database was built from.
        $stored = $this->repository->importedUnit($unit->code);

        if (!$download->downloaded && $stored !== null && $stored['sourceLastModified'] === $download->lastModified) {
            return new ImportResult(ImportStatus::Unchanged, $stored['parcelCount']);
        }

        // The parcels and the statistics computed from them belong together: one transaction
        // around both, so the database never holds new parcels with the figures of the old ones.
        $parcelCount = $this->database->transaction(function () use ($unit, $zipPath, $download): int {
            $parcelCount = $this->repository->replaceUnit(
                $unit,
                $this->reader->read($this->xmlUriInside($zipPath)),
                $download->lastModified,
            );
            $this->statistics->refresh($unit->code);

            return $parcelCount;
        });

        return new ImportResult($download->downloaded ? ImportStatus::Downloaded : ImportStatus::Cached, $parcelCount);
    }

    /**
     * Address of the XML inside the ZIP, in the form PHP's zip:// stream wrapper understands.
     *
     * Reading through zip:// means the XML (239 MB for Jicin) is decompressed
     * on the fly while it is parsed and never written to disk.
     */
    private function xmlUriInside(string $zipPath): string
    {
        $zip = new ZipArchive();
        $opened = $zip->open($zipPath, ZipArchive::RDONLY);

        if ($opened !== true) {
            throw new CpxFormatException(sprintf(
                '%s is not a readable ZIP archive (ZipArchive error %d). Run the import with --force to download it again.',
                $zipPath,
                $opened,
            ));
        }

        try {
            // The archive holds a single file named <code>.xml, but nothing guarantees the name, so look for it.
            $xmlEntries = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);

                if (str_ends_with(strtolower($name), '.xml')) {
                    $xmlEntries[] = $name;
                }
            }
        } finally {
            $zip->close();
        }

        if (count($xmlEntries) !== 1) {
            throw new CpxFormatException(sprintf(
                '%s should contain exactly one XML file, found %d.',
                $zipPath,
                count($xmlEntries),
            ));
        }

        return sprintf('zip://%s#%s', realpath($zipPath), $xmlEntries[0]);
    }
}
