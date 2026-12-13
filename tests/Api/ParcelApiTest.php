<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Api;

use ParcelMap\Config;
use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use ParcelMap\Http\App;
use ParcelMap\Http\Request;
use ParcelMap\Http\Response;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use PHPUnit\Framework\TestCase;

/**
 * Calls the API the way the front controller does, through App::handle(),
 * against an in-memory database with a handful of parcels.
 */
final class ParcelApiTest extends TestCase
{
    private const JICIN = 659541;
    private const HOLIN = 641243;

    private ParcelRepository $repository;
    private UnitStatistics $statistics;
    private App $app;

    protected function setUp(): void
    {
        $database = new Database(Database::IN_MEMORY);
        $this->repository = new ParcelRepository($database);
        $this->statistics = new UnitStatistics($database);
        $this->app = new App(new Config(), $database);
    }

    public function testParcelDetail(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [
            new Parcel(
                id: 99632534010,
                cadastralUnitCode: self::JICIN,
                municipalityCode: 572659,
                municipalityName: 'Jičín',
                label: 'st. 4678',
                areaM2: 5,
                landType: 'BuiltUpArea',
                landUse: 'Road',
                buildingId: 4488897,
                changedAt: '2026-02-06T11:06:38Z',
                referencePoint: [15.3125, 50.4375],
                rings: [[[15.25, 50.5], [15.5, 50.5], [15.5, 50.75], [15.25, 50.5]]],
            ),
        ], null);

