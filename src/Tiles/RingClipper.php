<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

/**
 * Cuts a polygon ring down to a rectangle (the Sutherland-Hodgman algorithm).
 *
 * A tile must only contain the part of a parcel that lies in it. The
 * algorithm trims the ring four times, once along each side of the
 * rectangle: walking around the ring, it keeps the points on the inner side
 * and adds a new point wherever the ring crosses the side.
 *
 * Where a ring leaves the rectangle and comes back, the result runs along
 * the rectangle's edge. For a filled shape that is exactly right. Drawn as
 * an outline it would show as a line that is not a real boundary, which is
 * why tiles are clipped to a rectangle a little larger than the tile: those
 * edges then fall outside the visible part.
 *
 * A ring is a list of [x, y] points whose last point connects back to the
 * first without repeating it.
 */
final class RingClipper
{
    private const X = 0;
    private const Y = 1;

    public function __construct(
        private readonly float $minX,
        private readonly float $minY,
        private readonly float $maxX,
        private readonly float $maxY,
    ) {
    }

    /**
     * @param list<array{float, float}> $ring
     *
     * @return list<array{float, float}> the part of the ring inside the rectangle; empty when nothing is
     */
    public function clip(array $ring): array
    {
        if ($ring === []) {
            return [];
        }

        $xs = array_column($ring, self::X);
        $ys = array_column($ring, self::Y);

        // Most parcels lie entirely inside the tile or entirely outside it. Their
        // bounding box settles that at once, without walking the ring four times.
        if (min($xs) >= $this->minX && max($xs) <= $this->maxX && min($ys) >= $this->minY && max($ys) <= $this->maxY) {
            return $ring;
        }

        if (max($xs) < $this->minX || min($xs) > $this->maxX || max($ys) < $this->minY || min($ys) > $this->maxY) {
            return [];
        }

        $ring = $this->keepSide($ring, self::X, $this->minX, true);
        $ring = $this->keepSide($ring, self::X, $this->maxX, false);
        $ring = $this->keepSide($ring, self::Y, $this->minY, true);

        return $this->keepSide($ring, self::Y, $this->maxY, false);
    }

    /**
     * Keeps the part of the ring on one side of a horizontal or vertical line.
     *
     * @param list<array{float, float}> $ring
     * @param int                       $axis      self::X for a vertical line (x = $limit), self::Y for a horizontal one
     * @param bool                      $keepAbove true keeps coordinates >= $limit, false keeps those <= $limit
     *
     * @return list<array{float, float}>
     */
    private function keepSide(array $ring, int $axis, float $limit, bool $keepAbove): array
    {
        if ($ring === []) {
            return [];
        }

        $kept = [];
        $previous = $ring[count($ring) - 1];
        $previousInside = $keepAbove ? $previous[$axis] >= $limit : $previous[$axis] <= $limit;

        foreach ($ring as $point) {
            $inside = $keepAbove ? $point[$axis] >= $limit : $point[$axis] <= $limit;

            // The edge from $previous to $point crosses the line: the crossing becomes a point of the result.
            if ($inside !== $previousInside) {
                $kept[] = $this->crossing($previous, $point, $axis, $limit);
            }

            if ($inside) {
                $kept[] = $point;
            }

            $previous = $point;
            $previousInside = $inside;
        }

        return $kept;
    }

    /**
     * The point where the segment from $a to $b meets the line.
     *
     * @param array{float, float} $a
     * @param array{float, float} $b
     *
     * @return array{float, float}
     */
    private function crossing(array $a, array $b, int $axis, float $limit): array
    {
        // How far along the segment the crossing lies: 0 at $a, 1 at $b.
        $t = ($limit - $a[$axis]) / ($b[$axis] - $a[$axis]);

        return $axis === self::X
            ? [$limit, $a[self::Y] + $t * ($b[self::Y] - $a[self::Y])]
            : [$a[self::X] + $t * ($b[self::X] - $a[self::X]), $limit];
    }
}
