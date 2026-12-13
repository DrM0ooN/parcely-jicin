<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Http;

use ParcelMap\Http\Request;
use ParcelMap\Http\Response;
use ParcelMap\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testDispatchesAStaticRoute(): void
    {
        $router = new Router();
        $router->get('/api/health', static fn (): Response => new Response(200, 'healthy'));

        $response = $router->dispatch(new Request('GET', '/api/health'));

        self::assertSame(200, $response->status);
        self::assertSame('healthy', $response->body);
    }

    public function testPassesPlaceholderValuesToTheHandler(): void
    {
        $router = new Router();
        $router->get(
            '/tiles/{z}/{x}/{y}.mvt',
            static fn (Request $request, array $params): Response => Response::json($params),
        );

        $response = $router->dispatch(new Request('GET', '/tiles/14/8891/5512.mvt'));

        self::assertSame('{"z":"14","x":"8891","y":"5512"}', $response->body);
    }

    public function testADotInThePatternIsLiteral(): void
    {
        $router = new Router();
        $router->get('/tiles/{z}.mvt', static fn (): Response => new Response(200));

        self::assertSame(404, $router->dispatch(new Request('GET', '/tiles/14xmvt'))->status);
    }

    public function testUnknownPathIsNotFound(): void
    {
        $response = (new Router())->dispatch(new Request('GET', '/nope'));

        self::assertSame(404, $response->status);
        self::assertSame('{"error":"Not found"}', $response->body);
    }

    public function testOnlyReadMethodsAreAllowed(): void
    {
        $router = new Router();
        $router->get('/api/health', static fn (): Response => new Response(200));

        self::assertSame(405, $router->dispatch(new Request('POST', '/api/health'))->status);
        self::assertSame(200, $router->dispatch(new Request('HEAD', '/api/health'))->status);
    }
}
