<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use InvalidArgumentException;

/**
 * Collects the features of one named layer of a tile and writes the layer out.
 *
 * A layer stores property names and values only once, in two lists, and a
 * feature refers to them by position. Ten thousand parcels with the land
 * type "Garden" thus store the word "Garden" a single time.
 *
 * Field numbers below are those of the Mapbox Vector Tile specification 2.1.
 */
final class TileLayer
{
    /** Version of the vector tile specification the layer follows. */
    private const SPEC_VERSION = 2;

    private const GEOMETRY_TYPE_POLYGON = 3;

    private const LAYER_NAME = 1;
    private const LAYER_FEATURES = 2;
    private const LAYER_KEYS = 3;
    private const LAYER_VALUES = 4;
    private const LAYER_EXTENT = 5;
    private const LAYER_VERSION = 15;

    private const FEATURE_ID = 1;
    private const FEATURE_TAGS = 2;
    private const FEATURE_TYPE = 3;
    private const FEATURE_GEOMETRY = 4;

    private const VALUE_STRING = 1;
    private const VALUE_UNSIGNED_INTEGER = 5;

    /** The encoded features, one after another. */
    private string $features = '';

    private int $featureCount = 0;

    /** @var array<string, int> property name => its position in the layer's list of keys */
    private array $keys = [];

    /** @var array<string, int> encoded value => its position in the layer's list of values */
    private array $values = [];

    public function __construct(private readonly string $name)
    {
    }

    /**
     * @param int                       $id         kept by the map for a clicked or hovered feature
     * @param list<int>                 $geometry   drawing commands from GeometryEncoder; must not be empty
     * @param array<string, string|int> $properties what the map can style and filter by; integers must not be
     *                                              negative
     */
    public function addPolygon(int $id, array $geometry, array $properties): void
    {
        if ($geometry === []) {
            throw new InvalidArgumentException('A feature without geometry cannot be drawn and must not be added.');
        }

        $tags = [];

        foreach ($properties as $key => $value) {
            $tags[] = $this->keys[$key] ??= count($this->keys);

            $encoded = is_int($value)
                ? Protobuf::varintField(self::VALUE_UNSIGNED_INTEGER, $value)
                : Protobuf::bytesField(self::VALUE_STRING, $value);
            $tags[] = $this->values[$encoded] ??= count($this->values);
        }

        $feature = Protobuf::varintField(self::FEATURE_ID, $id)
            . Protobuf::packedField(self::FEATURE_TAGS, $tags)
            . Protobuf::varintField(self::FEATURE_TYPE, self::GEOMETRY_TYPE_POLYGON)
            . Protobuf::packedField(self::FEATURE_GEOMETRY, $geometry);

        $this->features .= Protobuf::bytesField(self::LAYER_FEATURES, $feature);
        $this->featureCount++;
    }

    public function featureCount(): int
    {
        return $this->featureCount;
    }

    /**
     * The finished layer, ready to be put into a tile.
     */
    public function toBytes(): string
    {
        $bytes = Protobuf::varintField(self::LAYER_VERSION, self::SPEC_VERSION)
            . Protobuf::bytesField(self::LAYER_NAME, $this->name)
            . $this->features;

        // Both lists were filled in the order of their positions, so writing them in that order restores them.
        foreach (array_keys($this->keys) as $key) {
            $bytes .= Protobuf::bytesField(self::LAYER_KEYS, (string) $key);
        }

        foreach (array_keys($this->values) as $encodedValue) {
            $bytes .= Protobuf::bytesField(self::LAYER_VALUES, (string) $encodedValue);
        }

        return $bytes . Protobuf::varintField(self::LAYER_EXTENT, Tile::EXTENT);
    }
}
