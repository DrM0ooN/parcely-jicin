<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Import;

use ParcelMap\Import\HttpResponseHead;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class HttpResponseHeadTest extends TestCase
{
    public function testReadsStatusAndHeaders(): void
    {
        // Shortened from a real answer of services.cuzk.gov.cz.
        $head = HttpResponseHead::fromLines([
            'HTTP/1.1 200 OK',
            'Content-Type: application/zip',
            'Content-Length: 845652',
            'Last-Modified: Wed, 02 Dec 2026 10:47:19 GMT',
            'ETag: "21a7fa804a82dd1:0"',
        ]);

        self::assertSame(200, $head->status);
        self::assertSame('845652', $head->header('Content-Length'));
        self::assertSame('Wed, 02 Dec 2026 10:47:19 GMT', $head->header('Last-Modified'), 'a value may contain colons');
        self::assertSame('"21a7fa804a82dd1:0"', $head->header('ETag'));
    }

    public function testHeaderNamesAreCaseInsensitive(): void
    {
        $head = HttpResponseHead::fromLines(['HTTP/1.1 200 OK', 'etag: "abc"']);

        self::assertSame('"abc"', $head->header('ETag'));
        self::assertSame('"abc"', $head->header('ETAG'));
    }

    public function testAMissingHeaderIsNull(): void
    {
        $head = HttpResponseHead::fromLines(['HTTP/1.1 304 Not Modified']);

        self::assertSame(304, $head->status);
        self::assertNull($head->header('ETag'));
    }

    public function testAfterARedirectOnlyTheLastResponseCounts(): void
    {
        $head = HttpResponseHead::fromLines([
            'HTTP/1.1 301 Moved Permanently',
            'Location: https://example.org/new',
            'ETag: "of-the-redirect"',
            'HTTP/1.1 200 OK',
            'Content-Length: 10',
        ]);

        self::assertSame(200, $head->status);
        self::assertSame('10', $head->header('Content-Length'));
        self::assertNull($head->header('ETag'));
        self::assertNull($head->header('Location'));
    }

    public function testLinesWithoutAStatusAreRefused(): void
    {
        $this->expectException(UnexpectedValueException::class);

        HttpResponseHead::fromLines(['Content-Length: 10']);
    }
}
