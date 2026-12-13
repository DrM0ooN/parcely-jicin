<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Storage;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use PHPUnit\Framework\TestCase;

final class UnitStatisticsTest extends TestCase
{
    private const JICIN = 659541;
    private const HOLIN = 641243;

    private Database $database;
    private ParcelRepository $repository;
    private UnitStatistics $statistics;

    protected function setUp(): void
    {
        $this->database = new Database(Database::IN_MEMORY);
        $this->repository = new ParcelRepository($this->database);
        $this->statistics = new UnitStatistics($this->database);
    }

    public function testAddsUpParcelsAndAreaForEachLandTypeOfTheUnit(): void
    {
        $this->import(self::JICIN, [
            $this->parcel(1, 'ArableGround', 20000),
            $this->parcel(2, 'ArableGround', 5000),
            $this->parcel(3, 'Garden', 400),
            $this->parcel(4, null, 70),
            $this->parcel(5, 'Garden', null),
        ]);
        // The parcels of another unit must not leak in.
        $this->import(self::HOLIN, [$this->parcel(10, 'Forest', 90000, self::HOLIN)]);

        $this->statistics->refresh(self::JICIN);

        self::assertSame(
            [
                ['unit_code' => self::JICIN, 'land_type' => '', 'parcel_count' => 1, 'area_m2' => 70],
                ['unit_code' => self::JICIN, 'land_type' => 'ArableGround', 'parcel_count' => 2, 'area_m2' => 25000],
                ['unit_code' => self::JICIN, 'land_type' => 'Garden', 'parcel_count' => 2, 'area_m2' => 400],
            ],
            $this->rows('SELECT * FROM unit_land_type ORDER BY unit_code, land_type'),
        );
    }

    public function testTheMedianOfAnOddNumberOfArableParcelsIsTheMiddleOne(): void
    {
        $this->import(self::JICIN, [
            $this->parcel(1, 'ArableGround', 90000),
            $this->parcel(2, 'ArableGround', 1000),
            $this->parcel(3, 'ArableGround', 3000),
        ]);

        $this->statistics->refresh(self::JICIN);

        self::assertSame(3000, $this->medianOf(self::JICIN));
    }

    public function testTheMedianOfAnEvenNumberIsTheAverageOfTheTwoInTheMiddle(): void
    {
        $this->import(self::JICIN, [
            $this->parcel(1, 'ArableGround', 1000),
            $this->parcel(2, 'ArableGround', 2000),
            $this->parcel(3, 'ArableGround', 3001),
            $this->parcel(4, 'ArableGround', 90000),
        ]);

        $this->statistics->refresh(self::JICIN);

        // (2000 + 3001) / 2 = 2500.5, rounded to whole square metres.
        self::assertSame(2501, $this->medianOf(self::JICIN));
    }

    public function testTheMedianLooksOnlyAtArableParcelsWithAKnownArea(): void
    {
        $this->import(self::JICIN, [
            $this->parcel(1, 'ArableGround', 4000),
            $this->parcel(2, 'ArableGround', null),
            $this->parcel(3, 'Forest', 1),
            $this->parcel(4, 'Forest', 2),
        ]);

        $this->statistics->refresh(self::JICIN);

        self::assertSame(4000, $this->medianOf(self::JICIN));
    }

    public function testAUnitWithoutArableLandHasNoMedian(): void
    {
        $this->import(self::JICIN, [$this->parcel(1, 'Forest', 5000)]);

        $this->statistics->refresh(self::JICIN);

        self::assertNull($this->medianOf(self::JICIN));
    }

    public function testTheNameOfAUnitIsPlacedInsideItsOutline(): void
    {
        $outline = new CadastralUnitOutline(self::JICIN, 'Jičín', [
            [[[15.0, 50.0], [15.5, 50.0], [15.5, 50.25], [15.0, 50.25], [15.0, 50.0]]],
        ]);
        $this->import(self::JICIN, [$outline, $this->parcel(1, 'Garden', 100)]);

        $this->statistics->refresh(self::JICIN);

        self::assertSame(
            ['label_lon' => 15.25, 'label_lat' => 50.125],
            $this->rows('SELECT label_lon, label_lat FROM unit_statistics')[0],
        );
    }

