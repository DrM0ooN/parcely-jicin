<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Cli;

use ParcelMap\Cli\Ascii;
use ParcelMap\Config;
use ParcelMap\Import\CadastralUnitCatalog;
use PHPUnit\Framework\TestCase;

final class AsciiTest extends TestCase
{
    public function testRemovesCzechDiacritics(): void
    {
        self::assertSame('Jicin', Ascii::fold('Jičín'));
        self::assertSame('Prilis zlutoucky kun upel dabelske ody', Ascii::fold('Příliš žluťoučký kůň úpěl ďábelské ódy'));
        self::assertSame('CESKY RAJ', Ascii::fold('ČESKÝ RÁJ'));
    }

    public function testLeavesPlainTextAlone(): void
    {
        self::assertSame('st. 4678 (1854/36)', Ascii::fold('st. 4678 (1854/36)'));
    }

    public function testReplacesEverythingElseWithAQuestionMark(): void
    {
        self::assertSame('Gro?e 5 ?', Ascii::fold('Große 5 €'));
        self::assertSame('a?b', Ascii::fold("a\xFFb"), 'bytes that are not valid UTF-8');
    }

    public function testEveryCadastralUnitNameOfTheDistrictBecomesReadableAscii(): void
    {
        $catalog = new CadastralUnitCatalog((new Config())->resourcesDir() . '/cadastral-units.csv');

        foreach ($catalog->all() as $unit) {
            self::assertMatchesRegularExpression('/^[A-Za-z .-]+$/', Ascii::fold($unit->name), $unit->name);
        }
    }
}
