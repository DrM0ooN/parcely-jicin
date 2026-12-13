<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use ParcelMap\Tiles\RingSimplifier;
use PHPUnit\Framework\TestCase;

final class RingSimplifierTest extends TestCase
{
    private RingSimplifier $simplifier;

    protected function setUp(): void
    {
        $this->simplifier = new RingSimplifier();
    }

    public function testPointsOnAStraightEdgeAreRemoved(): void
    {
        // A square with an extra point in the middle of every side.
        $ring = [[0, 0], [50, 0], [100, 0], [100, 50], [100, 100], [50, 100], [0, 100], [0, 50]];

        self::assertSame([[0, 0], [100, 0], [100, 100], [0, 100]], $this->simplifier->simplify($ring, 1.0));
    }

    public function testASmallBumpIsRemovedAndALargeOneKept(): void
    {
        $withSmallBump = [[0, 0], [50, 1], [100, 0], [100, 100], [0, 100]];
        $withLargeBump = [[0, 0], [50, 3], [100, 0], [100, 100], [0, 100]];

        self::assertSame([[0, 0], [100, 0], [100, 100], [0, 100]], $this->simplifier->simplify($withSmallBump, 2.0));
        self::assertSame($withLargeBump, $this->simplifier->simplify($withLargeBump, 2.0));
    }

    public function testADistanceEqualToTheToleranceIsStillRemoved(): void
    {
        $ring = [[0, 0], [50, 2], [100, 0], [100, 100], [0, 100]];

        self::assertCount(4, $this->simplifier->simplify($ring, 2.0));
    }

    public function testKeepsThePointsInTheirOrder(): void
    {
        // An L shape; nothing can be removed.
        $ring = [[0, 0], [100, 0], [100, 40], [40, 40], [40, 100], [0, 100]];

        self::assertSame($ring, $this->simplifier->simplify($ring, 1.0));
    }

    public function testAZeroToleranceChangesNothing(): void
    {
        $ring = [[0, 0], [50, 0], [100, 0], [100, 100], [0, 100]];

        self::assertSame($ring, $this->simplifier->simplify($ring, 0.0));
    }

    public function testARingSmallerThanTheToleranceIsNoLongerAShape(): void
    {
        $tiny = [[10, 10], [11, 10], [11, 11], [10, 11]];

        self::assertLessThan(3, count($this->simplifier->simplify($tiny, 2.0)));
    }

    public function testRepeatedPointsAreRemoved(): void
    {
        $ring = [[0, 0], [0, 0], [100, 0], [100, 0], [100, 100], [0, 100], [0, 100]];

        self::assertSame([[0, 0], [100, 0], [100, 100], [0, 100]], $this->simplifier->simplify($ring, 0.5));
    }

    public function testAThinSpikeIsMeasuredToTheEndOfTheSegment(): void
    {
        // The point (130, 0) lies on the line through (0,0)-(100,0) but 30 beyond its end, so it must stay.
        $ring = [[0, 0], [130, 0], [100, 0], [100, 100], [0, 100]];

        self::assertContains([130, 0], $this->simplifier->simplify($ring, 1.0));
    }

    public function testACircleWithManyPointsKeepsItsShape(): void
    {
        $ring = [];

        for ($i = 0; $i < 3600; $i++) {
            $angle = deg2rad($i / 10);
            $ring[] = [1000 * cos($angle), 1000 * sin($angle)];
        }

        $simplified = $this->simplifier->simplify($ring, 1.0);

        // Geometry gives the lower limit: a chord may bulge 1 unit away from a circle of radius 1000
        // only if it spans at most 5.1 degrees, so at least 71 points are needed. The algorithm
        // halves stretches instead of finding the best points, so it may need up to twice as many.
        self::assertGreaterThanOrEqual(71, count($simplified));
        self::assertLessThanOrEqual(142, count($simplified));

        // Every removed point is still within the tolerance of the new outline,
        // so the area can only have shrunk by a sliver.
        self::assertEqualsWithDelta(M_PI * 1000 ** 2, $this->area($simplified), M_PI * 1000 ** 2 * 0.002);
    }

    /**
     * @param list<array{float, float}> $ring
     */
    private function area(array $ring): float
    {
        $sum = 0.0;
        $count = count($ring);

        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[($i + 1) % $count];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return abs($sum) / 2;
    }
}
