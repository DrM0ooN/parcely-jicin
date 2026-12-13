<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Environment;

use ParcelMap\Environment\PhpIniEditor;
use PHPUnit\Framework\TestCase;

final class PhpIniEditorTest extends TestCase
{
    /** A cut-down php.ini-development as shipped with PHP for Windows (CRLF line endings). */
    private const STOCK_INI = "[PHP]\r\n"
        . "; On windows:\r\n"
        . ";extension_dir = \"ext\"\r\n"
        . ";extension=curl\r\n"
        . ";extension=openssl\r\n"
        . ";extension=pdo_sqlite\r\n"
        . ";extension=zip\r\n";

    public function testUncommentsRequestedExtensionsAndLeavesOthersAlone(): void
    {
        $edit = (new PhpIniEditor())->enable(self::STOCK_INI, ['pdo_sqlite', 'zip']);

        self::assertStringContainsString("\r\nextension=pdo_sqlite\r\n", $edit->contents);
        self::assertStringContainsString("\r\nextension=zip\r\n", $edit->contents);
        self::assertStringContainsString("\r\n;extension=curl\r\n", $edit->contents);
        self::assertStringContainsString("\r\n;extension=openssl\r\n", $edit->contents);
        self::assertSame(['extension=pdo_sqlite', 'extension=zip'], $edit->changes);
    }

    public function testSetsAbsoluteExtensionDirWhenNoneIsActive(): void
    {
        $edit = (new PhpIniEditor())->enable(self::STOCK_INI, [], 'C:\\php\\ext\\');

        self::assertStringContainsString("\r\nextension_dir = \"C:\\php\\ext\"\r\n", $edit->contents);
        self::assertStringNotContainsString(';extension_dir', $edit->contents);
    }

    public function testKeepsAnExistingExtensionDir(): void
    {
        $ini = "extension_dir = \"D:\\tools\\php\\ext\"\n;extension=zip\n";

        $edit = (new PhpIniEditor())->enable($ini, ['zip'], 'C:\\php\\ext');

        self::assertStringContainsString('extension_dir = "D:\\tools\\php\\ext"', $edit->contents);
        self::assertSame(['extension=zip'], $edit->changes);
    }

    public function testDoesNothingWhenExtensionIsAlreadyEnabled(): void
    {
        $ini = "extension=php_zip.dll\nextension=pdo_sqlite\n";

        $edit = (new PhpIniEditor())->enable($ini, ['zip', 'pdo_sqlite']);

        self::assertFalse($edit->hasChanges());
        self::assertSame($ini, $edit->contents);
    }

    public function testAppendsExtensionThatTheFileDoesNotMention(): void
    {
        $edit = (new PhpIniEditor())->enable("[PHP]\nmemory_limit = 512M", ['openssl']);

        self::assertSame("[PHP]\nmemory_limit = 512M\nextension=openssl\n", $edit->contents);
    }

    public function testDoesNotConfuseExtensionsWithASharedPrefix(): void
    {
        // "pdo_sqlite" must not be satisfied by, or uncomment, the "sqlite3" line and vice versa.
        $ini = ";extension=pdo_sqlite\n;extension=sqlite3\n";

        $edit = (new PhpIniEditor())->enable($ini, ['sqlite3']);

        self::assertSame(";extension=pdo_sqlite\nextension=sqlite3\n", $edit->contents);
    }
}
