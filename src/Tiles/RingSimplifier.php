<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

/**
 * Removes points a viewer could not tell are missing (the Douglas-Peucker algorithm).
 *
 * Take two points of the ring and the stretch of boundary between them.
 * If every point on that stretch is closer than the tolerance to the
 * straight line joining the two, the stretch is replaced by the line.
 * Otherwise the farthest point is kept and both halves are examined the
 * same way.
 *
 * With a tolerance well below a screen pixel the shape looks the same and
 * the tile gets smaller, which matters at low zooms where a tile holds
 * thousands of parcels.
 *
 * A ring is a list of [x, y] points whose last point connects back to the
 * first without repeating it.
 */
final class RingSimplifier
{
    /**
     * @param list<array{int|float, int|float}> $ring
     * @param float                             $tolerance largest allowed distance between the old and the new
     *                                                     boundary, in the units of the coordinates
     *
     * @return list<array{int|float, int|float}> a sub-list of the ring's points, in the same order; a ring that
     *                                           is smaller than the tolerance all over shrinks to one or two
     *                                           points and is then no longer a shape
     */
    public function simplify(array $ring, float $tolerance): array
    {
        $count = count($ring);

        if ($count < 3 || $tolerance <= 0) {
            return $ring;
        }

        // The ring is walked as a line that starts and ends at its first point.
        $points = $ring;
        $points[] = $ring[0];

        $keep = array_fill(0, $count + 1, false);
        $keep[0] = true;
        $keep[$count] = true;

        $toleranceSquared = $tolerance * $tolerance;

        // A list of stretches still to examine instead of recursion:
        // a boundary can have thousands of points, a call stack that deep is not safe.
        $stretches = [[0, $count]];

        while ($stretches !== []) {
            [$first, $last] = array_pop($stretches);

            $farthest = -1;
            $farthestDistance = $toleranceSquared;

            for ($i = $first + 1; $i < $last; $i++) {
                $distance = $this->squaredDistanceToSegment($points[$i], $points[$first], $points[$last]);

                if ($distance > $farthestDistance) {
                    $farthest = $i;
                    $farthestDistance = $distance;
                }
            }

            if ($farthest !== -1) {
                $keep[$farthest] = true;
                $stretches[] = [$first, $farthest];
                $stretches[] = [$farthest, $last];
            }
        }

        $simplified = [];

        for ($i = 0; $i < $count; $i++) {
            if ($keep[$i]) {
                $simplified[] = $ring[$i];
            }
        }

        return $simplified;
    }

    /**
     * Squared distance from $point to the segment $a-$b. Squared, because
     * comparing needs no square root.
     *
     * @param array{int|float, int|float} $point
     * @param array{int|float, int|float} $a
     * @param array{int|float, int|float} $b
     */
    private function squaredDistanceToSegment(array $point, array $a, array $b): float
    {
        $segmentX = $b[0] - $a[0];
        $segmentY = $b[1] - $a[1];
        $lengthSquared = $segmentX * $segmentX + $segmentY * $segmentY;

        // Where the point's perpendicular meets the segment: 0 at $a, 1 at $b.
        // Limited to that range, so beyond either end the distance to the end counts.
        // A segment of no length (the very first stretch, from the first point
        // back to itself) is simply its one point.
        $t = $lengthSquared > 0
            ? max(0.0, min(1.0, (($point[0] - $a[0]) * $segmentX + ($point[1] - $a[1]) * $segmentY) / $lengthSquared))
            : 0.0;

        $dx = $point[0] - ($a[0] + $t * $segmentX);
        $dy = $point[1] - ($a[1] + $t * $segmentY);

        return $dx * $dx + $dy * $dy;
    }
}
