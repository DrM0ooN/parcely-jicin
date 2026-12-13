<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Storage;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class ParcelRepositoryTest extends TestCase
{
    private const JICIN = 659541;
    private const HOLIN = 641243;

    private Database $database;
    private ParcelRepository $repository;

    protected function setUp(): void
    {
        $this->database = new Database(Database::IN_MEMORY);
        $this->repository = new ParcelRepository($this->database);
    }

    public function testStoresAParcelWithAllItsValues(): void
    {
        $parcel = new Parcel(
            id: 99632534010,
            cadastralUnitCode: self::JICIN,
            municipalityCode: 572659,
            municipalityName: 'Jičín',
            label: 'st. 4678',
            areaM2: 5,
            landType: 'BuiltUpArea',
            landUse: null,
            buildingId: 4488897,
            changedAt: '2026-02-06T11:06:38Z',
            referencePoint: [15.3782366, 50.4524355],
            rings: [[[15.0, 50.0], [15.2, 50.0], [15.2, 50.1], [15.0, 50.0]]],
        );

        $stored = $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$parcel], null);

        self::assertSame(1, $stored);
        self::assertSame(
            [
                'id' => 99632534010,
                'cadastral_unit_code' => self::JICIN,
                'municipality_code' => 572659,
                'label' => 'st. 4678',
                'area_m2' => 5,
                'land_type' => 'BuiltUpArea',
                'land_use' => null,
                'building_id' => 4488897,
                'changed_at' => '2026-02-06T11:06:38Z',
                'ref_lon' => 15.3782366,
                'ref_lat' => 50.4524355,
                'geometry' => '{"type":"Polygon","coordinates":[[[15.0,50.0],[15.2,50.0],[15.2,50.1],[15.0,50.0]]]}',
            ],
            $this->row('SELECT * FROM parcel'),
        );
        self::assertSame(['code' => 572659, 'name' => 'Jičín'], $this->row('SELECT * FROM municipality'));
    }

    public function testIndexesTheBoundingBoxOfEachParcel(): void
    {
        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [
            $this->parcel(1, [[15.0, 50.0], [15.2, 50.0], [15.2, 50.1], [15.0, 50.0]]),
            $this->parcel(2, [[16.0, 50.0], [16.2, 50.0], [16.2, 50.1], [16.0, 50.0]]),
        ], null);

        // A window around the first parcel only. The R*Tree rounds outwards, hence "overlaps", not "equals".
        $ids = $this->database->pdo()
            ->query('SELECT id FROM parcel_bbox WHERE max_lon >= 15.1 AND min_lon <= 15.3 AND max_lat >= 50.05 AND min_lat <= 50.2')
            ->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([1], $ids);
    }

    public function testSummarisesTheUnit(): void
    {
        $outline = new CadastralUnitOutline(self::JICIN, 'Jičín', [[[[15.0, 50.0], [16.0, 50.0], [16.0, 51.0], [15.0, 50.0]]]]);

        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [
            $outline,
            $this->parcel(1, [[15.0, 50.0], [15.2, 50.0], [15.2, 50.1], [15.0, 50.0]]),
            $this->parcel(2, [[15.5, 50.3], [15.6, 50.3], [15.6, 50.4], [15.5, 50.3]]),
        ], 'Wed, 02 Dec 2026 10:47:19 GMT');

        $unit = $this->row('SELECT * FROM cadastral_unit');

        self::assertSame('Jičín', $unit['name']);
        self::assertSame(2, $unit['parcel_count']);
        self::assertSame([15.0, 50.0, 15.6, 50.4], [$unit['min_lon'], $unit['min_lat'], $unit['max_lon'], $unit['max_lat']]);
        self::assertSame(
            '{"type":"MultiPolygon","coordinates":[[[[15.0,50.0],[16.0,50.0],[16.0,51.0],[15.0,50.0]]]]}',
            $unit['outline'],
        );
        self::assertSame('Wed, 02 Dec 2026 10:47:19 GMT', $unit['source_last_modified']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $unit['imported_at']);

        self::assertSame(
            ['parcelCount' => 2, 'sourceLastModified' => 'Wed, 02 Dec 2026 10:47:19 GMT'],
            $this->repository->importedUnit(self::JICIN),
        );
    }

    public function testAUnitThatWasNeverImportedIsUnknown(): void
    {
        self::assertNull($this->repository->importedUnit(self::JICIN));
    }

    public function testImportingAgainReplacesTheUnitAndLeavesOtherUnitsAlone(): void
    {
        $jicin = new CadastralUnit(self::JICIN, 'Jičín');
        $holin = new CadastralUnit(self::HOLIN, 'Holín');

        $this->repository->replaceUnit($jicin, [$this->parcel(1), $this->parcel(2)], null);
        $this->repository->replaceUnit($holin, [$this->parcel(10, unit: self::HOLIN)], null);

        // Parcel 1 ceased to exist, parcel 3 is new.
        $this->repository->replaceUnit($jicin, [$this->parcel(2), $this->parcel(3)], null);

        self::assertSame([2, 3, 10], $this->ids('parcel'));
        self::assertSame([2, 3, 10], $this->ids('parcel_bbox'));
        self::assertSame(2, $this->repository->importedUnit(self::JICIN)['parcelCount']);
        self::assertSame(1, $this->repository->importedUnit(self::HOLIN)['parcelCount']);
    }

    public function testAFailureHalfWayKeepsTheOldData(): void
    {
        $jicin = new CadastralUnit(self::JICIN, 'Jičín');
        $this->repository->replaceUnit($jicin, [$this->parcel(1), $this->parcel(2)], 'old');

        $brokenFile = (function () {
            yield $this->parcel(3);

            throw new RuntimeException('file is cut off');
        })();

        try {
            $this->repository->replaceUnit($jicin, $brokenFile, 'new');
            self::fail('The exception must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame('file is cut off', $e->getMessage());
        }

        self::assertSame([1, 2], $this->ids('parcel'));
        self::assertSame([1, 2], $this->ids('parcel_bbox'));
        self::assertSame(['parcelCount' => 2, 'sourceLastModified' => 'old'], $this->repository->importedUnit(self::JICIN));
    }

    public function testRefusesAParcelOfAnotherUnit(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parcel 10 belongs to cadastral unit 641243');

        $this->repository->replaceUnit(new CadastralUnit(self::JICIN, 'Jičín'), [$this->parcel(10, unit: self::HOLIN)], null);
    }

    /**
     * @param list<array{float, float}>|null $ring
     */
    private function parcel(int $id, ?array $ring = null, int $unit = self::JICIN): Parcel
    {
        return new Parcel(
            id: $id,
            cadastralUnitCode: $unit,
            municipalityCode: 572659,
            municipalityName: 'Jičín',
            label: (string) $id,
            areaM2: 100,
            landType: 'Garden',
            landUse: null,
            buildingId: null,
            changedAt: null,
            referencePoint: null,
            rings: [$ring ?? [[15.0, 50.0], [15.1, 50.0], [15.1, 50.1], [15.0, 50.0]]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $sql): array
    {
        $row = $this->database->pdo()->query($sql)->fetch();
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<int>
     */
    private function ids(string $table): array
    {
        return $this->database->pdo()
            ->query(sprintf('SELECT id FROM %s ORDER BY id', $table))
            ->fetchAll(PDO::FETCH_COLUMN);
    }
}
