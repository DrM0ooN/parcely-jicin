<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Cli;

use InvalidArgumentException;
use ParcelMap\Cli\Output;
use ParcelMap\Cli\StatsBuildCommand;
use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\Parcel;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Storage\UnitStatistics;
use PDO;
use PHPUnit\Framework\TestCase;

final class StatsBuildCommandTest extends TestCase
{
    private Database $database;
    private StatsBuildCommand $command;

    /** @var resource */
    private $console;

    protected function setUp(): void
    {
        $this->database = new Database(Database::IN_MEMORY);
        $this->command = new StatsBuildCommand(new UnitStatistics($this->database));
        $this->console = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        fclose($this->console);
    }

    public function testComputesTheStatisticsOfADatabaseThatHasNone(): void
    {
        // Parcels written the way an import before the statistics existed left them.
        $repository = new ParcelRepository($this->database);
        $repository->replaceUnit(new CadastralUnit(659541, 'Jičín'), [$this->parcel(1, 659541, 3000)], null);
        $repository->replaceUnit(new CadastralUnit(641243, 'Holín'), [$this->parcel(2, 641243, 8000)], null);
        self::assertSame([], $this->medians());

        $exitCode = $this->command->run([], new Output($this->console));

        self::assertSame(0, $exitCode);
        self::assertSame([641243 => 8000, 659541 => 3000], $this->medians());
        self::assertMatchesRegularExpression(
            '/^Statistics computed for 2 cadastral unit\(s\) in \d+\.\d s\.$/',
            trim($this->printed()),
        );
    }

    public function testSaysWhatToDoWhenNothingIsImported(): void
    {
        $exitCode = $this->command->run([], new Output($this->console));

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('php bin/console import', $this->printed());
    }

    public function testRefusesArguments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown argument "--all"');

        $this->command->run(['--all'], new Output($this->console));
    }

    /**
     * @return array<int, int> unit code => median area of its arable parcels
     */
    private function medians(): array
    {
        return $this->database->pdo()
            ->query('SELECT unit_code, arable_median_m2 FROM unit_statistics ORDER BY unit_code')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function printed(): string
    {
        rewind($this->console);

        return (string) stream_get_contents($this->console);
    }

    private function parcel(int $id, int $unit, int $area): Parcel
    {
        return new Parcel(
            id: $id,
            cadastralUnitCode: $unit,
            municipalityCode: 572659,
            municipalityName: 'Jičín',
            label: (string) $id,
            areaM2: $area,
            landType: 'ArableGround',
            landUse: null,
            buildingId: null,
            changedAt: null,
            referencePoint: null,
            rings: [[[15.0, 50.0], [15.5, 50.0], [15.5, 50.25], [15.0, 50.0]]],
        );
    }
}