        $response = $this->get('/api/parcels/99632534010');

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame(
            [
                'id' => 99632534010,
                'label' => 'st. 4678',
                'areaM2' => 5,
                'cadastralUnit' => ['code' => self::JICIN, 'name' => 'Jičín'],
                'municipality' => ['code' => 572659, 'name' => 'Jičín'],
                'landType' => ['code' => 'BuiltUpArea', 'label' => 'Zastavěná plocha a nádvoří'],
                'landUse' => ['code' => 'Road', 'label' => 'Silnice'],
                'hasBuilding' => true,
                'changedAt' => '2026-02-06T11:06:38Z',
                'referencePoint' => [15.3125, 50.4375],
                'boundingBox' => [15.25, 50.5, 15.5, 50.75],
                'geometry' => [
                    'type' => 'Polygon',
                    'coordinates' => [[[15.25, 50.5], [15.5, 50.5], [15.5, 50.75], [15.25, 50.5]]],
                ],
                'cadastreUrl' => 'https://nahlizenidokn.cuzk.gov.cz/ZobrazObjekt.aspx?typ=parcela&id=99632534010',
            ],
            $this->decode($response),
        );
    }

    public function testParcelDetailLeavesOutWhatTheParcelDoesNotHave(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$this->parcel(1)], null);

        $parcel = $this->decode($this->get('/api/parcels/1'));

        self::assertNull($parcel['landUse']);
        self::assertNull($parcel['changedAt']);
        self::assertNull($parcel['referencePoint']);
        self::assertFalse($parcel['hasBuilding']);
    }

    public function testTheBoundingBoxIsRoundedToThePrecisionOfTheData(): void
    {
        // Unlike the other test coordinates, these cannot be stored exactly as 32-bit floats.
        $ring = [[15.3782677, 50.4524508], [15.378211, 50.4524241], [15.3782234, 50.4524166], [15.3782677, 50.4524508]];
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$this->parcel(1, ring: $ring)], null);

        [$minLon, $minLat, $maxLon, $maxLat] = $this->decode($this->get('/api/parcels/1'))['boundingBox'];

        foreach ([$minLon, $minLat, $maxLon, $maxLat] as $value) {
            self::assertSame(round($value, 7), $value);
        }

        // Still the box of the parcel, to within a metre or so.
        self::assertEqualsWithDelta(15.378211, $minLon, 0.00001);
        self::assertEqualsWithDelta(50.4524166, $minLat, 0.00001);
        self::assertEqualsWithDelta(15.3782677, $maxLon, 0.00001);
        self::assertEqualsWithDelta(50.4524508, $maxLat, 0.00001);
    }

    public function testAnUnknownParcelIsNotFound(): void
    {
        $response = $this->get('/api/parcels/1');

        self::assertSame(404, $response->status);
        self::assertArrayHasKey('error', $this->decode($response));
    }

    public function testAParcelIdThatIsNotANumberIsABadRequest(): void
    {
        foreach (['abc', '12a', '-5', '1.5', '1234567890123456789'] as $id) {
            $response = $this->get('/api/parcels/' . $id);

            self::assertSame(400, $response->status, $id);
            self::assertArrayHasKey('error', $this->decode($response));
        }
    }

    public function testSearchFindsParcelsByTheStartOfTheirNumber(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [
            $this->parcel(1, label: '1854/36'),
            $this->parcel(2, label: '1854'),
            $this->parcel(3, label: '2388'),
        ], null);
        $this->repository->replaceUnit(new CadastralUnit(self::HOLIN, 'Holín'), [
            $this->parcel(10, unit: self::HOLIN, label: '1854'),
        ], null);

        $response = $this->get('/api/parcels', ['unit' => (string) self::JICIN, 'number' => ' 1854 ']);

        self::assertSame(200, $response->status);
        self::assertSame(
            [
                'parcels' => [
                    [
                        'id' => 2,
                        'label' => '1854',
                        'cadastralUnit' => ['code' => self::JICIN, 'name' => 'Jičín'],
                        'referencePoint' => null,
                        'boundingBox' => [15.25, 50.5, 15.5, 50.75],
                    ],
                    [
                        'id' => 1,
                        'label' => '1854/36',
                        'cadastralUnit' => ['code' => self::JICIN, 'name' => 'Jičín'],
                        'referencePoint' => null,
                        'boundingBox' => [15.25, 50.5, 15.5, 50.75],
                    ],
                ],
            ],
            $this->decode($response),
        );
    }

    public function testSearchReturnsAtMostTenParcels(): void
    {
        $parcels = [];

        for ($id = 1; $id <= 12; $id++) {
            $parcels[] = $this->parcel($id, label: '7' . $id);
        }

        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), $parcels, null);

        $found = $this->decode($this->get('/api/parcels', ['unit' => (string) self::JICIN, 'number' => '7']));

        self::assertCount(10, $found['parcels']);
    }

    public function testSearchInAUnitThatIsNotImportedFindsNothing(): void
    {
        $response = $this->get('/api/parcels', ['unit' => '123456', 'number' => '1']);

        self::assertSame(200, $response->status);
        self::assertSame(['parcels' => []], $this->decode($response));
    }

    public function testSearchRefusesMissingOrMalformedParameters(): void
    {
        $badQueries = [
            'nothing at all' => [],
            'no number' => ['unit' => '659541'],
            'no unit' => ['number' => '12'],
            'unit is not a number' => ['unit' => 'Jicin', 'number' => '12'],
            'empty number' => ['unit' => '659541', 'number' => '  '],
            'number too long' => ['unit' => '659541', 'number' => str_repeat('1', 33)],
            'number is a list' => ['unit' => '659541', 'number' => ['12']],
        ];

        foreach ($badQueries as $case => $query) {
            $response = $this->get('/api/parcels', $query);

            self::assertSame(400, $response->status, $case);
            self::assertArrayHasKey('error', $this->decode($response), $case);
        }
    }

    public function testSummaryWithoutAFilterCountsEverything(): void
    {
        $this->importParcelsForTheSummary();

        $response = $this->get('/api/parcels/summary');

        self::assertSame(200, $response->status);
        self::assertSame(['parcelCount' => 6, 'areaM2' => 36500], $this->decode($response));
    }

    public function testSummaryCountsParcelsOfAtLeastTheMinimumArea(): void
    {
        $this->importParcelsForTheSummary();

        self::assertSame(
            ['parcelCount' => 4, 'areaM2' => 36000],
            $this->decode($this->get('/api/parcels/summary', ['minArea' => '1000'])),
        );
        self::assertSame(
            ['parcelCount' => 3, 'areaM2' => 35000],
            $this->decode($this->get('/api/parcels/summary', ['minArea' => '1001'])),
        );
    }

    public function testSummaryCountsOnlyTheChosenLandTypes(): void
    {
        $this->importParcelsForTheSummary();

        self::assertSame(
            ['parcelCount' => 2, 'areaM2' => 25000],
            $this->decode($this->get('/api/parcels/summary', ['landTypes' => 'ArableGround'])),
        );
        self::assertSame(
            ['parcelCount' => 4, 'areaM2' => 11500],
            $this->decode($this->get('/api/parcels/summary', ['landTypes' => 'Garden,Forest'])),
        );
        // A land type that exists but has no parcel here adds nothing.
        self::assertSame(
            ['parcelCount' => 0, 'areaM2' => 0],
            $this->decode($this->get('/api/parcels/summary', ['landTypes' => 'Vineyard'])),
        );
    }

    public function testSummaryCombinesBothConditions(): void
    {
        $this->importParcelsForTheSummary();

        self::assertSame(
            ['parcelCount' => 2, 'areaM2' => 11000],
            $this->decode($this->get('/api/parcels/summary', ['minArea' => '1000', 'landTypes' => 'Garden,Forest'])),
        );
    }

    public function testSummaryWithNoLandTypeChosenMatchesNothing(): void
    {
        $this->importParcelsForTheSummary();

        self::assertSame(
            ['parcelCount' => 0, 'areaM2' => 0],
            $this->decode($this->get('/api/parcels/summary', ['landTypes' => ''])),
        );
    }

    public function testSummaryBeforeTheFirstImportIsZero(): void
    {
        self::assertSame(
            ['parcelCount' => 0, 'areaM2' => 0],
            $this->decode($this->get('/api/parcels/summary', ['minArea' => '500'])),
        );
    }

    public function testSummaryRefusesMalformedParameters(): void
    {
        $this->importParcelsForTheSummary();

        $malformed = [
            'minArea is not a number' => ['minArea' => 'velke'],
            'minArea is negative' => ['minArea' => '-5'],
            'minArea is a fraction' => ['minArea' => '1.5'],
            'minArea is empty' => ['minArea' => ''],
            'minArea is too long' => ['minArea' => '1234567890'],
            'minArea is a list' => ['minArea' => ['500']],
            'an unknown land type' => ['landTypes' => 'Garden,Desert'],
            'an empty land type in the list' => ['landTypes' => 'Garden,,Forest'],
            'an attempt at SQL' => ['landTypes' => "Garden' OR 1=1 --"],
            'landTypes is a list' => ['landTypes' => ['Garden']],
        ];

        foreach ($malformed as $case => $query) {
            $response = $this->get('/api/parcels/summary', $query);

            self::assertSame(400, $response->status, $case);
            self::assertArrayHasKey('error', $this->decode($response), $case);
        }
    }

    public function testUnitsListsWhatIsImported(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$this->parcel(1), $this->parcel(2)], null);
        $this->repository->replaceUnit(new CadastralUnit(self::HOLIN, 'Holín'), [], null);
        $this->statistics->refreshAll();

        $response = $this->get('/api/units');

        self::assertSame(200, $response->status);
        self::assertSame(
            [
                'units' => [
                    [
                        'code' => self::HOLIN,
                        'name' => 'Holín',
                        'parcelCount' => 0,
                        'extent' => null,
                        'labelPoint' => null,
                        'statistics' => null,
                    ],
                    [
                        'code' => self::JICIN,
                        'name' => 'Jičín',
                        'parcelCount' => 2,
                        'extent' => [15.25, 50.5, 15.5, 50.75],
                        // No outline was imported, so the name goes to the middle of the parcels.
                        'labelPoint' => [15.375, 50.625],
                        'statistics' => [
                            'areaM2' => 200,
                            'arableAreaM2' => 0,
                            // JSON has one kind of number: a share of exactly zero arrives as 0.
                            'arableShare' => 0,
                            'arableParcelCount' => 0,
                            'arableMedianM2' => null,
                            'landTypeAreasM2' => ['Garden' => 200],
                        ],
                    ],
                ],
            ],
            $this->decode($response),
        );
    }

    public function testAUnitWithAnOutlineIsLabelledInsideIt(): void
    {
        $outline = new CadastralUnitOutline(self::JICIN, 'Jičín', [
            [[[15.0, 50.0], [15.5, 50.0], [15.5, 50.25], [15.0, 50.25], [15.0, 50.0]]],
        ]);
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$outline, $this->parcel(1)], null);
        $this->statistics->refreshAll();

        $units = $this->decode($this->get('/api/units'))['units'];

        self::assertSame([15.25, 50.125], $units[0]['labelPoint']);
    }

    public function testUnitsCarryTheFiguresOfTheDistrictOverview(): void
    {
        $this->importParcelsForTheSummary();
        $this->statistics->refreshAll();

        [$holin, $jicin] = $this->decode($this->get('/api/units'))['units'];

        // Jicin: gardens of 100, 400 and 1,000 m2 and one field of 20,000 m2.
        self::assertSame(
            [
                'areaM2' => 21500,
                'arableAreaM2' => 20000,
                'arableShare' => 0.9302,
                'arableParcelCount' => 1,
                'arableMedianM2' => 20000,
                'landTypeAreasM2' => ['ArableGround' => 20000, 'Garden' => 1500],
            ],
            $jicin['statistics'],
        );
        // Holin: a field of 5,000 m2 and a forest of 10,000 m2.
        self::assertSame(0.3333, $holin['statistics']['arableShare']);
        self::assertSame(5000, $holin['statistics']['arableMedianM2']);
    }

    public function testAUnitWhoseStatisticsWereNeverComputedHasNoneButKeepsItsName(): void
    {
        // The state of a database imported before the statistics existed, until stats:build is run.
        $outline = new CadastralUnitOutline(self::JICIN, 'Jičín', [
            [[[15.0, 50.0], [15.5, 50.0], [15.5, 50.25], [15.0, 50.25], [15.0, 50.0]]],
        ]);
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$outline, $this->parcel(1)], null);

        $units = $this->decode($this->get('/api/units'))['units'];

        self::assertNull($units[0]['statistics']);
        self::assertSame(1, $units[0]['parcelCount']);
        // The point inside the outline is not known yet; the middle of the parcels stands in for it.
        self::assertSame([15.375, 50.625], $units[0]['labelPoint']);
    }

    public function testUnitsIsAnEmptyListBeforeTheFirstImport(): void
    {
        self::assertSame(['units' => []], $this->decode($this->get('/api/units')));
    }

    public function testMetaDescribesTheImportedData(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$this->parcel(1), $this->parcel(2)], null);
        $this->repository->replaceUnit(new CadastralUnit(self::HOLIN, 'Holín'), [$this->parcel(10, unit: self::HOLIN)], null);

        $response = $this->get('/api/meta');
        $meta = $this->decode($response);

        self::assertSame(200, $response->status);
        self::assertSame(2, $meta['unitCount']);
        self::assertSame(3, $meta['parcelCount']);
        self::assertSame([15.25, 50.5, 15.5, 50.75], $meta['extent']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $meta['importedAt']);
        // The version is the import time reduced to its digits.
        self::assertSame(preg_replace('/\D/', '', $meta['importedAt']), $meta['dataVersion']);
        self::assertMatchesRegularExpression('/^\d{14}$/', $meta['dataVersion']);
    }

    public function testMetaCarriesTheLandTypeLegend(): void
    {
        $meta = $this->decode($this->get('/api/meta'));

        self::assertCount(10, $meta['landTypes']);
        self::assertSame(
            ['code' => 'ArableGround', 'label' => 'Orná půda', 'color' => '#d9b36c'],
            $meta['landTypes'][0],
        );
    }

    public function testMetaBeforeTheFirstImportSaysThereIsNoData(): void
    {
        $meta = $this->decode($this->get('/api/meta'));

        self::assertSame(0, $meta['unitCount']);
        self::assertSame(0, $meta['parcelCount']);
        self::assertNull($meta['extent']);
        self::assertNull($meta['importedAt']);
        self::assertNull($meta['dataVersion']);
    }

    public function testOnlyGetIsAllowed(): void
    {
        $response = $this->app->handle(new Request('POST', '/api/meta'));

        self::assertSame(405, $response->status);
    }

    /**
     * Six parcels in two units, 36,500 m2 together: gardens of 100, 400 and 1,000 m2,
     * fields of 20,000 and 5,000 m2 and a forest of 10,000 m2.
     */
    private function importParcelsForTheSummary(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [
            $this->parcel(1, area: 100, landType: 'Garden'),
            $this->parcel(2, area: 400, landType: 'Garden'),
            $this->parcel(3, area: 1000, landType: 'Garden'),
            $this->parcel(4, area: 20000, landType: 'ArableGround'),
        ], null);
        $this->repository->replaceUnit(new CadastralUnit(self::HOLIN, 'Holín'), [
            $this->parcel(5, self::HOLIN, area: 5000, landType: 'ArableGround'),
            $this->parcel(6, self::HOLIN, area: 10000, landType: 'Forest'),
        ], null);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', $path, $query));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{float, float}>|null $ring
     */
    private function parcel(
        int $id,
        int $unit = self::JICIN,
        ?string $label = null,
        ?array $ring = null,
        ?int $area = 100,
        string $landType = 'Garden',
    ): Parcel
    {
        return new Parcel(
            id: $id,
            cadastralUnitCode: $unit,
            municipalityCode: 572659,
            municipalityName: 'Jičín',
            label: $label ?? (string) $id,
            areaM2: $area,
            landType: $landType,
            landUse: null,
            buildingId: null,
            changedAt: null,
            referencePoint: null,
            rings: [$ring ?? [[15.25, 50.5], [15.5, 50.5], [15.5, 50.75], [15.25, 50.5]]],
        );
    }
}
