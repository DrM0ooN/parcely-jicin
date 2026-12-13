<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use ParcelMap\Http\Request;
use ParcelMap\Http\Response;

/**
 * The short way to a tile that is already on disk.
 *
 * A screen of the map is about twenty tiles and PHP's built-in server
 * answers them one after another, so the time of one tile counts twenty
 * times. A cached tile needs no router, no database and no tile builder;
 * the front controller therefore asks this class first and builds the rest
 * of the application only when it gets no answer.
 *
 * It answers only when the URL names a data version and the tile of exactly
 * that version is in the cache. Everything else - no version, an outdated
 * one, a tile not built yet, a malformed address - is left to TileEndpoint,
 * which knows the current version and can build tiles.
 */
final class CachedTileEndpoint
{
    public function __construct(private readonly TileCache $cache)
    {
    }

    /**
     * @return Response|null null when this is not a request for a cached tile
     */
    public function handle(Request $request): ?Response
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return null;
        }

        // The digit limits keep the numbers within integers and the version a plain folder name.
        if (preg_match('#^/tiles/(\d{1,2})/(\d{1,9})/(\d{1,9})\.mvt$#', $request->path, $match) !== 1) {
            return null;
        }

        $version = $request->query('v', '');

        if (preg_match('/^\d{1,20}$/', $version) !== 1) {
            return null;
        }

        $compressedTile = $this->cache->read($version, (int) $match[1], (int) $match[2], (int) $match[3]);

        // The URL names the version the tile was built from, so the browser may keep it for good.
        return $compressedTile === null ? null : Response::vectorTile($compressedTile, cacheForever: true);
    }
}
