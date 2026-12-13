<?php

declare(strict_types=1);

namespace ParcelMap\Http;

use ParcelMap\Api\CodeList;
use ParcelMap\Api\ParcelApi;
use ParcelMap\Config;
use ParcelMap\Storage\Database;
use ParcelMap\Storage\ParcelRepository;
use ParcelMap\Tiles\TileBuilder;
use ParcelMap\Tiles\TileCache;
use ParcelMap\Tiles\TileEndpoint;
use ParcelMap\Tiles\ZoomPolicy;
use Throwable;

/**
 * The web application: wires routes to handlers and turns a Request into a Response.
 */
final class App
{
    private readonly Router $router;

    /**
     * @param Database|null $database the database to read from; tests pass an in-memory one
     */
    public function __construct(
        private readonly Config $config,
        private readonly ?Database $database = null,
    ) {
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

        // A route builds the objects it needs only when it is called. Without an opcode cache PHP
        // compiles every class file it loads on every request, so a request should load only its own.
        // The first route that fits wins, so the fixed address has to come before the one with {id}.
        $this->router->get(
            '/api/parcels/summary',
            fn (Request $request): Response => $this->parcelApi()->summary($request),
        );
        $this->router->get(
            '/api/parcels/{id}',
            fn (Request $request, array $params): Response => $this->parcelApi()->parcel($request, $params),
        );
        $this->router->get('/api/parcels', fn (Request $request): Response => $this->parcelApi()->search($request));
        $this->router->get('/api/units', fn (): Response => $this->parcelApi()->units());
        $this->router->get('/api/meta', fn (): Response => $this->parcelApi()->meta());
        $this->router->get(
            '/tiles/{z}/{x}/{y}.mvt',
            fn (Request $request, array $params): Response => $this->tileEndpoint()->tile($request, $params),
        );
    }

    private function parcelApi(): ParcelApi
    {
        return new ParcelApi(
            $this->parcels(),
            new CodeList($this->config->resourcesDir() . '/land-types.csv'),
            new CodeList($this->config->resourcesDir() . '/land-uses.csv'),
            new ZoomPolicy(),
        );
    }

    private function tileEndpoint(): TileEndpoint
    {
        $parcels = $this->parcels();
        $policy = new ZoomPolicy();

        return new TileEndpoint(
            $parcels,
            new TileBuilder($parcels, $policy),
            new TileCache($this->config->tileCacheDir()),
            $policy,
        );
    }

    private function parcels(): ParcelRepository
    {
        // Before the first import there is no database file, and a web request must not create one.
        // An empty throw-away database stands in for it: every endpoint then answers "no data"
        // by itself, with no special case anywhere.
        $database = $this->database ?? new Database(
            is_file($this->config->databasePath()) ? $this->config->databasePath() : Database::IN_MEMORY,
        );

        return new ParcelRepository($database);
    }
}
