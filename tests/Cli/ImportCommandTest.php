<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Cli;

use InvalidArgumentException;
use ParcelMap\Cli\ImportCommand;
use ParcelMap\Cli\Output;
use ParcelMap\Config;
use ParcelMap\Import\CadastralUnitCatalog;
use ParcelMap\Import\CpxReader;
use ParcelMap\Import\ParcelImporter;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use ParcelMap\Tests\Import\FakeDownloader;
use ParcelMap\Tests\TemporaryDirectory;
use ParcelMap\Tiles\TileCache;
use PHPUnit\Framework\TestCase;

/**
 * Runs the command the way bin/console does, with the network replaced by
 * FakeDownloader. Only the file of Jicin (659541) is "on the server"; every
 * other unit fails to download, which is handy for testing failures.
 */
final class ImportCommandTest extends TestCase
{
    use TemporaryDirectory;

    private string $directory;
    private FakeDownloader $server;
    private Database $database;
    private ImportCommand $command;
    private TileCache $tiles;

    /** @var resource */
    private $console;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory();
        mkdir($this->directory . '/server');

        $this->server = new FakeDownloader($this->directory . '/server');
        $this->server->publish(
            659541,
            (string) file_get_contents(__DIR__ . '/../fixtures/cpx-sample.xml'),
            'Mon, 07 Dec 2026 10:00:00 GMT',
        );

        $this->database = new Database(Database::IN_MEMORY);
        $this->command = new ImportCommand(
            new CadastralUnitCatalog((new Config())->resourcesDir() . '/cadastral-units.csv'),
            new ParcelImporter(
                $this->server,
                new CpxReader(),
                $this->database,
                new ParcelRepository($this->database),
                new UnitStatistics($this->database),
                $this->directory . '/downloads',
            ),
            $this->database,
            new ParcelRepository($this->database),
            $this->tiles = new TileCache($this->directory . '/tiles'),
            pauseMilliseconds: 0,
        );
        $this->console = fopen('php://memory', 'w+b');
    }

    protected function tearDown(): void
    {
        fclose($this->console);
        $this->removeDirectory($this->directory);
    }

    public function testImportsTheGivenUnitAndPrintsOneLineForIt(): void
    {
        $exitCode = $this->runCommand(['--units=659541']);

        self::assertSame(0, $exitCode);
        self::assertSame(3, $this->parcelsInDatabase());

        $printed = $this->printed();
        self::assertMatchesRegularExpression('~\[1/1\] 659541 Jicin\s+3 parcels\s+\d+\.\d s\s+downloaded~', $printed);
        self::assertStringContainsString('1 unit(s) done, 0 failed, 3 parcels', $printed);
        self::assertMatchesRegularExpression('~Peak memory \d+\.\d MiB, database \d+\.\d MiB~', $printed);
        self::assertMatchesRegularExpression('~^[\r\n\x20-\x7E]*$~', $printed, 'console output is ASCII only');
    }

    public function testASecondRunReportsTheUnitAsUnchanged(): void
    {
        $this->runCommand(['--units=659541']);
        $exitCode = $this->runCommand(['--units=659541']);

        self::assertSame(0, $exitCode);
        self::assertMatchesRegularExpression('~3 parcels\s+\d+\.\d s\s+unchanged~', $this->printed());
    }

    public function testForceImportsAgain(): void
    {
        $this->runCommand(['--units=659541']);
        ftruncate($this->console, 0);
        rewind($this->console);

        $exitCode = $this->runCommand(['--units=659541', '--force']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('downloaded', $this->printed());
        self::assertStringNotContainsString('unchanged', $this->printed());
    }

    public function testAnImportThatChangesTheDataRemovesTheOldMapTiles(): void
    {
        $this->tiles->write('20260101000000', 14, 1, 2, 'built from older data');
        $this->tiles->write('20260101000000', 14, 1, 3, 'built from older data');

        $this->runCommand(['--units=659541']);

        self::assertFalse($this->tiles->has('20260101000000', 14, 1, 2));
        self::assertStringContainsString('Removed 2 map tile(s) built from the previous data.', $this->printed());
        self::assertStringContainsString('php bin/console tiles:build', $this->printed());
    }

    public function testAnImportThatChangesNothingKeepsTheMapTiles(): void
    {
        $this->runCommand(['--units=659541']);
        $version = (string) (new ParcelRepository($this->database))->dataVersion();
        $this->tiles->write($version, 14, 1, 2, 'built from the current data');
        ftruncate($this->console, 0);
        rewind($this->console);

        $this->runCommand(['--units=659541']);

        self::assertStringContainsString('unchanged', $this->printed());
        self::assertTrue($this->tiles->has($version, 14, 1, 2));
        self::assertStringNotContainsString('Removed', $this->printed());
    }

    public function testAFailingUnitIsReportedAndTheRestStillRuns(): void
    {
        // Holin (641243) comes first and cannot be downloaded.
        $exitCode = $this->runCommand(['--units=641243,659541']);

        self::assertSame(1, $exitCode, 'any failure makes the exit code 1');
        self::assertSame(3, $this->parcelsInDatabase(), 'Jicin was imported all the same');

        $printed = $this->printed();
        self::assertMatchesRegularExpression('~\[1/2\] 641243 Holin\s+FAILED: .*641243\.zip.*HTTP 404~', $printed);
        self::assertMatchesRegularExpression('~\[2/2\] 659541 Jicin\s+3 parcels~', $printed);
        self::assertStringContainsString('1 unit(s) done, 1 failed', $printed);
    }

    public function testWithoutArgumentsItImportsJicinAndThreeNeighbours(): void
    {
        $this->runCommand([]);

        self::assertSame(['659541.zip', '641243.zip', '776530.zip', '740225.zip'], $this->requestedFiles());
    }

    public function testAllImportsEveryUnitOfTheDistrict(): void
    {
        $this->runCommand(['--all']);

        self::assertCount(240, $this->requestedFiles());
        self::assertStringContainsString('[  1/240]', $this->printed());
    }

    public function testDuplicateCodesAreImportedOnce(): void
    {
        $this->runCommand(['--units=659541, 659541']);

        self::assertSame(['659541.zip'], $this->requestedFiles());
    }

    public function testAnUnknownCodeStopsTheCommandBeforeAnythingIsDownloaded(): void
    {
        try {
            $this->runCommand(['--units=659541,123456']);
            self::fail('An unknown code must be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('123456', $e->getMessage());
        }

        self::assertSame([], $this->server->requestedUrls);
    }

    public function testACodeThatIsNotANumberIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"Jicin" is not a cadastral unit code');

        $this->runCommand(['--units=Jicin']);
    }

    public function testAllAndUnitsCannotBeCombined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('either --all or --units');

        $this->runCommand(['--all', '--units=659541']);
    }

    public function testAnUnknownOptionIsRefusedWithTheUsage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown option "--everything". Usage: php bin/console import');

        $this->runCommand(['--everything']);
    }

    /**
     * @param list<string> $args
     */
    private function runCommand(array $args): int
    {
        return $this->command->run($args, new Output($this->console));
    }

    private function printed(): string
    {
        rewind($this->console);

        return (string) stream_get_contents($this->console);
    }

    private function parcelsInDatabase(): int
    {
        return (int) $this->database->pdo()->query('SELECT COUNT(*) FROM parcel')->fetchColumn();
    }

    /**
     * @return list<string> file names of the requested URLs, in order
     */
    private function requestedFiles(): array
    {
        return array_map(basename(...), $this->server->requestedUrls);
    }
}
