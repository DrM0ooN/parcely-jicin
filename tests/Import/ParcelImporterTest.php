<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Import;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Import\CpxFormatException;
use ParcelMap\Import\CpxReader;
use ParcelMap\Import\DownloadException;
use ParcelMap\Import\ImportStatus;
use ParcelMap\Import\ParcelImporter;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use ParcelMap\Tests\TemporaryDirectory;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The whole path of one unit - ZIP on disk, zip:// stream, parser, database -
 * with only the network replaced by FakeDownloader.
 */
final class ParcelImporterTest extends TestCase
{
    use TemporaryDirectory;

    private const FIXTURE = __DIR__ . '/../fixtures/cpx-sample.xml';
    private const JICIN = 659541;
    private const MONDAY = 'Mon, 07 Dec 2026 10:00:00 GMT';
    private const TUESDAY = 'Tue, 08 Dec 2026 10:00:00 GMT';

    private string $directory;
    private FakeDownloader $server;
    private Database $database;
    private ParcelImporter $importer;
    private CadastralUnit $jicin;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory();
        mkdir($this->directory . '/server');

        $this->server = new FakeDownloader($this->directory . '/server');
        $this->server->publish(self::JICIN, (string) file_get_contents(self::FIXTURE), self::MONDAY);

        $this->database = new Database(Database::IN_MEMORY);
        $this->importer = $this->importerFor($this->database);
        $this->jicin = new CadastralUnit(self::JICIN, 'Jičín');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testDownloadsTheFileOfTheUnitAndStoresItsParcels(): void
    {
        $result = $this->importer->import($this->jicin);

        self::assertSame(ImportStatus::Downloaded, $result->status);
        self::assertSame(3, $result->parcelCount);
        self::assertSame(
            ['https://services.cuzk.gov.cz/gml/inspire/cpx/epsg-4258/659541.zip'],
            $this->server->requestedUrls,
        );
        self::assertFileExists($this->directory . '/downloads/659541.zip');

        self::assertSame([61816674010, 99632534010, 104201967010], $this->parcelIds());

        $unit = $this->database->pdo()->query('SELECT * FROM cadastral_unit')->fetch();
        self::assertSame(self::JICIN, $unit['code']);
        self::assertSame(3, $unit['parcel_count']);
        self::assertSame(self::MONDAY, $unit['source_last_modified']);
        self::assertStringStartsWith('{"type":"MultiPolygon"', $unit['outline']);
    }

    public function testASecondRunDoesNothing(): void
    {
        $this->importer->import($this->jicin);

        // If the second run imported again, this row would be back.
        $this->database->pdo()->exec('DELETE FROM parcel WHERE id = 99632534010');

        $result = $this->importer->import($this->jicin);

        self::assertSame(ImportStatus::Unchanged, $result->status);
        self::assertSame(3, $result->parcelCount, 'reports what the database holds for the unit');
        self::assertSame([61816674010, 104201967010], $this->parcelIds());
    }

    public function testForceImportsAgainEvenIfNothingChanged(): void
    {
        $this->importer->import($this->jicin);
        $this->database->pdo()->exec('DELETE FROM parcel_bbox WHERE id = 99632534010');
        $this->database->pdo()->exec('DELETE FROM parcel WHERE id = 99632534010');

        $result = $this->importer->import($this->jicin, force: true);

        self::assertSame(ImportStatus::Downloaded, $result->status);
        self::assertSame([61816674010, 99632534010, 104201967010], $this->parcelIds());
    }

    public function testAFileAlreadyOnDiskIsImportedIntoAnEmptyDatabaseWithoutDownloading(): void
    {
        $this->importer->import($this->jicin);

        // The database was deleted, the downloads were kept.
        $freshDatabase = new Database(Database::IN_MEMORY);
        $result = $this->importerFor($freshDatabase)->import($this->jicin);

        self::assertSame(ImportStatus::Cached, $result->status);
        self::assertSame(3, $result->parcelCount);
        self::assertSame(3, (int) $freshDatabase->pdo()->query('SELECT COUNT(*) FROM parcel')->fetchColumn());
    }

