<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Api;

use ParcelMap\Api\CodeList;
use ParcelMap\Config;
use ParcelMap\Tests\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CodeListTest extends TestCase
{
    use TemporaryDirectory;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testTranslatesACodeToItsCzechLabel(): void
    {
        $landTypes = new CodeList((new Config())->resourcesDir() . '/land-types.csv');

        self::assertSame('Orná půda', $landTypes->label('ArableGround'));
        self::assertSame('Zastavěná plocha a nádvoří', $landTypes->label('BuiltUpArea'));
    }

    public function testReadsLabelsThatContainAComma(): void
    {
        $landUses = new CodeList((new Config())->resourcesDir() . '/land-uses.csv');

        self::assertSame('Hřbitov, urnový háj', $landUses->label('Cemetery'));
    }

    public function testAnUnknownCodeIsItsOwnLabel(): void
    {
        $landTypes = new CodeList((new Config())->resourcesDir() . '/land-types.csv');

        self::assertSame('SomethingNew', $landTypes->label('SomethingNew'));
    }

    public function testKnowsWhichCodesItHas(): void
    {
        $landTypes = new CodeList((new Config())->resourcesDir() . '/land-types.csv');

        self::assertTrue($landTypes->has('ArableGround'));
        self::assertFalse($landTypes->has('Desert'));
        self::assertFalse($landTypes->has(''));
    }

    public function testEveryLandTypeHasAColourForTheLegend(): void
    {
        $rows = (new CodeList((new Config())->resourcesDir() . '/land-types.csv'))->rows();

        self::assertCount(10, $rows);
        self::assertSame('ArableGround', $rows[0]['code']);

        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $row['color'], $row['code']);
        }
    }

    public function testRefusesAFileWithoutTheExpectedHeader(): void
    {
        $path = $this->directory . '/list.csv';
        file_put_contents($path, "ArableGround,Orná půda\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must start with a header');

        (new CodeList($path))->label('ArableGround');
    }

    public function testRefusesALineWithTheWrongNumberOfColumns(): void
    {
        $path = $this->directory . '/list.csv';
        file_put_contents($path, "code,label_cs\nArableGround,Orná půda,extra\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expected 2 columns');

        (new CodeList($path))->rows();
    }

    public function testAMissingFileIsReportedWithItsPath(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no-such-file.csv');

        (new CodeList(__DIR__ . '/no-such-file.csv'))->rows();
    }
}
