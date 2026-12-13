<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use ParcelMap\Config;
use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Http\App;
use ParcelMap\Http\Request;
use ParcelMap\Http\Response;
use ParcelMap\Import\CpxReader;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Tests\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Asks for tiles the way a browser does, through App::handle(). The data is
 * the real parcel fixture in an in-memory database; the tile cache is a
 * temporary folder.
 */
final class TileEndpointTest extends TestCase
{
    use TemporaryDirectory;

    private const VERSION = '20261213133221';

    /** Zoom 14 tile around the parcels of the fixture, and one far away from them. */
    private const TILE_WITH_PARCELS = '/tiles/14/8891/5524.mvt';
    private const TILE_WITHOUT_PARCELS = '/tiles/14/8000/5000.mvt';

    private string $varDir;
    private Database $database;
    private App $app;

    protected function setUp(): void
    {
        $this->varDir = $this->createTemporaryDirectory();
        $this->database = new Database(Database::IN_MEMORY);
        $this->app = new App(new Config(varDir: $this->varDir), $this->database);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->varDir);
    }

    public function testATileIsBuiltAndSentCompressed(): void
    {
        $this->importFixture();

        $response = $this->get(self::TILE_WITH_PARCELS, ['v' => self::VERSION]);

        self::assertSame(200, $response->status);
        self::assertSame('application/vnd.mapbox-vector-tile', $response->headers['Content-Type']);
        self::assertSame('gzip', $response->headers['Content-Encoding']);
        self::assertSame((string) strlen($response->body), $response->headers['Content-Length']);

        $layers = TileDecoder::decode((string) gzdecode($response->body));

        self::assertSame(['parcels', 'units'], array_keys($layers));
        self::assertContains(99632534010, array_column($layers['parcels']['features'], 'id'));
    }

    public function testABuiltTileIsKeptInTheCacheOfItsDataVersion(): void
    {
        $this->importFixture();

        $response = $this->get(self::TILE_WITH_PARCELS, ['v' => self::VERSION]);

        self::assertSame($response->body, file_get_contents($this->cachedFile('14/8891/5524')));
    }

    public function testACachedTileIsNotBuiltAgain(): void
    {
        $this->importFixture();
        $this->get(self::TILE_WITH_PARCELS);

        // Whatever is in the cache is what gets sent; a rebuilt tile would look different.
        $marker = (string) gzencode('from the cache');
        file_put_contents($this->cachedFile('14/8891/5524'), $marker);

        self::assertSame($marker, $this->get(self::TILE_WITH_PARCELS)->body);
    }

    public function testAnEmptyTileIsNoContentAndIsRememberedToo(): void
    {
        $this->importFixture();

        $response = $this->get(self::TILE_WITHOUT_PARCELS, ['v' => self::VERSION]);

        self::assertSame(204, $response->status);
        self::assertSame('', $response->body);
        self::assertArrayNotHasKey('Content-Encoding', $response->headers);
        self::assertSame(0, filesize($this->cachedFile('14/8000/5000')));
    }

    public function testAUrlWithTheCurrentDataVersionMayBeKeptForever(): void
    {
        $this->importFixture();

        foreach ([self::TILE_WITH_PARCELS, self::TILE_WITHOUT_PARCELS] as $path) {
            self::assertSame(
                'public, max-age=31536000, immutable',
                $this->get($path, ['v' => self::VERSION])->headers['Cache-Control'],
            );
        }
    }

    public function testAUrlWithAnotherVersionOrNoneGetsTheCurrentTileButMustAskAgain(): void
    {
        $this->importFixture();
        $current = $this->get(self::TILE_WITH_PARCELS, ['v' => self::VERSION]);

        foreach ([[], ['v' => '20260101000000'], ['v' => 'abc'], ['v' => ['x']]] as $query) {
            $response = $this->get(self::TILE_WITH_PARCELS, $query);

            self::assertSame(200, $response->status);
            self::assertSame($current->body, $response->body);
            self::assertSame('no-store', $response->headers['Cache-Control']);
        }
    }

    public function testANewImportStartsANewCache(): void
    {
        $this->importFixture();
        $this->get(self::TILE_WITH_PARCELS);
        file_put_contents($this->cachedFile('14/8891/5524'), (string) gzencode('old data'));

        // A later import: the data version moves on.
        $this->database->pdo()->exec("UPDATE cadastral_unit SET imported_at = '2026-12-14T08:00:00Z'");

        $response = $this->get(self::TILE_WITH_PARCELS, ['v' => '20261214080000']);

        self::assertNotSame('old data', gzdecode($response->body));
        self::assertFileExists($this->varDir . '/tiles/20261214080000/14/8891/5524.mvt.gz');
    }

    public function testBeforeTheFirstImportEveryTileIsEmptyAndNothingIsStored(): void
    {
        $response = $this->get(self::TILE_WITH_PARCELS);

        self::assertSame(204, $response->status);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertDirectoryDoesNotExist($this->varDir . '/tiles');
    }

    public function testTilesExistOnlyForTheZoomsOfThePolicy(): void
    {
        $this->importFixture();

        // Defaults: zooms 8 to 16.
        self::assertSame(404, $this->get('/tiles/7/69/43.mvt')->status);
        self::assertSame(204, $this->get('/tiles/8/0/0.mvt')->status);
        self::assertSame(200, $this->get('/tiles/16/35567/22097.mvt')->status);
        self::assertSame(404, $this->get('/tiles/17/71135/44194.mvt')->status);
    }

    public function testATileAddressThatMakesNoSenseIsNotFound(): void
    {
        $this->importFixture();

        $paths = [
            'column beyond the edge' => '/tiles/14/16384/5524.mvt',
            'row beyond the edge' => '/tiles/14/8891/16384.mvt',
            'letters' => '/tiles/14/abc/5524.mvt',
            'negative' => '/tiles/14/-1/5524.mvt',
            'absurdly long number' => '/tiles/14/88911111111111111111/5524.mvt',
            'decimal' => '/tiles/14/8891.5/5524.mvt',
        ];

        foreach ($paths as $case => $path) {
            $response = $this->get($path);

            self::assertSame(404, $response->status, $case);
            self::assertStringContainsString('"error"', $response->body, $case);
        }

        self::assertSame(404, $this->get('/tiles/14/8891/5524.png')->status);
        self::assertSame(404, $this->get('/tiles/14/8891.mvt')->status);
    }

    public function testMetaTellsTheMapWhichZoomsHaveTiles(): void
    {
        $meta = json_decode($this->get('/api/meta')->body, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['minZoom' => 8, 'maxZoom' => 16, 'allParcelsFromZoom' => 14], $meta['tiles']);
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
     * @param array<string, mixed> $query
     */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, $query));
    }

    private function cachedFile(string $tile): string
    {
        return $this->varDir . '/tiles/' . self::VERSION . '/' . $tile . '.mvt.gz';
    }
}
