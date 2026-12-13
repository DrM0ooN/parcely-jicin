<?php

declare(strict_types=1);

namespace ParcelMap\Api;

use ParcelMap\Http\Request;
use ParcelMap\Http\Response;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use ParcelMap\Tiles\ZoomPolicy;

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

    /** Codes of cadastral units have six digits; a little slack costs nothing. */
    private const MAX_UNIT_CODE_DIGITS = 9;

    /** The longest parcel number in the data is far shorter; the cap only stops absurd input. */
    private const MAX_NUMBER_LENGTH = 32;

    /** The largest parcel of the district has seven digits of square metres; nine never overflow. */
    private const MAX_AREA_DIGITS = 9;

    /** The search feeds a suggestion list, which is useless when long. */
    private const SEARCH_LIMIT = 10;

    /**
     * The page of a parcel in the official cadastre viewer (Nahlizeni do KN). It adds what the open
     * data lacks, the number of the title deed (LV); owner details are behind a login or CAPTCHA there.
     */
    private const CADASTRE_URL = 'https://nahlizenidokn.cuzk.gov.cz/ZobrazObjekt.aspx?typ=parcela&id=%d';

    public function __construct(
        private readonly ParcelRepository $parcels,
        private readonly CodeList $landTypes,
        private readonly CodeList $landUses,
        private readonly ZoomPolicy $zoomPolicy,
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

    /**
     * GET /api/parcels?unit=<code>&number=<text> - parcels of a cadastral
     * unit whose number starts with the text, for "find parcel 1854/36 in Jicin".
     */
    public function search(Request $request): Response
    {
        $unit = $request->query('unit', '');
        $number = trim($request->query('number', ''));

        if (!$this->isNumber($unit, self::MAX_UNIT_CODE_DIGITS)) {
            return Response::error(400, 'The parameter "unit" must be the numeric code of a cadastral unit.');
        }

        if ($number === '' || strlen($number) > self::MAX_NUMBER_LENGTH) {
            return Response::error(400, sprintf(
                'The parameter "number" must be the start of a parcel number, 1 to %d characters long.',
                self::MAX_NUMBER_LENGTH,
            ));
        }

        $rows = $this->parcels->searchParcels((int) $unit, $number, self::SEARCH_LIMIT);

        return Response::json([
            'parcels' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'label' => $row['label'],
                'cadastralUnit' => ['code' => $row['cadastral_unit_code'], 'name' => $row['cadastral_unit_name']],
                'referencePoint' => $this->referencePoint($row),
                'boundingBox' => $this->boundingBox($row),
            ], $rows),
        ]);
    }

    /**
     * GET /api/parcels/summary?minArea=<m2>&landTypes=<code,code> - how many parcels of everything
     * that is imported pass the filter of the map, and how much land they are together.
     *
     * Both parameters may be left out: no minArea means no minimum, no landTypes means every
     * land type. An empty landTypes means "none of them", and nothing matches.
     */
    public function summary(Request $request): Response
    {
        // Taken from the raw query on purpose: Request::query() cannot tell "left out" from
        // "sent as a list" (landTypes[]=Garden), and the latter is a mistake worth reporting.
        $minArea = $request->query['minArea'] ?? '0';
        $landTypes = $request->query['landTypes'] ?? null;

        if (!is_string($minArea) || !$this->isNumber($minArea, self::MAX_AREA_DIGITS)) {
            return Response::error(400, 'The parameter "minArea" must be a whole number of square metres.');
        }

        $totals = $this->parcels->totalsByLandType((int) $minArea);

        if ($landTypes !== null) {
            $wanted = is_string($landTypes) ? $this->knownLandTypes($landTypes) : null;

            if ($wanted === null) {
                return Response::error(
                    400,
                    'The parameter "landTypes" must be land type codes separated by commas, '
                    . 'for example "ArableGround,Forest".',
                );
            }

            $totals = array_intersect_key($totals, array_flip($wanted));
        }

        return Response::json([
            'parcelCount' => array_sum(array_column($totals, 'parcelCount')),
            'areaM2' => array_sum(array_column($totals, 'areaM2')),
        ]);
    }

    /**
     * GET /api/units - the imported cadastral units with the figures the district overview is
     * drawn from, and the place for their names on the map.
     *
     * Everything here was computed when the unit was imported; the request only reads it.
     */
    public function units(): Response
    {
        $landTypes = $this->parcels->landTypesByUnit();

        return Response::json([
            'units' => array_map(fn (array $row): array => [
                'code' => $row['code'],
                'name' => $row['name'],
                'parcelCount' => $row['parcel_count'],
                // A unit can be imported and still have no parcels, and then no extent either.
                'extent' => $row['min_lon'] === null ? null : $this->boundingBox($row),
                'labelPoint' => $this->labelPoint($row),
                'statistics' => $this->statistics($row, $landTypes[$row['code']] ?? []),
            ], $this->parcels->units()),
        ]);
    }

    /**
     * GET /api/meta - what the page needs before it can draw anything: where the data is, how much
     * there is, which version of it (for tile URLs), which zooms have tiles, and the land-type legend.
     */
    public function meta(): Response
    {
        $summary = $this->parcels->summary();

        return Response::json([
            'unitCount' => $summary['unitCount'],
            'parcelCount' => $summary['parcelCount'],
            'extent' => $summary['extent'],
            'importedAt' => $summary['lastImportedAt'],
            'dataVersion' => $this->parcels->dataVersion(),
            // The zooms that have tiles; the map magnifies the deepest ones when zoomed in further.
            // Below allParcelsFromZoom small parcels are left out, and the page says so.
            'tiles' => [
                'minZoom' => $this->zoomPolicy->minZoom,
                'maxZoom' => $this->zoomPolicy->maxZoom,
                'allParcelsFromZoom' => $this->zoomPolicy->allParcelsFromZoom,
            ],
            'landTypes' => array_map(static fn (array $row): array => [
                'code' => $row['code'],
                'label' => $row['label_cs'],
                'color' => $row['color'],
            ], $this->landTypes->rows()),
        ]);
    }

    /**
     * Splits "ArableGround,Forest" into its codes.
     *
     * @return list<string>|null null when one of them is not a land type; an empty text is an empty list
     */
    private function knownLandTypes(string $commaSeparated): ?array
    {
        $codes = $commaSeparated === '' ? [] : explode(',', $commaSeparated);

        foreach ($codes as $code) {
            if (!$this->landTypes->has($code)) {
                return null;
            }
        }

        return $codes;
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
     * Where the map writes the name of the unit. The import stores a point inside the outline;
     * a database imported before that has none until `stats:build` is run, and its names go to
     * the middle of the parcels meanwhile, so that the map is never without them.
     *
     * @param array<string, mixed> $row a row of ParcelRepository::units()
     *
     * @return array{float, float}|null [lon, lat]; null for a unit without parcels
     */
    private function labelPoint(array $row): ?array
    {
        if ($row['label_lon'] !== null) {
            return [$row['label_lon'], $row['label_lat']];
        }

        if ($row['min_lon'] === null) {
            return null;
        }

        return [
            round(($row['min_lon'] + $row['max_lon']) / 2, 7),
            round(($row['min_lat'] + $row['max_lat']) / 2, 7),
        ];
    }

    /**
     * @param array<string, mixed>                                  $row       a row of ParcelRepository::units()
     * @param array<string, array{parcelCount: int, areaM2: int}> $landTypes what the unit has of each land type
     *
     * @return array<string, mixed>|null null for a unit without parcels, or one whose statistics were never computed
     */
    private function statistics(array $row, array $landTypes): ?array
    {
        if ($landTypes === []) {
            return null;
        }

        $area = array_sum(array_column($landTypes, 'areaM2'));
        $arable = $landTypes[UnitStatistics::ARABLE_LAND] ?? ['parcelCount' => 0, 'areaM2' => 0];

        return [
            'areaM2' => $area,
            'arableAreaM2' => $arable['areaM2'],
            // A part of the whole, 0 to 1; four decimals are a hundredth of a percent.
            'arableShare' => $area > 0 ? round($arable['areaM2'] / $area, 4) : null,
            'arableParcelCount' => $arable['parcelCount'],
            'arableMedianM2' => $row['arable_median_m2'],
            'landTypeAreasM2' => array_map(static fn (array $totals): int => $totals['areaM2'], $landTypes),
        ];
    }

    /**
     * The spatial index stores 32-bit floats, which come back as numbers like
     * 15.378210067749023. Seven decimals (about a centimetre) is the precision
     * of the source data; anything beyond that is noise.
     *
     * @param array<string, mixed> $row
     *
     * @return array{float, float, float, float}
     */
    private function boundingBox(array $row): array
    {
        return [
            round($row['min_lon'], 7),
            round($row['min_lat'], 7),
            round($row['max_lon'], 7),
            round($row['max_lat'], 7),
        ];
    }
}
