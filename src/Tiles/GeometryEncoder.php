<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

/**
 * Writes polygons the way the Mapbox Vector Tile format stores geometry.
 *
 * A shape is a list of drawing commands for a pen: MoveTo (lift the pen and
 * go to a point), LineTo (draw to the next points) and ClosePath (draw back
 * to where the ring started). Each command is one integer holding the
 * command and how many times it repeats; the points follow as steps from
 * the previous point (dx, dy), not as positions. Steps are small numbers,
 * and small numbers take one byte in a tile.
 *
 * The format has rules the encoder takes care of, so that its callers can
 * hand it rings as they come out of clipping and rounding:
 *
 * - a ring needs at least three different points and must enclose an area;
 * - the direction of a ring says what it is: an outer boundary goes
 *   clockwise on the screen (positive area, as y points down), a hole
 *   counter-clockwise. A hole wound the wrong way would be drawn as a
 *   filled shape on top of its parcel;
 * - the point that closes a ring is not written, ClosePath stands for it.
 *
 * A ring is a list of [x, y] whole-number points whose last point connects
 * back to the first without repeating it.
 */
final class GeometryEncoder
{
    private const MOVE_TO = 1;
    private const LINE_TO = 2;
    private const CLOSE_PATH = 7;

    /**
     * @param list<list<list<array{int, int}>>> $polygons each polygon is a list of rings: the outer boundary
     *                                                    first, then its holes
     *
     * @return list<int> the command integers; empty when no polygon had a drawable outer boundary
     */
    public function polygons(array $polygons): array
    {
        $commands = [];
        // The pen position carries over from ring to ring and from polygon to polygon.
        $penX = 0;
        $penY = 0;

        foreach ($polygons as $rings) {
            foreach (array_values($rings) as $index => $ring) {
                $isOuter = $index === 0;
                $ring = $this->withoutRepeatedPoints($ring);
                $area = count($ring) < 3 ? 0 : self::doubledSignedArea($ring);

                if ($area === 0) {
                    if ($isOuter) {
                        // Without its outer boundary a polygon is nothing; its holes go with it.
                        break;
                    }

                    continue;
                }

                // Positive area means clockwise on the screen: right for an outer boundary, wrong for a hole.
                if (($area > 0) !== $isOuter) {
                    $ring = array_reverse($ring);
                }

                $commands[] = self::command(self::MOVE_TO, 1);
                $commands[] = self::zigzag($ring[0][0] - $penX);
                $commands[] = self::zigzag($ring[0][1] - $penY);
                [$penX, $penY] = $ring[0];

                $commands[] = self::command(self::LINE_TO, count($ring) - 1);

                for ($i = 1, $count = count($ring); $i < $count; $i++) {
                    $commands[] = self::zigzag($ring[$i][0] - $penX);
                    $commands[] = self::zigzag($ring[$i][1] - $penY);
                    [$penX, $penY] = $ring[$i];
                }

                // ClosePath draws the last edge but leaves the pen where it was.
                $commands[] = self::command(self::CLOSE_PATH, 1);
            }
        }

        return $commands;
    }

    /**
     * Maps signed steps to non-negative integers with the small ones first:
     * 0, -1, 1, -2, 2 ... become 0, 1, 2, 3, 4 ... A step of -1 would
     * otherwise be stored as a huge number and take ten bytes.
     */
    public static function zigzag(int $value): int
    {
        return ($value << 1) ^ ($value >> 63);
    }

    /**
     * Twice the area of a ring by the surveyor's (shoelace) formula. Doubled,
     * so that whole-number points give a whole number and zero means exactly
     * "no area". In tile coordinates, where y points down, the result is
     * positive for a ring that goes clockwise on the screen.
     *
     * @param list<array{int, int}> $ring
     */
    public static function doubledSignedArea(array $ring): int
    {
        $sum = 0;
        $count = count($ring);

        for ($i = 0; $i < $count; $i++) {
            $next = $ring[($i + 1) % $count];
            $sum += $ring[$i][0] * $next[1] - $next[0] * $ring[$i][1];
        }

        return $sum;
    }

    private static function command(int $id, int $count): int
    {
        return ($id & 0x7) | ($count << 3);
    }

    /**
     * Rounding to whole tile units makes neighbouring points fall on the same
     * spot. A step of (0, 0) draws nothing, so such points are dropped,
     * including a last point that repeats the first.
     *
     * @param list<array{int, int}> $ring
     *
     * @return list<array{int, int}>
     */
    private function withoutRepeatedPoints(array $ring): array
    {
        $distinct = [];
        $previous = null;

        foreach ($ring as $point) {
            if ($point !== $previous) {
                $distinct[] = $point;
                $previous = $point;
            }
        }

        if (count($distinct) > 1 && $distinct[0] === $distinct[count($distinct) - 1]) {
            array_pop($distinct);
        }

        return $distinct;
    }
}
