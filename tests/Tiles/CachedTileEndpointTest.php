<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use ParcelMap\Http\Request;
use ParcelMap\Tests\TemporaryDirectory;
use ParcelMap\Tiles\CachedTileEndpoint;
use ParcelMap\Tiles\TileCache;
use PHPUnit\Framework\TestCase;

final class CachedTileEndpointTest extends TestCase
{
    use TemporaryDirectory;

    private const VERSION = '20261213133221';

    private string $directory;
    private TileCache $cache;
    private CachedTileEndpoint $endpoint;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory();
        $this->cache = new TileCache($this->directory);
        $this->endpoint = new CachedTileEndpoint($this->cache);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testServesATileThatIsInTheCache(): void
    {
        $stored = $this->cache->write(self::VERSION, 14, 8891, 5524, 'tile bytes');

        $response = $this->endpoint->handle(new Request('GET', '/tiles/14/8891/5524.mvt', ['v' => self::VERSION]));

        self::assertNotNull($response);
        self::assertSame(200, $response->status);
        self::assertSame($stored, $response->body);
        self::assertSame('gzip', $response->headers['Content-Encoding']);
        self::assertSame('application/vnd.mapbox-vector-tile', $response->headers['Content-Type']);
        self::assertSame('public, max-age=31536000, immutable', $response->headers['Cache-Control']);
    }

    public function testServesACachedEmptyTileAsNoContent(): void
    {
        $this->cache->write(self::VERSION, 14, 8000, 5000, '');

        $response = $this->endpoint->handle(new Request('GET', '/tiles/14/8000/5000.mvt', ['v' => self::VERSION]));

        self::assertNotNull($response);
        self::assertSame(204, $response->status);
        self::assertSame('public, max-age=31536000, immutable', $response->headers['Cache-Control']);
    }

    public function testLeavesATileThatIsNotCachedToTheApplication(): void
    {
        self::assertNull($this->endpoint->handle(new Request('GET', '/tiles/14/8891/5524.mvt', ['v' => self::VERSION])));
    }

    public function testLeavesARequestWithoutTheVersionOfTheCachedTileToTheApplication(): void
    {
        $this->cache->write(self::VERSION, 14, 8891, 5524, 'tile bytes');

        foreach ([[], ['v' => ''], ['v' => '20261214080000'], ['v' => ['x']]] as $query) {
            self::assertNull($this->endpoint->handle(new Request('GET', '/tiles/14/8891/5524.mvt', $query)));
        }
    }

    public function testLeavesEverythingThatIsNotATileAddressToTheApplication(): void
    {
        $this->cache->write(self::VERSION, 14, 8891, 5524, 'tile bytes');

        $paths = [
            '/',
            '/api/meta',
            '/tiles/14/8891/5524.png',
            '/tiles/14/8891/5524.mvt/extra',
            '/tiles/14/abc/5524.mvt',
            '/tiles/14/-1/5524.mvt',
            '/tiles/14/8891/55241111111111111111.mvt',
            '/tiles/../14/8891/5524.mvt',
        ];

        foreach ($paths as $path) {
            self::assertNull($this->endpoint->handle(new Request('GET', $path, ['v' => self::VERSION])), $path);
        }
    }

    public function testAVersionThatCouldLeaveTheCacheFolderIsNeverLookedUp(): void
    {
        // A file outside the cache folder that such a "version" would point at.
        mkdir($this->directory . '/tiles');
        $inside = new CachedTileEndpoint(new TileCache($this->directory . '/tiles'));
        mkdir($this->directory . '/secret/14/1', 0775, true);
        file_put_contents($this->directory . '/secret/14/1/2.mvt.gz', 'not a tile');

        foreach (['../secret', '..%2Fsecret', '1/../../secret', '123456789012345678901'] as $version) {
            self::assertNull($inside->handle(new Request('GET', '/tiles/14/1/2.mvt', ['v' => $version])), $version);
        }
    }

    public function testOnlyReadingRequestsAreAnswered(): void
    {
        $this->cache->write(self::VERSION, 14, 8891, 5524, 'tile bytes');

        self::assertNull($this->endpoint->handle(new Request('POST', '/tiles/14/8891/5524.mvt', ['v' => self::VERSION])));
        self::assertNotNull($this->endpoint->handle(new Request('HEAD', '/tiles/14/8891/5524.mvt', ['v' => self::VERSION])));
    }
}
