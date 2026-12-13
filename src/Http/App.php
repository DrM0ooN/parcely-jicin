<?php

declare(strict_types=1);

namespace ParcelMap\Http;

use ParcelMap\Api\CodeList;
use ParcelMap\Api\ParcelApi;
use ParcelMap\Config;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use Throwable;

/**
 * The web application: wires routes to handlers and turns a Request into a Response.
 */
final class App
{
    private readonly Router $router;
    private readonly Database $database;

    /**
     * @param Database|null $database the database to read from; tests pass an in-memory one
     */
    public function __construct(private readonly Config $config, ?Database $database = null)
    {
        // Before the first import there is no database file, and a web request must not create one.
        // An empty throw-away database stands in for it: every endpoint then answers "no data"
        // by itself, with no special case anywhere.
        $this->database = $database ?? new Database(
            is_file($config->databasePath()) ? $config->databasePath() : Database::IN_MEMORY,
        );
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

        // Creating these objects is cheap: neither the database nor the CSV files are opened until used.
        $api = new ParcelApi(
            new ParcelRepository($this->database),
            new CodeList($this->config->resourcesDir() . '/land-types.csv'),
            new CodeList($this->config->resourcesDir() . '/land-uses.csv'),
        );

        $this->router->get('/api/parcels/{id}', $api->parcel(...));
        $this->router->get('/api/parcels', $api->search(...));
        $this->router->get('/api/units', $api->units(...));
        $this->router->get('/api/meta', $api->meta(...));
    }
}
