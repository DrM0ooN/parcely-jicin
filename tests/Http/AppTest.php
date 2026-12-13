<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Http;

use ParcelMap\Config;
use ParcelMap\Http\App;
use ParcelMap\Http\Request;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    public function testHealthReportsThatNoDataIsImportedYet(): void
    {
        // A var directory that does not exist, so there is certainly no database in it.
        $config = new Config(varDir: sys_get_temp_dir() . '/parcelmap-test-' . bin2hex(random_bytes(4)));

        $response = (new App($config))->handle(new Request('GET', '/api/health'));

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);

        $health = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('ok', $health['status']);
        self::assertFalse($health['dataImported']);
    }

    public function testARequestBeforeTheFirstImportDoesNotCreateTheDatabase(): void
    {
        $varDir = sys_get_temp_dir() . '/parcelmap-test-' . bin2hex(random_bytes(4));

        $response = (new App(new Config(varDir: $varDir)))->handle(new Request('GET', '/api/parcels/1'));

        self::assertSame(404, $response->status);
        self::assertDirectoryDoesNotExist($varDir);
    }

    public function testRootServesTheHtmlPage(): void
    {
        $response = (new App(new Config()))->handle(new Request('GET', '/'));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('<title>Parcely', $response->body);
    }
}