    public function testAChangedFileOnTheServerReplacesTheUnit(): void
    {
        $this->importer->import($this->jicin);

        // On Tuesday parcel 2388 no longer exists.
        $this->server->publish(self::JICIN, $this->fixtureWithoutParcel('104201967010'), self::TUESDAY);

        $result = $this->importer->import($this->jicin);

        self::assertSame(ImportStatus::Downloaded, $result->status);
        self::assertSame(2, $result->parcelCount);
        self::assertSame([61816674010, 99632534010], $this->parcelIds());
        self::assertSame(
            self::TUESDAY,
            $this->database->pdo()->query('SELECT source_last_modified FROM cadastral_unit')->fetchColumn(),
        );
    }

    public function testTheImportAlsoComputesTheStatisticsOfTheUnit(): void
    {
        $this->importer->import($this->jicin);

        self::assertSame(
            ['BuiltUpArea' => 5, 'Garden' => 132, 'OtherArea' => 125],
            $this->areasByLandType(),
        );
        // The outline in the fixture is a square from 15.30 to 15.42 and from 50.40 to 50.48;
        // the name of the unit goes to its centre.
        $label = $this->database->pdo()->query('SELECT label_lon, label_lat FROM unit_statistics')->fetch();
        self::assertEqualsWithDelta(15.36, $label['label_lon'], 0.000001);
        self::assertEqualsWithDelta(50.44, $label['label_lat'], 0.000001);
    }

    public function testAChangedFileAlsoChangesTheStatistics(): void
    {
        $this->importer->import($this->jicin);

        // On Tuesday parcel 2388 (other area, 125 m2) no longer exists.
        $this->server->publish(self::JICIN, $this->fixtureWithoutParcel('104201967010'), self::TUESDAY);
        $this->importer->import($this->jicin);

        self::assertSame(['BuiltUpArea' => 5, 'Garden' => 132], $this->areasByLandType());
    }

    public function testAnUnreadableFileLeavesThePreviousDataInPlace(): void
    {
        $this->importer->import($this->jicin);
        $this->server->publishGarbage(self::JICIN, self::TUESDAY);

        try {
            $this->importer->import($this->jicin);
            self::fail('A broken archive must be reported.');
        } catch (CpxFormatException $e) {
            self::assertStringContainsString('659541.zip', $e->getMessage());
        }

        self::assertSame([61816674010, 99632534010, 104201967010], $this->parcelIds());
    }

    public function testAFileCutOffInTheMiddleLeavesThePreviousDataInPlace(): void
    {
        $this->importer->import($this->jicin);

        $xml = (string) file_get_contents(self::FIXTURE);
        $this->server->publish(self::JICIN, substr($xml, 0, (int) strpos($xml, '<cp:label>2388')), self::TUESDAY);

        try {
            $this->importer->import($this->jicin);
            self::fail('Broken XML must be reported.');
        } catch (CpxFormatException $e) {
            self::assertStringContainsString('not valid XML', $e->getMessage());
        }

        // Two parcels of the broken file had already been read when the error came; none of it was kept.
        self::assertSame([61816674010, 99632534010, 104201967010], $this->parcelIds());
        self::assertSame(
            self::MONDAY,
            $this->database->pdo()->query('SELECT source_last_modified FROM cadastral_unit')->fetchColumn(),
        );
    }

    public function testAFailedDownloadIsPassedOn(): void
    {
        $this->expectException(DownloadException::class);
        $this->expectExceptionMessage('641243.zip');

        // Nothing is published for Holin.
        $this->importer->import(new CadastralUnit(641243, 'Holín'));
    }

    /**
     * @return array<string, int> land type => square metres, as stored for the statistics
     */
    private function areasByLandType(): array
    {
        return $this->database->pdo()
            ->query('SELECT land_type, area_m2 FROM unit_land_type ORDER BY land_type')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function importerFor(Database $database): ParcelImporter
    {
        return new ParcelImporter(
            $this->server,
            new CpxReader(),
            $database,
            new ParcelRepository($database),
            new UnitStatistics($database),
            $this->directory . '/downloads',
        );
    }

    private function fixtureWithoutParcel(string $id): string
    {
        $xml = preg_replace(
            '~<base:member>\s*<cp-ext:CadastralParcel gml:id="CPX\.' . $id . '".*?</base:member>~s',
            '',
            (string) file_get_contents(self::FIXTURE),
            1,
            $replacements,
        );
        self::assertSame(1, $replacements);

        return (string) $xml;
    }

    /**
     * @return list<int>
     */
    private function parcelIds(): array
    {
        return $this->database->pdo()->query('SELECT id FROM parcel ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }
}
