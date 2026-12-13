<?php

declare(strict_types=1);

namespace ParcelMap\Domain;

/**
 * Finds the place for the name of a cadastral unit on the map.
 *
 * It is the centre of gravity of the unit's outline. A unit can consist of several separate
 * pieces; the point is then taken from the largest one, so the name never lands in the gap
 * between them. Holes are ignored.
 *
 * The centre of gravity of a strongly bent shape can lie outside the shape. For a label that
 * is acceptable, and the calculation stays a dozen lines.
 */
final class LabelPoint
{
    /**
     * @param list<list<list<array{float, float}>>> $polygons the coordinates of a GeoJSON MultiPolygon:
     *                                                        polygons, each a list of rings of [lon, lat]
     *                                                        points, outer boundary first
     *
     * @return array{float, float}|null [lon, lat], or null when no polygon has an area
     */
    public static function of(array $polygons): ?array
    {
        $largestArea = 0.0;
        $point = null;

        foreach ($polygons as $rings) {
            $outer = $rings[0] ?? [];

            if (count($outer) < 3) {
                continue;
            }

            // The shoelace formula: every edge adds one signed triangle between itself and the
            // origin. The first point serves as the origin, which keeps the numbers small and
            // the result exact enough even though the coordinates differ only far behind the
            // decimal point.
            [$originX, $originY] = $outer[0];
            $doubledArea = 0.0;
            $sumX = 0.0;
            $sumY = 0.0;

            for ($i = 0, $count = count($outer); $i < $count; $i++) {
                $x1 = $outer[$i][0] - $originX;
                $y1 = $outer[$i][1] - $originY;
                $x2 = $outer[($i + 1) % $count][0] - $originX;
                $y2 = $outer[($i + 1) % $count][1] - $originY;
                $cross = $x1 * $y2 - $x2 * $y1;

                $doubledArea += $cross;
                $sumX += ($x1 + $x2) * $cross;
                $sumY += ($y1 + $y2) * $cross;
            }

            if (abs($doubledArea) > $largestArea) {
                $largestArea = abs($doubledArea);
                $point = [
                    round($originX + $sumX / (3 * $doubledArea), 7),
                    round($originY + $sumY / (3 * $doubledArea), 7),
                ];
            }
        }

        return $point;
    }
}
