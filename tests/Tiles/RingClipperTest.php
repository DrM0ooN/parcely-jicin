<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use ParcelMap\Tiles\RingClipper;
use PHPUnit\Framework\TestCase;

/**
 * All tests clip to the square from (0, 0) to (10, 10).
 */
final class RingClipperTest extends TestCase
{
    private RingClipper $clipper;

    protected function setUp(): void
    {
        $this->clipper = new RingClipper(0.0, 0.0, 10.0, 10.0);
    }

    public function testARingInsideIsReturnedUnchanged(): void
    {
        $ring = [[2.0, 2.0], [8.0, 2.0], [8.0, 8.0], [2.0, 8.0]];

        self::assertSame($ring, $this->clipper->clip($ring));
    }

    public function testARingThatTouchesTheEdgeFromInsideIsUnchanged(): void
    {
        $ring = [[0.0, 0.0], [10.0, 0.0], [10.0, 10.0], [0.0, 10.0]];

        self::assertSame($ring, $this->clipper->clip($ring));
    }

    public function testARingOutsideDisappears(): void
    {
        self::assertSame([], $this->clipper->clip([[12.0, 2.0], [18.0, 2.0], [18.0, 8.0], [12.0, 8.0]]));
        self::assertSame([], $this->clipper->clip([[2.0, -8.0], [8.0, -8.0], [8.0, -2.0], [2.0, -2.0]]));
    }

    public function testARingOutsideDiagonallyDisappears(): void
    {
        // Its bounding box overlaps the square, the triangle itself does not: it cuts off the corner (10, 0) from outside.
        self::assertSame([], $this->clipper->clip([[8.0, -4.0], [14.0, -4.0], [14.0, 2.0]]));
    }

    public function testARingCrossingOneSideIsCutThere(): void
    {
        // A square sticking out to the right: from x = 5 to x = 15.
        $clipped = $this->clipper->clip([[5.0, 2.0], [15.0, 2.0], [15.0, 8.0], [5.0, 8.0]]);

        self::assertSame([[5.0, 2.0], [10.0, 2.0], [10.0, 8.0], [5.0, 8.0]], $clipped);
    }

    public function testARingCoveringACornerKeepsTheCorner(): void
    {
        // A square from (5, 5) to (15, 15): only its quarter up to the corner (10, 10) remains.
        $clipped = $this->clipper->clip([[5.0, 5.0], [15.0, 5.0], [15.0, 15.0], [5.0, 15.0]]);

        self::assertSame(25.0, $this->area($clipped));
        self::assertContains([10.0, 10.0], $clipped);
        self::assertContains([5.0, 5.0], $clipped);
    }

    public function testASlantedEdgeIsCutAtTheRightPoint(): void
    {
        // Triangle (5,0) (15,0) (5,10): its slanted edge meets x = 10 at y = 5.
        $clipped = $this->clipper->clip([[5.0, 0.0], [15.0, 0.0], [5.0, 10.0]]);

        self::assertSame([[5.0, 0.0], [10.0, 0.0], [10.0, 5.0], [5.0, 10.0]], $clipped);
    }

    public function testARingAroundTheWholeSquareBecomesTheSquare(): void
    {
        $clipped = $this->clipper->clip([[-5.0, -5.0], [15.0, -5.0], [15.0, 15.0], [-5.0, 15.0]]);

        self::assertSame(100.0, $this->area($clipped));
        self::assertCount(4, $clipped);
    }

    public function testAPolygonWithAHoleIsClippedRingByRing(): void
    {
        // A parcel sticking out to the right, with a hole that sticks out with it.
        $exterior = $this->clipper->clip([[2.0, 2.0], [16.0, 2.0], [16.0, 8.0], [2.0, 8.0]]);
        $hole = $this->clipper->clip([[6.0, 4.0], [14.0, 4.0], [14.0, 6.0], [6.0, 6.0]]);

        self::assertSame(48.0, $this->area($exterior));
        self::assertSame(8.0, $this->area($hole));
        // The hole now ends at the same edge as its parcel.
        self::assertSame(10.0, max(array_column($hole, 0)));
    }

    public function testAHoleOutsideTheSquareDisappearsWhileItsParcelStays(): void
    {
        $exterior = $this->clipper->clip([[2.0, 2.0], [30.0, 2.0], [30.0, 8.0], [2.0, 8.0]]);
        $hole = $this->clipper->clip([[20.0, 4.0], [25.0, 4.0], [25.0, 6.0], [20.0, 6.0]]);

        self::assertSame(48.0, $this->area($exterior));
        self::assertSame([], $hole);
    }

    public function testClippingKeepsTheDirectionOfTheRing(): void
    {
        $ring = [[5.0, 2.0], [15.0, 2.0], [15.0, 8.0], [5.0, 8.0]];

        self::assertGreaterThan(0, $this->signedArea($this->clipper->clip($ring)));
        self::assertLessThan(0, $this->signedArea($this->clipper->clip(array_reverse($ring))));
    }

    public function testAnEmptyRingStaysEmpty(): void
    {
        self::assertSame([], $this->clipper->clip([]));
    }

    /**
     * @param list<array{float, float}> $ring
     */
    private function area(array $ring): float
    {
        return abs($this->signedArea($ring));
    }

    /**
     * @param list<array{float, float}> $ring
     */
    private function signedArea(array $ring): float
    {
        $sum = 0.0;
        $count = count($ring);

        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[($i + 1) % $count];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return $sum / 2;
    }
}
