<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Import;

use InvalidArgumentException;
use ParcelMap\Config;
use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Import\CadastralUnitCatalog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CadastralUnitCatalogTest extends TestCase
{
    private CadastralUnitCatalog $catalog;

    protected function setUp(): void
    {
        // The real file: it is small, versioned and the thing we want to be sure about.
        $this->catalog = new CadastralUnitCatalog((new Config())->resourcesDir() . '/cadastral-units.csv');
    }

    public function testListsAllUnitsOfTheDistrict(): void
    {
        $units = $this->catalog->all();

        self::assertCount(240, $units);
        self::assertContainsOnlyInstancesOf(CadastralUnit::class, $units);
    }

    public function testFindsAUnitByCodeAndKeepsCzechLetters(): void
    {
        $unit = $this->catalog->get(659541);

        self::assertSame(659541, $unit->code);
        self::assertSame('Jičín', $unit->name);
    }

    public function testUnknownCodeIsRejectedWithAMessageThatNamesIt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('123456');

        $this->catalog->get(123456);
    }

    public function testDefaultSelectionIsJicinAndThreeNeighbours(): void
    {
        $names = array_map(
            static fn (CadastralUnit $unit): string => $unit->name,
            $this->catalog->defaultSelection(),
        );

        self::assertSame(['Jičín', 'Holín', 'Valdice', 'Robousy'], $names);
    }

    public function testMissingFileIsReported(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no-such-file.csv');

        new CadastralUnitCatalog(__DIR__ . '/no-such-file.csv');
    }
}
