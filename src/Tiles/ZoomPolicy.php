<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use InvalidArgumentException;

/**
 * Decides what a tile of a given zoom contains. This is what keeps the map
 * smooth when the whole district is on screen.
 *
 * Zoomed far out, one screen pixel covers tens of metres and most parcels
 * are smaller than a pixel. Sending them anyway would make tiles of many
 * megabytes that show nothing but noise. So:
 *
 * - from $allParcelsFromZoom on, a tile holds every parcel;
 * - below it, only parcels that would cover at least $minParcelPixels screen
 *   pixels. One zoom level further out a pixel covers four times the area,
 *   so the threshold grows four times with it;
 * - boundaries are simplified by a fraction of a pixel, except at the last
 *   zoom, whose tiles are magnified when the map zooms in further.
 *
 * Outlines of cadastral units are in every tile, so even the widest view
 * shows structure.
 *
 * The numbers are constructor arguments so they can be tuned by measuring.
 */
final class ZoomPolicy
{
    private const EARTH_CIRCUMFERENCE_M = 40075016.686;

    /** MapLibre draws a vector tile across 512 screen pixels at the zoom the tile was made for. */
    private const TILE_SIZE_PIXELS = 512;

    /**
     * Mercator stretches the map towards the poles, so the ground size of a
     * pixel depends on latitude. The district of Jicin lies between 50.2 and
     * 50.6 degrees north; within it the difference is under one percent.
     */
    private const LATITUDE = 50.4;

    /**
     * @param int   $minZoom            widest zoom with tiles; the whole district fits on a screen at about zoom 10
     * @param int   $maxZoom            deepest zoom with tiles; beyond it the map magnifies these
     * @param int   $allParcelsFromZoom from this zoom on nothing is left out
     * @param float $minParcelPixels    below that zoom: the smallest parcel worth drawing, in screen pixels of area
     * @param float $simplifyTolerance  how far a simplified boundary may move, in tile units (8 units = 1 pixel)
     */
    public function __construct(
        public readonly int $minZoom = 8,
        public readonly int $maxZoom = 16,
        public readonly int $allParcelsFromZoom = 14,
        public readonly float $minParcelPixels = 4.0,
        public readonly float $simplifyTolerance = 1.0,
    ) {
        if ($minZoom < 0 || $minZoom > $maxZoom) {
            throw new InvalidArgumentException(sprintf('Zoom range %d-%d makes no sense.', $minZoom, $maxZoom));
        }
    }

    public function covers(int $zoom): bool
    {
        return $zoom >= $this->minZoom && $zoom <= $this->maxZoom;
    }

    /**
     * The smallest official area, in square metres, a parcel must have to be put into a tile of this zoom.
     */
    public function minimumParcelAreaM2(int $zoom): int
    {
        if ($zoom >= $this->allParcelsFromZoom) {
            return 0;
        }

        return (int) round($this->minParcelPixels * $this->metresPerPixel($zoom) ** 2);
    }

    /**
     * How far, in tile units, simplification may move a boundary at this zoom; 0 means "do not simplify".
     */
    public function simplifyToleranceAt(int $zoom): float
    {
        return $zoom >= $this->maxZoom ? 0.0 : $this->simplifyTolerance;
    }

    /**
     * How many metres of ground one screen pixel shows when a tile of this
     * zoom is drawn at its own zoom. It halves with every zoom level.
     */
    public function metresPerPixel(int $zoom): float
    {
        return self::EARTH_CIRCUMFERENCE_M * cos(deg2rad(self::LATITUDE)) / (self::TILE_SIZE_PIXELS * 2 ** $zoom);
    }
}
