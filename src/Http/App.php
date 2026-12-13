<?php

declare(strict_types=1);

namespace ParcelMap\Http;

use ParcelMap\Config;
use Throwable;

/**
 * The web application: wires routes to handlers and turns a Request into a Response.
 */
final class App
{
    private readonly Router $router;

    public function __construct(private readonly Config $config)
    {
        $this->router = new Router();
        $this->registerRoutes();
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->router->dispatch($request);
        } catch (Throwable $e) {
            error_log((string) $e);

            return Response::error(500, 'Internal server error');
        }
    }

    private function registerRoutes(): void
    {
        $this->router->get('/', fn (): Response => new Response(
            200,
            (string) file_get_contents($this->config->publicDir() . '/index.html'),
            ['Content-Type' => 'text/html; charset=utf-8'],
        ));

        $this->router->get('/api/health', fn (): Response => Response::json([
            'status' => 'ok',
            'php' => PHP_VERSION,
            // False until `bin/console import` has been run; the frontend uses it to explain an empty map.
            'dataImported' => is_file($this->config->databasePath()),
        ]));
    }
}
