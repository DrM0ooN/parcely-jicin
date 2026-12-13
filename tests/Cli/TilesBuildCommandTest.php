<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Cli;

use InvalidArgumentException;
use ParcelMap\Cli\Output;
use ParcelMap\Cli\TilesBuildCommand;
use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Import\CpxReader;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Tests\TemporaryDirectory;
use ParcelMap\Tests\Tiles\TileDecoder;
use ParcelMap\Tiles\TileBuilder;
use ParcelMap\Tiles\TileCache;
use ParcelMap\Tiles\ZoomPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Runs the command the way bin/console does: the real parcel fixture in an
 * in-memory database, the tile cache in a temporary folder.
 */
final class TilesBuildCommandTest extends TestCase
{
    use TemporaryDirectory;

    private const VERSION = '20261213133221';

    private string $directory;
    private Database $database;
    private TileCache $cache;
    private TilesBuildCommand $command;

    /** @var resource */
    private $console;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory();
        $this->database = new Database(Database::IN_MEMORY);
        $this->cache = new TileCache($this->directory);

        $parcels = new ParcelRepository($this->database);
        // Three zooms keep the test quick; the fixture covers one or two tiles on each.
        $policy = new ZoomPolicy(minZoom: 13, maxZoom: 15);
        $this->command = new TilesBuildCommand($parcels, new TileBuilder($parcels, $policy), $this->cache, $policy);
        $this->console = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        fclose($this->console);
        $this->removeDirectory($this->directory);
    }

    public function testBuildsEveryTileOfTheImportedArea(): void
    {
        $this->importFixture();

        self::assertSame(0, $this->runCommand());

        // The tile around parcel "st. 4678" on each of the three zooms.
        self::assertTrue($this->cache->has(self::VERSION, 13, 4445, 2762));
        self::assertTrue($this->cache->has(self::VERSION, 14, 8891, 5524));
        self::assertTrue($this->cache->has(self::VERSION, 15, 17783, 11048));
        // Nothing outside the zooms of the policy.
        self::assertDirectoryDoesNotExist($this->directory . '/' . self::VERSION . '/12');
        self::assertDirectoryDoesNotExist($this->directory . '/' . self::VERSION . '/16');

        $tile = (string) gzdecode((string) $this->cache->read(self::VERSION, 14, 8891, 5524));

        self::assertContains(99632534010, array_column(TileDecoder::decode($tile)['parcels']['features'], 'id'));
    }

    public function testReportsTheNumbersForEveryZoomAndTheLargestTiles(): void
    {
        $this->importFixture();
        $this->runCommand();

        $output = $this->printed();

        // Lines end with \r\n on Windows and \n elsewhere, hence the optional \r in the patterns.
        self::assertStringContainsString('Building tiles for zooms 13-15, data version ' . self::VERSION, $output);
        self::assertMatchesRegularExpression('/^\s+zoom\s+tiles\s+empty\s+built\s+raw KiB\s+gzip KiB\s+largest KiB\s+seconds\r?$/m', $output);
        self::assertMatchesRegularExpression('/^\s+13\s+\d+\s+\d+\s+\d+\s+[\d.]+\s+[\d.]+\s+[\d.]+\s+[\d.]+\r?$/m', $output);
        self::assertMatchesRegularExpression('/^\s+15\s+\d+/m', $output);
        self::assertMatchesRegularExpression('/^ total\s+\d+/m', $output);
        self::assertStringContainsString('Largest tiles before compression:', $output);
        self::assertMatchesRegularExpression('#^  1[345]/\d+/\d+\s+[\d.]+ KiB\s+\([\d.]+ KiB gzip\)\r?$#m', $output);
        self::assertStringContainsString('Peak memory', $output);
        self::assertMatchesRegularExpression('/^[\x20-\x7E\r\n]*$/', $output, 'console output must be plain ASCII');
    }

    public function testALongZoomSaysHowFarItIs(): void
    {
        $this->importFixture();
        $parcels = new ParcelRepository($this->database);
        // Zoom 16 has several tiles for the fixture. With no waiting time every tile but the
        // last one of a zoom prints a line; the last one is followed by the row of the zoom.
        $policy = new ZoomPolicy(minZoom: 16, maxZoom: 16);
        $command = new TilesBuildCommand($parcels, new TileBuilder($parcels, $policy), $this->cache, $policy, 0.0);

        self::assertSame(0, $command->run([], new Output($this->console)));

        $printed = $this->printed();
        $tiles = $this->totals()['tiles'];
        self::assertGreaterThan(1, $tiles);
        self::assertSame($tiles - 1, preg_match_all('~^       \.\.\. zoom 16: \d+ of ' . $tiles . ' tiles, \d+ s\r?$~m', $printed));
        self::assertStringContainsString(sprintf('... zoom 16: 1 of %d tiles', $tiles), $printed);
    }

    public function testAQuickBuildPrintsNoProgressLines(): void
    {
        $this->importFixture();

        $this->runCommand();

        self::assertStringNotContainsString('...', $this->printed());
    }

    public function testASecondRunBuildsNothingAndStillReportsTheSameTiles(): void
    {
        $this->importFixture();
        $this->runCommand();
        $first = $this->totals();

        ftruncate($this->console, 0);
        rewind($this->console);
        $this->runCommand();
        $second = $this->totals();

        self::assertGreaterThan(0, $first['built']);
        self::assertSame($first['tiles'], $first['built']);
        self::assertSame(0, $second['built']);
        self::assertSame($first['tiles'], $second['tiles']);
        self::assertSame($first['raw'], $second['raw']);
        self::assertSame($first['gzip'], $second['gzip']);
    }

    public function testForceBuildsEverythingAgain(): void
    {
        $this->importFixture();
        $this->runCommand();

        // Damage a cached tile; only a forced run repairs it.
        $this->cache->write(self::VERSION, 14, 8891, 5524, 'damaged');
        $this->runCommand();
        self::assertSame('damaged', gzdecode((string) $this->cache->read(self::VERSION, 14, 8891, 5524)));

        ftruncate($this->console, 0);
        rewind($this->console);
        $this->runCommand(['--force']);

        self::assertNotSame('damaged', gzdecode((string) $this->cache->read(self::VERSION, 14, 8891, 5524)));
        self::assertSame($this->totals()['tiles'], $this->totals()['built']);
        self::assertStringContainsString('(forced)', $this->printed());
    }

    public function testRemovesTilesBuiltFromOlderData(): void
    {
        $this->importFixture();
        $this->cache->write('20261201000000', 14, 1, 2, 'old');
        $this->cache->write('20261201000000', 14, 1, 3, 'old');

        $this->runCommand();

        self::assertFalse($this->cache->has('20261201000000', 14, 1, 2));
        self::assertStringContainsString('Removed 2 tile(s) built from older data.', $this->printed());
    }

    public function testWithoutImportedDataItSaysWhatToDo(): void
    {
        self::assertSame(1, $this->runCommand());
        self::assertStringContainsString('php bin/console import', $this->printed());
        self::assertSame([], array_diff(scandir($this->directory), ['.', '..']));
    }

    public function testAnUnknownOptionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown option "--fast"');

        $this->runCommand(['--fast']);
    }

    /**
     * The three real parcels of the fixture, with a known import time and therefore a known data version.
     */
    private function importFixture(): void
    {
        (new ParcelRepository($this->database))->replaceUnit(
            new CadastralUnit(659541, 'Jičín'),
            (new CpxReader())->read(__DIR__ . '/../fixtures/cpx-sample.xml'),
            null,
        );
        $this->database->pdo()->exec("UPDATE cadastral_unit SET imported_at = '2026-12-13T13:32:21Z'");
    }

    /**
     * @param list<string> $args
     */
    private function runCommand(array $args = []): int
    {
        return $this->command->run($args, new Output($this->console));
    }

    private function printed(): string
    {
        rewind($this->console);

        return (string) stream_get_contents($this->console);
    }

    /**
     * @return array{tiles: int, empty: int, built: int, raw: string, gzip: string} the "total" row of the table
     */
    private function totals(): array
    {
        self::assertSame(1, preg_match('/^ total\s+(\d+)\s+(\d+)\s+(\d+)\s+([\d.]+)\s+([\d.]+)/m', $this->printed(), $match));

        return ['tiles' => (int) $match[1], 'empty' => (int) $match[2], 'built' => (int) $match[3], 'raw' => $match[4], 'gzip' => $match[5]];
    }
}
