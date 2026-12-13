<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use InvalidArgumentException;
use ParcelMap\Tests\TemporaryDirectory;
use ParcelMap\Tiles\TileCache;
use PHPUnit\Framework\TestCase;

final class TileCacheTest extends TestCase
{
    use TemporaryDirectory;

    private const VERSION = '20261213133221';

    private string $directory;
    private TileCache $cache;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory();
        // A folder that does not exist yet, as on the first run.
        $this->cache = new TileCache($this->directory . '/tiles');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testATileThatWasNeverWrittenIsNotCached(): void
    {
        self::assertNull($this->cache->read(self::VERSION, 14, 8891, 5524));
        self::assertFalse($this->cache->has(self::VERSION, 14, 8891, 5524));
    }

    public function testATileIsStoredCompressedAndReadBackAsStored(): void
    {
        $tile = str_repeat('parcels and more parcels ', 100);

        $stored = $this->cache->write(self::VERSION, 14, 8891, 5524, $tile);

        self::assertSame($tile, gzdecode($stored));
        self::assertLessThan(strlen($tile), strlen($stored));
        self::assertSame($stored, $this->cache->read(self::VERSION, 14, 8891, 5524));
        self::assertTrue($this->cache->has(self::VERSION, 14, 8891, 5524));
        self::assertFileExists($this->directory . '/tiles/20261213133221/14/8891/5524.mvt.gz');
    }

    public function testAnEmptyTileIsRememberedAsEmpty(): void
    {
        self::assertSame('', $this->cache->write(self::VERSION, 16, 1, 2, ''));
        self::assertSame('', $this->cache->read(self::VERSION, 16, 1, 2));
        self::assertSame(0, filesize($this->directory . '/tiles/' . self::VERSION . '/16/1/2.mvt.gz'));
        self::assertTrue($this->cache->has(self::VERSION, 16, 1, 2));
    }

    public function testEachTileHasItsOwnPlace(): void
    {
        $this->cache->write(self::VERSION, 14, 1, 2, 'a');
        $this->cache->write(self::VERSION, 14, 2, 1, 'b');
        $this->cache->write(self::VERSION, 15, 1, 2, 'c');

        self::assertSame('a', $this->stored(self::VERSION, 14, 1, 2));
        self::assertSame('b', $this->stored(self::VERSION, 14, 2, 1));
        self::assertSame('c', $this->stored(self::VERSION, 15, 1, 2));
    }

    public function testWritingAgainReplacesTheTile(): void
    {
        $this->cache->write(self::VERSION, 14, 1, 2, 'old');
        $this->cache->write(self::VERSION, 14, 1, 2, 'new');

        self::assertSame('new', $this->stored(self::VERSION, 14, 1, 2));
        self::assertSame(['2.mvt.gz'], array_values(array_diff(scandir($this->directory . '/tiles/' . self::VERSION . '/14/1'), ['.', '..'])));
    }

    public function testATileOfAnotherDataVersionIsNotServed(): void
    {
        $this->cache->write(self::VERSION, 14, 1, 2, 'old data');

        self::assertNull($this->cache->read('20261214080000', 14, 1, 2));
    }

    public function testPruneDeletesEveryVersionButTheCurrentOne(): void
    {
        $this->cache->write('20261211000000', 14, 1, 2, 'a');
        $this->cache->write('20261212000000', 14, 1, 2, 'b');
        $this->cache->write('20261212000000', 15, 3, 4, 'c');
        $this->cache->write(self::VERSION, 14, 1, 2, 'current');

        self::assertSame(3, $this->cache->prune(self::VERSION));

        self::assertSame('current', $this->stored(self::VERSION, 14, 1, 2));
        self::assertNull($this->cache->read('20261212000000', 14, 1, 2));
        self::assertDirectoryDoesNotExist($this->directory . '/tiles/20261211000000');
        self::assertDirectoryDoesNotExist($this->directory . '/tiles/20261212000000');
    }

    public function testPruneWithoutAVersionToKeepDeletesEverything(): void
    {
        $this->cache->write(self::VERSION, 14, 1, 2, 'a');

        self::assertSame(1, $this->cache->prune(null));
        self::assertNull($this->cache->read(self::VERSION, 14, 1, 2));
    }

    public function testPruneLeavesAloneWhatItDidNotCreate(): void
    {
        $this->cache->write(self::VERSION, 14, 1, 2, 'a');
        mkdir($this->directory . '/tiles/notes');
        file_put_contents($this->directory . '/tiles/readme.txt', 'mine');

        $this->cache->prune(null);

        self::assertDirectoryExists($this->directory . '/tiles/notes');
        self::assertFileExists($this->directory . '/tiles/readme.txt');
    }

    public function testPruneOfACacheThatDoesNotExistYetDoesNothing(): void
    {
        self::assertSame(0, $this->cache->prune(self::VERSION));
    }

    public function testAVersionThatIsNotANumberIsRefused(): void
    {
        foreach (['', '../..', '2026/../../x', 'abc', '12 34'] as $version) {
            try {
                $this->cache->read($version, 14, 1, 2);
                self::fail('Version "' . $version . '" must be refused.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('Not a valid tile address.', $e->getMessage());
            }
        }
    }

    public function testNegativePositionsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache->write(self::VERSION, 14, -1, 2, 'x');
    }

    /** What the cache holds for a tile, uncompressed again. */
    private function stored(string $version, int $zoom, int $x, int $y): string
    {
        $compressed = $this->cache->read($version, $zoom, $x, $y);
        self::assertIsString($compressed);

        return (string) gzdecode($compressed);
    }
}
