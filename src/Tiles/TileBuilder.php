<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use ParcelMap\Storage\ParcelRepository;

/**
 * Builds one vector tile from the database.
 *
 * The steps for every parcel that may touch the tile:
 *
 *   1. project   longitude/latitude -> positions inside the tile
 *   2. clip      cut away what lies outside the tile (plus a small margin)
 *   3. round     to whole tile units, the only precision a tile stores
 *   4. simplify  drop points that make no visible difference at this zoom
 *   5. encode    as drawing commands; rings left without area are dropped
 *
 * The tile has two layers: "parcels" (id = parcel id, with land type and
 * area for styling and filtering) and "units" (outlines of cadastral units
 * with code and name).
 */
final class TileBuilder
{
    /**
     * Tiles are clipped to a rectangle this much larger than the tile, in
     * tile units (64 of 4096 is 8 screen pixels). Clipping joins a cut
     * polygon along the edge of the rectangle; with the margin those joins
     * lie outside the visible tile, so they never show up as false boundaries.
     */
    public const BUFFER = 64;

    /** Field number of a layer inside a tile, from the vector tile specification. */
    private const TILE_LAYERS = 3;

    // Stateless helpers of the pipeline; they have no settings, so nothing would be gained by passing them in.
    private readonly RingClipper $clipper;
    private readonly RingSimplifier $simplifier;
    private readonly GeometryEncoder $encoder;

    public function __construct(
        private readonly ParcelRepository $parcels,
        private readonly ZoomPolicy $policy,
    ) {
        $this->clipper = new RingClipper(
            -self::BUFFER,
            -self::BUFFER,
            Tile::EXTENT + self::BUFFER,
            Tile::EXTENT + self::BUFFER,
        );
        $this->simplifier = new RingSimplifier();
        $this->encoder = new GeometryEncoder();
    }

    /**
     * @return string the tile as bytes (not compressed); an empty string when there is nothing to draw in it
     */
    public function build(Tile $tile): string
    {
        // The same margin as for clipping, so a parcel that only reaches into the margin is found too.
        $box = $tile->bounds(self::BUFFER);
        $tolerance = $this->policy->simplifyToleranceAt($tile->zoom);

        $parcels = new TileLayer('parcels');

        foreach ($this->parcels->parcelsInBox($box, $this->policy->minimumParcelAreaM2($tile->zoom)) as $row) {
            $rings = json_decode($row['geometry'], true, flags: JSON_THROW_ON_ERROR)['coordinates'];
            $geometry = $this->encoder->polygons([$this->ringsInTile($rings, $tile, $tolerance)]);

            if ($geometry === []) {
                continue; // outside the tile after all, or too small to have any area at this zoom
            }

            $properties = [];

            if ($row['land_type'] !== null) {
                $properties['landType'] = $row['land_type'];
            }

            if ($row['area_m2'] !== null) {
                $properties['area'] = $row['area_m2'];
            }

            $parcels->addPolygon($row['id'], $geometry, $properties);
        }

        $units = new TileLayer('units');

        foreach ($this->parcels->unitOutlinesInBox($box) as $row) {
            $polygons = json_decode($row['outline'], true, flags: JSON_THROW_ON_ERROR)['coordinates'];
            $geometry = $this->encoder->polygons(array_map(
                fn (array $rings): array => $this->ringsInTile($rings, $tile, $tolerance),
                $polygons,
            ));

            if ($geometry !== []) {
                $units->addPolygon($row['code'], $geometry, ['code' => $row['code'], 'name' => $row['name']]);
            }
        }

        $bytes = '';

        foreach ([$parcels, $units] as $layer) {
            if ($layer->featureCount() > 0) {
                $bytes .= Protobuf::bytesField(self::TILE_LAYERS, $layer->toBytes());
            }
        }

        return $bytes;
    }

    /**
     * Steps 1 to 4 for the rings of one polygon.
     *
     * @param list<list<array{float, float}>> $rings GeoJSON rings in [longitude, latitude]: outer boundary first
     *
     * @return list<list<array{int, int}>> the same rings in tile units; a ring outside the tile comes back empty
     */
    private function ringsInTile(array $rings, Tile $tile, float $tolerance): array
    {
        $inTile = [];

        foreach ($rings as $ring) {
            // GeoJSON repeats the first point at the end; from here on a ring closes by itself.
            if (count($ring) > 1 && $ring[0] === $ring[count($ring) - 1]) {
                array_pop($ring);
            }

            $ring = $this->clipper->clip($tile->project($ring));

            foreach ($ring as $i => [$x, $y]) {
                $ring[$i] = [(int) round($x), (int) round($y)];
            }

            $inTile[] = $tolerance > 0 ? $this->simplifier->simplify($ring, $tolerance) : $ring;
        }

        return $inTile;
    }
}
