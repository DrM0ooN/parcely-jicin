<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use InvalidArgumentException;
use ParcelMap\Http\Request;
use ParcelMap\Http\Response;
use ParcelMap\Storage\ParcelRepository;

/**
 * GET /tiles/{z}/{x}/{y}.mvt?v=<data version> - a map tile, from the cache or built on the spot.
 *
 * Tiles are normally built ahead of time by `bin/console tiles:build`, and
 * the front controller serves those without ever getting here (see
 * CachedTileEndpoint). This is the way for everything else: a tile nobody
 * built yet, or a request that does not name the current data version.
 */
final class TileEndpoint
{
    public function __construct(
        private readonly ParcelRepository $parcels,
        private readonly TileBuilder $builder,
        private readonly TileCache $cache,
        private readonly ZoomPolicy $policy,
    ) {
    }

    /**
     * @param array<string, string> $params z, x and y from the URL
     */
    public function tile(Request $request, array $params): Response
    {
        $tile = $this->tileFromUrl($params);

        if ($tile === null) {
            return Response::error(404, sprintf(
                'No such tile. Tiles exist for zooms %d to %d.',
                $this->policy->minZoom,
                $this->policy->maxZoom,
            ));
        }

        $version = $this->parcels->dataVersion();

        if ($version === null) {
            // Nothing is imported yet. Not remembered anywhere: the next request may come after an import.
            return Response::vectorTile('', cacheForever: false);
        }

        $compressedTile = $this->cache->read($version, $tile->zoom, $tile->x, $tile->y)
            ?? $this->cache->write($version, $tile->zoom, $tile->x, $tile->y, $this->builder->build($tile));

        // The tile always shows the current data. A browser may keep it for good only under a URL
        // that says so; a URL with an old version, or with none, must be asked for again next time.
        return Response::vectorTile($compressedTile, cacheForever: $request->query('v') === $version);
    }

    /**
     * @param array<string, string> $params
     */
    private function tileFromUrl(array $params): ?Tile
    {
        foreach (['z', 'x', 'y'] as $name) {
            // Nine digits are more than any position on a zoom this app serves, and always fit an integer.
            if (!isset($params[$name]) || !ctype_digit($params[$name]) || strlen($params[$name]) > 9) {
                return null;
            }
        }

        if (!$this->policy->covers((int) $params['z'])) {
            return null;
        }

        try {
            return new Tile((int) $params['z'], (int) $params['x'], (int) $params['y']);
        } catch (InvalidArgumentException) {
            return null; // column or row beyond the edge of the world at this zoom
        }
    }
}
