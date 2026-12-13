<?php

declare(strict_types=1);

namespace ParcelMap\Api;

use ParcelMap\Http\Request;
use ParcelMap\Http\Response;
use ParcelMap\Storage\ParcelRepository;

/**
 * The JSON endpoints behind the map: each public method answers one route.
 *
 * The work is split in two: ParcelRepository fetches database rows, this
 * class checks the input and decides how the answer looks as JSON.
 * Coordinates are always [longitude, latitude], bounding boxes
 * [minLon, minLat, maxLon, maxLat] - the order GeoJSON and MapLibre use.
 */
final class ParcelApi
{
    /**
     * Parcel ids have up to 12 digits today. 18 digits always fit a 64-bit
     * integer, so a longer number is refused before it could overflow.
     */
    private const MAX_ID_DIGITS = 18;

    /** The page of the official cadastre viewer for a parcel; it is where owners are listed. */
    private const CADASTRE_URL = 'https://nahlizenidokn.cuzk.gov.cz/ZobrazObjekt.aspx?typ=parcela&id=%d';

    public function __construct(
        private readonly ParcelRepository $parcels,
        private readonly CodeList $landTypes,
        private readonly CodeList $landUses,
    ) {
    }

    /**
     * GET /api/parcels/{id} - everything the detail panel shows about one parcel.
     *
     * @param array<string, string> $params
     */
    public function parcel(Request $request, array $params): Response
    {
        $id = $params['id'] ?? '';

        if (!$this->isNumber($id, self::MAX_ID_DIGITS)) {
            return Response::error(400, 'The parcel id must be a whole number.');
        }

        $row = $this->parcels->findParcel((int) $id);

        if ($row === null) {
            return Response::error(404, 'There is no parcel with this id in the imported data.');
        }

        return Response::json([
            'id' => $row['id'],
            'label' => $row['label'],
            'areaM2' => $row['area_m2'],
            'cadastralUnit' => ['code' => $row['cadastral_unit_code'], 'name' => $row['cadastral_unit_name']],
            'municipality' => ['code' => $row['municipality_code'], 'name' => $row['municipality_name']],
            'landType' => $this->codeWithLabel($row['land_type'], $this->landTypes),
            'landUse' => $this->codeWithLabel($row['land_use'], $this->landUses),
            'hasBuilding' => $row['building_id'] !== null,
            'changedAt' => $row['changed_at'],
            'referencePoint' => $this->referencePoint($row),
            'boundingBox' => $this->boundingBox($row),
            'geometry' => json_decode($row['geometry'], true, flags: JSON_THROW_ON_ERROR),
            'cadastreUrl' => sprintf(self::CADASTRE_URL, $row['id']),
        ]);
    }

    private function isNumber(string $text, int $maxDigits): bool
    {
        return ctype_digit($text) && strlen($text) <= $maxDigits;
    }

    /**
     * @return array{code: string, label: string}|null null when the parcel has no such value
     */
    private function codeWithLabel(?string $code, CodeList $list): ?array
    {
        return $code === null ? null : ['code' => $code, 'label' => $list->label($code)];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{float, float}|null
     */
    private function referencePoint(array $row): ?array
    {
        return $row['ref_lon'] === null ? null : [$row['ref_lon'], $row['ref_lat']];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{float, float, float, float}
     */
    private function boundingBox(array $row): array
    {
        return [$row['min_lon'], $row['min_lat'], $row['max_lon'], $row['max_lat']];
    }
}