    public function testWithoutAnOutlineTheNameGoesToTheMiddleOfTheParcels(): void
    {
        // The parcel of the helper spans 15.0 to 15.5 and 50.0 to 50.25.
        $this->import(self::JICIN, [$this->parcel(1, 'Garden', 100)]);

        $this->statistics->refresh(self::JICIN);

        self::assertSame(
            ['label_lon' => 15.25, 'label_lat' => 50.125],
            $this->rows('SELECT label_lon, label_lat FROM unit_statistics')[0],
        );
    }

    public function testRefreshingAgainReplacesTheOldFigures(): void
    {
        $this->import(self::JICIN, [$this->parcel(1, 'ArableGround', 1000), $this->parcel(2, 'Garden', 50)]);
        $this->statistics->refresh(self::JICIN);

        // The unit is imported again and has changed: the garden is gone, the field is larger.
        $this->import(self::JICIN, [$this->parcel(1, 'ArableGround', 7000)]);
        $this->statistics->refresh(self::JICIN);

        self::assertSame(
            [['unit_code' => self::JICIN, 'land_type' => 'ArableGround', 'parcel_count' => 1, 'area_m2' => 7000]],
            $this->rows('SELECT * FROM unit_land_type'),
        );
        self::assertSame(7000, $this->medianOf(self::JICIN));
        self::assertCount(1, $this->rows('SELECT unit_code FROM unit_statistics'));
    }

    public function testAUnitThatIsNotImportedIsLeftAlone(): void
    {
        $this->statistics->refresh(self::JICIN);

        self::assertSame([], $this->rows('SELECT * FROM unit_statistics'));
        self::assertSame([], $this->rows('SELECT * FROM unit_land_type'));
    }

    public function testRefreshAllCoversEveryImportedUnit(): void
    {
        $this->import(self::JICIN, [$this->parcel(1, 'ArableGround', 1000)]);
        $this->import(self::HOLIN, [$this->parcel(10, 'ArableGround', 8000, self::HOLIN)]);

        self::assertSame(2, $this->statistics->refreshAll());

        self::assertSame(8000, $this->medianOf(self::HOLIN));
        self::assertSame(1000, $this->medianOf(self::JICIN));
        self::assertFalse($this->database->pdo()->inTransaction());
    }

    public function testRefreshAllOnAnEmptyDatabaseDoesNothing(): void
    {
        self::assertSame(0, $this->statistics->refreshAll());
    }

    /**
     * @param list<Parcel|CadastralUnitOutline> $features
     */
    private function import(int $unit, array $features): void
    {
        $this->repository->replaceUnit(new CadastralUnit($unit, $unit === self::JICIN ? 'Jičín' : 'Holín'), $features, null);
    }

    private function parcel(int $id, ?string $landType, ?int $area, int $unit = self::JICIN): Parcel
    {
        return new Parcel(
            id: $id,
            cadastralUnitCode: $unit,
            municipalityCode: 572659,
            municipalityName: 'Jičín',
            label: (string) $id,
            areaM2: $area,
            landType: $landType,
            landUse: null,
            buildingId: null,
            changedAt: null,
            referencePoint: null,
            rings: [[[15.0, 50.0], [15.5, 50.0], [15.5, 50.25], [15.0, 50.0]]],
        );
    }

    private function medianOf(int $unit): ?int
    {
        $statement = $this->database->pdo()->prepare('SELECT arable_median_m2 FROM unit_statistics WHERE unit_code = ?');
        $statement->execute([$unit]);
        $row = $statement->fetch();
        self::assertIsArray($row, 'The unit has no statistics.');

        return $row['arable_median_m2'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        return $this->database->pdo()->query($sql)->fetchAll();
    }
}
