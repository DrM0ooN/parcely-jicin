<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use ParcelMap\Import\CpxReader;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Tiles\GeometryEncoder;
use ParcelMap\Tiles\Tile;
use ParcelMap\Tiles\TileBuilder;
use ParcelMap\Tiles\ZoomPolicy;
use PHPUnit\Framework\TestCase;

/**
 * End to end: parcels go into an in-memory database, a tile is built from
 * it and read back with the test decoder.
 */
final class TileBuilderTest extends TestCase
{
    private const JICIN = 659541;

    private ParcelRepository $repository;
    private TileBuilder $builder;

    protected function setUp(): void
    {
        $this->repository = new ParcelRepository(new Database(Database::IN_MEMORY));
        $this->builder = new TileBuilder($this->repository, new ZoomPolicy());
    }

    public function testARealParcelFileBecomesATile(): void
    {
        // The three real parcels of the fixture, read the same way the import reads them.
        $features = (new CpxReader())->read(__DIR__ . '/../fixtures/cpx-sample.xml');
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), $features, null);

        // Zoom 14 tile around parcel "st. 4678"; the garden "1854/36" lies in it too.
        $layers = TileDecoder::decode($this->builder->build(new Tile(14, 8891, 5524)));

        self::assertSame(['parcels', 'units'], array_keys($layers));
        self::assertSame(2, $layers['parcels']['version']);
        self::assertSame(4096, $layers['parcels']['extent']);

        $parcels = array_column($layers['parcels']['features'], null, 'id');

        self::assertArrayHasKey(99632534010, $parcels);
        self::assertArrayHasKey(61816674010, $parcels);

        $building = $parcels[99632534010];
        self::assertSame(3, $building['type'], 'geometry type 3 is a polygon');
        self::assertSame(['landType' => 'BuiltUpArea', 'area' => 5], $building['properties']);
        self::assertCount(1, $building['rings']);
        // Its first corner, 15.3782677 E 50.4524508 N, is at 3612.88, 1479.52 in this tile (computed in Python).
        self::assertContains([3613, 1480], $building['rings'][0]);

        $garden = $parcels[61816674010];
        self::assertSame(['landType' => 'Garden', 'area' => 132], $garden['properties']);
        self::assertCount(2, $garden['rings'], 'the garden has a hole');
        self::assertGreaterThan(0, GeometryEncoder::doubledSignedArea($garden['rings'][0]), 'outer boundary: clockwise');
        self::assertLessThan(0, GeometryEncoder::doubledSignedArea($garden['rings'][1]), 'hole: counter-clockwise');

        $unit = $layers['units']['features'][0];
        self::assertSame(self::JICIN, $unit['id']);
        self::assertSame(['code' => self::JICIN, 'name' => 'Jičín'], $unit['properties']);
    }

    public function testEveryPositionStaysWithinTheTileAndItsMargin(): void
    {
        $features = (new CpxReader())->read(__DIR__ . '/../fixtures/cpx-sample.xml');
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), $features, null);

        foreach ([10, 12, 14, 16] as $zoom) {
            $tile = Tile::containing(15.3782677, 50.4524508, $zoom);

            foreach (TileDecoder::decode($this->builder->build($tile)) as $layer) {
                foreach ($layer['features'] as $feature) {
                    foreach ($feature['rings'] as $ring) {
                        foreach ($ring as [$x, $y]) {
                            self::assertGreaterThanOrEqual(-TileBuilder::BUFFER, min($x, $y), 'zoom ' . $zoom);
                            self::assertLessThanOrEqual(Tile::EXTENT + TileBuilder::BUFFER, max($x, $y), 'zoom ' . $zoom);
                        }
                    }
                }
            }
        }
    }

    public function testAParcelOnTheBorderOfTwoTilesIsCutInBoth(): void
    {
        $left = new Tile(16, 35567, 22097);
        $right = new Tile(16, 35568, 22097);
        [$minLon, $minLat, $maxLon, $maxLat] = $left->bounds();
        $midLat = ($minLat + $maxLat) / 2;
        $width = $maxLon - $minLon;

        // A rectangle that starts in the middle of the left tile and ends in the middle of the right one.
        $this->store($this->parcel(1, [
            [$minLon + $width / 2, $midLat],
            [$maxLon + $width / 2, $midLat],
            [$maxLon + $width / 2, $midLat + 0.0005],
            [$minLon + $width / 2, $midLat + 0.0005],
            [$minLon + $width / 2, $midLat],
        ]));

        $inLeft = TileDecoder::decode($this->builder->build($left))['parcels']['features'][0]['rings'][0];
        $inRight = TileDecoder::decode($this->builder->build($right))['parcels']['features'][0]['rings'][0];

        // In the left tile it runs from the middle to the margin beyond the right edge ...
        self::assertSame(2048, min(array_column($inLeft, 0)));
        self::assertSame(Tile::EXTENT + TileBuilder::BUFFER, max(array_column($inLeft, 0)));
        // ... and in the right tile from the margin before the left edge to the middle.
        self::assertSame(-TileBuilder::BUFFER, min(array_column($inRight, 0)));
        self::assertSame(2048, max(array_column($inRight, 0)));
    }

    public function testATileWithNothingInItIsEmpty(): void
    {
        $this->store($this->parcel(1, $this->squareAround(15.3782677, 50.4524508, 0.0001)));

        self::assertSame('', $this->builder->build(new Tile(16, 35600, 22097)));
        self::assertSame('', $this->builder->build(new Tile(8, 0, 0)));
    }

    public function testATileOfAnEmptyDatabaseIsEmpty(): void
    {
        self::assertSame('', $this->builder->build(new Tile(14, 8891, 5524)));
    }

    public function testSmallParcelsAreLeftOutWhenZoomedOut(): void
    {
        $builder = new TileBuilder($this->repository, new ZoomPolicy(allParcelsFromZoom: 14, minParcelPixels: 4.0));

        // Three parcels inside the zoom 14 tile 8891/5524. Their official areas decide; they need not match the shapes.
        $this->store(
            $this->parcel(1, $this->squareAround(15.363, 50.45, 0.0005), area: 140),
            $this->parcel(2, $this->squareAround(15.368, 50.45, 0.0005), area: 160),
            $this->parcel(3, $this->squareAround(15.375, 50.45, 0.003), area: 500000),
        );

        // At zoom 13 a parcel needs 148 m2, at zoom 10 already 9496 m2.
        self::assertSame([1, 2, 3], $this->parcelIds($builder, 14));
        self::assertSame([2, 3], $this->parcelIds($builder, 13));
        self::assertSame([3], $this->parcelIds($builder, 10));
    }

    public function testAParcelTooSmallToHaveAnAreaInTheTileIsDropped(): void
    {
        // Every parcel passes the area test here, so only the geometry can remove one.
        $builder = new TileBuilder($this->repository, new ZoomPolicy(allParcelsFromZoom: 8));

        // Two metres across: at zoom 8 a tile unit is about 24 m, all corners round to the same point.
        $this->store($this->parcel(1, $this->squareAround(15.37, 50.45, 0.00001)));

        self::assertSame([], $this->parcelIds($builder, 8));
        self::assertSame([1], $this->parcelIds($builder, 16));
    }

    public function testBoundariesAreSimplifiedExceptOnTheDeepestZoom(): void
    {
        // A square whose sides carry extra points that lie exactly on them.
        $ring = [];

        foreach ([[0, 0], [1, 0], [1, 1], [0, 1]] as $corner => [$cx, $cy]) {
            [$nx, $ny] = [[1, 0], [1, 1], [0, 1], [0, 0]][$corner];

            for ($step = 0; $step < 10; $step++) {
                $ring[] = [
                    15.378 + 0.001 * ($cx + ($nx - $cx) * $step / 10),
                    50.452 + 0.0006 * ($cy + ($ny - $cy) * $step / 10),
                ];
            }
        }

        $ring[] = $ring[0];
        $this->store($this->parcel(1, $ring));

        $at15 = TileDecoder::decode($this->builder->build(Tile::containing(15.3785, 50.4523, 15)));
        $at16 = TileDecoder::decode($this->builder->build(Tile::containing(15.3785, 50.4523, 16)));

        self::assertCount(4, $at15['parcels']['features'][0]['rings'][0]);
        self::assertCount(40, $at16['parcels']['features'][0]['rings'][0]);
    }

    public function testAUnitOutlineThatSurroundsTheTileBecomesTheTileRectangle(): void
    {
        // One huge unit; the tile lies deep inside it.
        $outline = new CadastralUnitOutline(self::JICIN, 'Jičín', [[$this->squareAround(15.3782677, 50.4524508, 0.2)]]);
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [
            $outline,
            $this->parcel(1, $this->squareAround(15.3782677, 50.4524508, 0.2)),
        ], null);

        $unit = TileDecoder::decode($this->builder->build(new Tile(16, 35567, 22097)))['units']['features'][0];

        $low = -TileBuilder::BUFFER;
        $high = Tile::EXTENT + TileBuilder::BUFFER;

        self::assertCount(1, $unit['rings']);
        self::assertEqualsCanonicalizing([[$low, $low], [$high, $low], [$high, $high], [$low, $high]], $unit['rings'][0]);
    }

    private function store(Parcel ...$parcels): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), $parcels, null);
    }

    /**
     * @return list<int> ids of the parcels in the tile of the given zoom around 15.37 E, 50.45 N
     */
    private function parcelIds(TileBuilder $builder, int $zoom): array
    {
        $layers = TileDecoder::decode($builder->build(Tile::containing(15.37, 50.45, $zoom)));
        $ids = array_column($layers['parcels']['features'] ?? [], 'id');
        sort($ids);

        return $ids;
    }

    /**
     * @return list<array{float, float}> a closed GeoJSON ring
     */
    private function squareAround(float $lon, float $lat, float $half): array
    {
        return [
            [$lon - $half, $lat - $half],
            [$lon + $half, $lat - $half],
            [$lon + $half, $lat + $half],
            [$lon - $half, $lat + $half],
            [$lon - $half, $lat - $half],
        ];
    }

    /**
     * @param list<array{float, float}> $ring
     */
    private function parcel(int $id, array $ring, int $area = 100): Parcel
    {
        return new Parcel(
            id: $id,
            cadastralUnitCode: self::JICIN,
            municipalityCode: 572659,
            municipalityName: 'Jičín',
            label: (string) $id,
            areaM2: $area,
            landType: 'Garden',
            landUse: null,
            buildingId: null,
            changedAt: null,
            referencePoint: null,
            rings: [$ring],
        );
    }
}
