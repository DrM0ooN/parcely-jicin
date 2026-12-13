<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use InvalidArgumentException;
use ParcelMap\Tiles\Tile;
use PHPUnit\Framework\TestCase;

/**
 * The expected numbers were computed independently (in Python, from the
 * formulas on the OpenStreetMap wiki) for a corner of parcel "st. 4678" in Jicin.
 */
final class TileTest extends TestCase
{
    private const LON = 15.3782677;
    private const LAT = 50.4524508;

    public function testFindsTheTileThatContainsAPoint(): void
    {
        self::assertEquals(new Tile(10, 555, 345), Tile::containing(self::LON, self::LAT, 10));
        self::assertEquals(new Tile(14, 8891, 5524), Tile::containing(self::LON, self::LAT, 14));
        self::assertEquals(new Tile(16, 35567, 22097), Tile::containing(self::LON, self::LAT, 16));
    }

    public function testZoomZeroIsOneTileForTheWholeWorld(): void
    {
        self::assertEquals(new Tile(0, 0, 0), Tile::containing(self::LON, self::LAT, 0));

        [$minLon, $minLat, $maxLon, $maxLat] = (new Tile(0, 0, 0))->bounds();

        self::assertEqualsWithDelta(-180.0, $minLon, 1e-9);
        self::assertEqualsWithDelta(180.0, $maxLon, 1e-9);
        // Web Mercator ends at this latitude; it is what makes the world a square.
        self::assertEqualsWithDelta(-85.0511287798066, $minLat, 1e-9);
        self::assertEqualsWithDelta(85.0511287798066, $maxLat, 1e-9);
    }

    public function testAPointOnTheEdgeOfTheWorldStillHasATile(): void
    {
        self::assertEquals(new Tile(2, 3, 3), Tile::containing(180.0, -85.0511287798066, 2));
        self::assertEquals(new Tile(2, 0, 0), Tile::containing(-180.0, 89.0, 2));
    }

    public function testListsTheTilesABoxTouches(): void
    {
        // The extent of the four default cadastral units around Jicin.
        $box = [15.3127541, 50.409878, 15.427923, 50.4648854];

        $atZoom10 = iterator_to_array(Tile::covering($box, 10), false);
        $atZoom12 = iterator_to_array(Tile::covering($box, 12), false);

        self::assertEquals([new Tile(10, 555, 345)], $atZoom10);
        // Two columns and two rows, listed row by row.
        self::assertEquals(
            [new Tile(12, 2222, 1380), new Tile(12, 2223, 1380), new Tile(12, 2222, 1381), new Tile(12, 2223, 1381)],
            $atZoom12,
        );
    }

    public function testABoxThatIsASinglePointTouchesOneTile(): void
    {
        $tiles = iterator_to_array(Tile::covering([self::LON, self::LAT, self::LON, self::LAT], 16), false);

        self::assertEquals([new Tile(16, 35567, 22097)], $tiles);
    }

    public function testBoundsOfATile(): void
    {
        [$minLon, $minLat, $maxLon, $maxLat] = (new Tile(14, 8891, 5524))->bounds();

        self::assertEqualsWithDelta(15.35888671875, $minLon, 1e-9);
        self::assertEqualsWithDelta(50.44351305245806, $minLat, 1e-9);
        self::assertEqualsWithDelta(15.380859375, $maxLon, 1e-9);
        self::assertEqualsWithDelta(50.45750402042057, $maxLat, 1e-9);
    }

    public function testBoundsCanBeGrownByABuffer(): void
    {
        [$minLon, $minLat, $maxLon, $maxLat] = (new Tile(14, 8891, 5524))->bounds(64);

        self::assertEqualsWithDelta(15.358543395996094, $minLon, 1e-9);
        self::assertEqualsWithDelta(50.44329441075638, $minLat, 1e-9);
        self::assertEqualsWithDelta(15.381202697753906, $maxLon, 1e-9);
        self::assertEqualsWithDelta(50.457722596468784, $maxLat, 1e-9);
    }

    public function testProjectsAPointToPositionsInsideTheTile(): void
    {
        $expected = [
            10 => [3041.804797724355, 1116.4701292866375],
            14 => [3612.87676358968, 1479.5220685862005],
            16 => [2163.507054358721, 1822.088274344802],
        ];

        foreach ($expected as $zoom => [$x, $y]) {
            [[$actualX, $actualY]] = Tile::containing(self::LON, self::LAT, $zoom)->project([[self::LON, self::LAT]]);

            // A thousandth of a tile unit is far below the whole units a tile stores.
            self::assertEqualsWithDelta($x, $actualX, 0.001, 'x at zoom ' . $zoom);
            self::assertEqualsWithDelta($y, $actualY, 0.001, 'y at zoom ' . $zoom);
        }
    }

    public function testTheCornersOfATileProjectToItsCorners(): void
    {
        $tile = new Tile(14, 8891, 5524);
        [$minLon, $minLat, $maxLon, $maxLat] = $tile->bounds();

        // North-west is the origin and y grows towards the south.
        [[$left, $top], [$right, $bottom]] = $tile->project([[$minLon, $maxLat], [$maxLon, $minLat]]);

        self::assertEqualsWithDelta(0.0, $left, 0.001);
        self::assertEqualsWithDelta(0.0, $top, 0.001);
        self::assertEqualsWithDelta(4096.0, $right, 0.001);
        self::assertEqualsWithDelta(4096.0, $bottom, 0.001);
    }

    public function testAPointOutsideTheTileProjectsOutsideTheExtent(): void
    {
        // The neighbouring tile to the west and north.
        [[$x, $y]] = (new Tile(14, 8892, 5525))->project([[self::LON, self::LAT]]);

        self::assertLessThan(0, $x);
        self::assertLessThan(0, $y);
    }

    public function testRefusesATileThatDoesNotExist(): void
    {
        foreach ([[-1, 0, 0], [25, 0, 0], [2, 4, 0], [2, 0, 4], [2, -1, 0], [0, 0, 1]] as [$zoom, $x, $y]) {
            try {
                new Tile($zoom, $x, $y);
                self::fail(sprintf('Tile %d/%d/%d must be refused.', $zoom, $x, $y));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}
