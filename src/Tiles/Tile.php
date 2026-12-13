<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use InvalidArgumentException;

/**
 * One square of the map: zoom level, column and row, as in the URL /tiles/{z}/{x}/{y}.
 *
 * At zoom 0 the whole world is a single square. Each further zoom cuts every
 * square into four, so zoom z has 2^z columns and 2^z rows. Column 0 is at
 * longitude -180, row 0 at the top (north). The world is flattened with the
 * Web Mercator projection, the one used by OpenStreetMap and MapLibre.
 *
 * Inside a tile, positions are whole numbers from 0 to 4096 (EXTENT) in both
 * directions, with y pointing down.
 */
final class Tile
{
    public const EXTENT = 4096;

    /** Far beyond what this app serves; the limit only keeps 2^zoom a sane number. */
    private const MAX_ZOOM = 24;

    public function __construct(
        public readonly int $zoom,
        public readonly int $x,
        public readonly int $y,
    ) {
        if ($zoom < 0 || $zoom > self::MAX_ZOOM) {
            throw new InvalidArgumentException(sprintf('Zoom %d is outside 0-%d.', $zoom, self::MAX_ZOOM));
        }

        $size = 2 ** $zoom;

        if ($x < 0 || $x >= $size || $y < 0 || $y >= $size) {
            throw new InvalidArgumentException(sprintf(
                'Tile %d/%d/%d does not exist: zoom %d has columns and rows 0-%d.',
                $zoom,
                $x,
                $y,
                $zoom,
                $size - 1,
            ));
        }
    }

    /** The tile of the given zoom that contains a point. */
    public static function containing(float $lon, float $lat, int $zoom): self
    {
        $last = 2 ** $zoom - 1;
        [$column, $row] = self::worldPosition($lon, $lat, 2 ** $zoom);

        // The clamp matters for a point exactly on the eastern or southern edge of the world.
        return new self($zoom, max(0, min($last, (int) floor($column))), max(0, min($last, (int) floor($row))));
    }

    /**
     * All tiles of the given zoom that a box touches, row by row from the north-west.
     *
     * @param array{float, float, float, float} $box [minLon, minLat, maxLon, maxLat]
     *
     * @return iterable<self>
     */
    public static function covering(array $box, int $zoom): iterable
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $box;
        // Rows are counted from the north, so the top-left tile holds the largest latitude.
        $topLeft = self::containing($minLon, $maxLat, $zoom);
        $bottomRight = self::containing($maxLon, $minLat, $zoom);

        for ($y = $topLeft->y; $y <= $bottomRight->y; $y++) {
            for ($x = $topLeft->x; $x <= $bottomRight->x; $x++) {
                yield new self($zoom, $x, $y);
            }
        }
    }

    /**
     * The area the tile covers, optionally grown on every side.
     *
     * @param int $buffer how far to grow, in tile units (4096 = a whole tile)
     *
     * @return array{float, float, float, float} [minLon, minLat, maxLon, maxLat]
     */
    public function bounds(int $buffer = 0): array
    {
        $size = 2 ** $this->zoom;
        $margin = $buffer / self::EXTENT;

        return [
            self::longitude(($this->x - $margin) / $size),
            self::latitude(($this->y + 1 + $margin) / $size),
            self::longitude(($this->x + 1 + $margin) / $size),
            self::latitude(($this->y - $margin) / $size),
        ];
    }

    /**
     * Converts a line of [longitude, latitude] points to positions inside this tile.
     *
     * The results are not rounded and not limited to 0-4096: a point outside
     * the tile gets a position outside that range, which is what clipping needs.
     *
     * @param list<array{float, float}> $points
     *
     * @return list<array{float, float}> [x, y] in tile units, y pointing down
     */
    public function project(array $points): array
    {
        // Positions are first measured in tile units from the top-left corner of the world.
        $worldSize = self::EXTENT * 2 ** $this->zoom;
        $originX = $this->x * self::EXTENT;
        $originY = $this->y * self::EXTENT;
        $projected = [];

        // The formula of worldPosition() is repeated here instead of called:
        // this loop runs for every point of every parcel in a tile.
        foreach ($points as [$lon, $lat]) {
            $projected[] = [
                ($lon + 180) / 360 * $worldSize - $originX,
                (0.5 - asinh(tan(deg2rad($lat))) / (2 * M_PI)) * $worldSize - $originY,
            ];
        }

        return $projected;
    }

    /**
     * Web Mercator: where a point lies on a square world that is $worldSize wide and high.
     *
     * Longitude maps to x linearly. Latitude is stretched towards the poles
     * by the Mercator function ln(tan(lat) + 1/cos(lat)), which is the same
     * as asinh(tan(lat)).
     *
     * @return array{float, float}
     */
    private static function worldPosition(float $lon, float $lat, float $worldSize): array
    {
        return [
            ($lon + 180) / 360 * $worldSize,
            (0.5 - asinh(tan(deg2rad($lat))) / (2 * M_PI)) * $worldSize,
        ];
    }

    /** Inverse of the x half of worldPosition(), for x as a fraction (0-1) of the world's width. */
    private static function longitude(float $fraction): float
    {
        return $fraction * 360 - 180;
    }

    /** Inverse of the y half of worldPosition(), for y as a fraction (0-1) of the world's height. */
    private static function latitude(float $fraction): float
    {
        return rad2deg(atan(sinh(M_PI * (1 - 2 * $fraction))));
    }
}
