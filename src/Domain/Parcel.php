<?php

declare(strict_types=1);

namespace ParcelMap\Domain;

/**
 * One cadastral parcel as published in the CUZK "CPX" dataset.
 *
 * Coordinates are [longitude, latitude] in ETRS89 (EPSG:4258), which for map
 * display is interchangeable with WGS84.
 */
final class Parcel
{
    /**
     * @param int                             $id              parcel id in the cadastre (ISKN); also used by Nahlizeni do KN
     * @param string                          $label           parcel number as drawn in the cadastral map, e.g. "st. 4678" or "123/4"
     * @param string|null                     $landType        CPX codelist key (druh pozemku), e.g. "ArableGround"
     * @param string|null                     $landUse         CPX codelist key (zpusob vyuziti), e.g. "Road"
     * @param string|null                     $changedAt       ISO 8601 time of the last change of the parcel in the dataset
     * @param array{float, float}|null        $referencePoint  point guaranteed to lie inside the parcel
     * @param list<list<array{float, float}>> $rings           polygon rings; the first is the outer boundary, the rest are holes
     */
    public function __construct(
        public readonly int $id,
        public readonly int $cadastralUnitCode,
        public readonly int $municipalityCode,
        public readonly string $municipalityName,
        public readonly string $label,
        public readonly ?int $areaM2,
        public readonly ?string $landType,
        public readonly ?string $landUse,
        public readonly ?int $buildingId,
        public readonly ?string $changedAt,
        public readonly ?array $referencePoint,
        public readonly array $rings,
    ) {
    }

    /**
     * @return array{float, float, float, float} [minLon, minLat, maxLon, maxLat]
     */
    public function boundingBox(): array
    {
        // Holes lie inside the outer ring, so the outer ring alone defines the extent.
        $lons = array_column($this->rings[0], 0);
        $lats = array_column($this->rings[0], 1);

        return [min($lons), min($lats), max($lons), max($lats)];
    }

    /**
     * @return array{type: string, coordinates: list<list<array{float, float}>>}
     */
    public function geoJsonGeometry(): array
    {
        return ['type' => 'Polygon', 'coordinates' => $this->rings];
    }
}
