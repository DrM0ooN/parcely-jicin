<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use ParcelMap\Tiles\GeometryEncoder;
use PHPUnit\Framework\TestCase;

final class GeometryEncoderTest extends TestCase
{
    private GeometryEncoder $encoder;

    protected function setUp(): void
    {
        $this->encoder = new GeometryEncoder();
    }

    public function testZigzagPutsSmallStepsOfEitherSignFirst(): void
    {
        // The table from the Protocol Buffers documentation.
        self::assertSame(0, GeometryEncoder::zigzag(0));
        self::assertSame(1, GeometryEncoder::zigzag(-1));
        self::assertSame(2, GeometryEncoder::zigzag(1));
        self::assertSame(3, GeometryEncoder::zigzag(-2));
        self::assertSame(4, GeometryEncoder::zigzag(2));
        self::assertSame(8192, GeometryEncoder::zigzag(4096));
        self::assertSame(8191, GeometryEncoder::zigzag(-4096));
    }

    public function testEncodesTheRingFromTheSpecification(): void
    {
        // Vector tile specification 2.1, section 4.3.5.3 "Example Polygon".
        $ring = [[3, 6], [8, 12], [20, 34]];

        self::assertSame([9, 6, 12, 18, 10, 12, 24, 44, 15], $this->encoder->polygons([[$ring]]));
    }

    public function testEncodesTheMultiPolygonFromTheSpecification(): void
    {
        // Vector tile specification 2.1, section 4.3.5.4 "Example Multi Polygon":
        // a square, and a second square with a square hole.
        $polygons = [
            [
                [[0, 0], [10, 0], [10, 10], [0, 10]],
            ],
            [
                [[11, 11], [20, 11], [20, 20], [11, 20]],
                [[13, 13], [13, 17], [17, 17], [17, 13]],
            ],
        ];

        self::assertSame(
            [
                9, 0, 0, 26, 20, 0, 0, 20, 19, 0, 15,
                9, 22, 2, 26, 18, 0, 0, 18, 17, 0, 15,
                9, 4, 13, 26, 0, 8, 8, 0, 0, 7, 15,
            ],
            $this->encoder->polygons($polygons),
        );
    }

    public function testAreaIsPositiveForAClockwiseRingOnTheScreen(): void
    {
        // y points down: right, down, left is clockwise as seen on the screen.
        $clockwise = [[0, 0], [10, 0], [10, 10], [0, 10]];

        self::assertSame(200, GeometryEncoder::doubledSignedArea($clockwise));
        self::assertSame(-200, GeometryEncoder::doubledSignedArea(array_reverse($clockwise)));
    }

    public function testAnOuterBoundaryWoundTheWrongWayIsTurnedAround(): void
    {
        $counterClockwise = [[0, 10], [10, 10], [10, 0], [0, 0]];

        $rings = $this->decode($this->encoder->polygons([[$counterClockwise]]));

        self::assertSame([[0, 0], [10, 0], [10, 10], [0, 10]], $rings[0]);
        self::assertGreaterThan(0, GeometryEncoder::doubledSignedArea($rings[0]));
    }

    public function testAHoleWoundTheWrongWayIsTurnedAround(): void
    {
        $outer = [[0, 0], [20, 0], [20, 20], [0, 20]];
        // Clockwise like the outer boundary: as stored, it would be drawn as a second filled square.
        $hole = [[5, 5], [15, 5], [15, 15], [5, 15]];

        $rings = $this->decode($this->encoder->polygons([[$outer, $hole]]));

        self::assertCount(2, $rings);
        self::assertGreaterThan(0, GeometryEncoder::doubledSignedArea($rings[0]));
        self::assertLessThan(0, GeometryEncoder::doubledSignedArea($rings[1]));
    }

    public function testRepeatedPointsAndTheClosingPointAreNotWritten(): void
    {
        // As a GeoJSON ring comes out of rounding: neighbours on the same spot, last point equal to the first.
        $ring = [[3, 6], [3, 6], [8, 12], [20, 34], [20, 34], [3, 6]];

        self::assertSame([9, 6, 12, 18, 10, 12, 24, 44, 15], $this->encoder->polygons([[$ring]]));
    }

    public function testARingWithoutAreaIsNotWritten(): void
    {
        $twoPoints = [[0, 0], [10, 10]];
        $allOnOneLine = [[0, 0], [5, 5], [10, 10]];
        $onePointRepeated = [[4, 4], [4, 4], [4, 4]];

        self::assertSame([], $this->encoder->polygons([[$twoPoints]]));
        self::assertSame([], $this->encoder->polygons([[$allOnOneLine]]));
        self::assertSame([], $this->encoder->polygons([[$onePointRepeated]]));
        self::assertSame([], $this->encoder->polygons([[]]));
        self::assertSame([], $this->encoder->polygons([]));
    }

    public function testAHoleWithoutAreaIsLeftOutAndTheRestKept(): void
    {
        $outer = [[0, 0], [20, 0], [20, 20], [0, 20]];
        $flatHole = [[5, 5], [10, 5], [15, 5]];
        $realHole = [[5, 10], [5, 15], [15, 15], [15, 10]];

        $rings = $this->decode($this->encoder->polygons([[$outer, $flatHole, $realHole]]));

        self::assertCount(2, $rings);
        self::assertSame([[5, 10], [5, 15], [15, 15], [15, 10]], $rings[1]);
    }

    public function testAPolygonWithoutAnOuterBoundaryLosesItsHolesToo(): void
    {
        $flatOuter = [[0, 0], [10, 0], [20, 0]];
        $hole = [[5, 5], [5, 15], [15, 15], [15, 5]];
        $nextPolygon = [[30, 30], [40, 30], [40, 40], [30, 40]];

        $rings = $this->decode($this->encoder->polygons([[$flatOuter, $hole], [$nextPolygon]]));

        self::assertSame([$nextPolygon], $rings);
    }

    public function testStepsCanBeNegativeAndLeaveTheTile(): void
    {
        // Clipping uses a rectangle larger than the tile, so positions below 0 and above 4096 occur.
        $ring = [[-64, -64], [4160, -64], [4160, 4160], [-64, 4160]];

        self::assertSame([$ring], $this->decode($this->encoder->polygons([[$ring]])));
    }

    /**
     * Replays the commands with a pen, the way a map renderer does.
     *
     * @param list<int> $commands
     *
     * @return list<list<array{int, int}>> the rings that were drawn
     */
    private function decode(array $commands): array
    {
        return TileDecoder::decodeGeometry($commands);
    }
}
