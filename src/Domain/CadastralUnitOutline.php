<?php

declare(strict_types=1);

namespace ParcelMap\Domain;

/**
 * Boundary of a cadastral unit (katastralni uzemi) from the CPX dataset.
 *
 * The map draws these outlines when zoomed out too far to show single parcels.
 */
final class CadastralUnitOutline
{
    /**
     * @param list<list<list<array{float, float}>>> $polygons one entry per polygon; each polygon is a list of
     *                                                        rings of [lon, lat] points, outer boundary first
     */
    public function __construct(
        public readonly int $code,
        public readonly string $name,
        public readonly array $polygons,
    ) {
    }

    /**
     * @return array{type: string, coordinates: list<list<list<array{float, float}>>>}
     */
    public function geoJsonGeometry(): array
    {
        return ['type' => 'MultiPolygon', 'coordinates' => $this->polygons];
    }
}
