<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use RuntimeException;

/**
 * Reads a vector tile back, for the tests only.
 *
 * It follows the same specification as the encoder but shares no code with
 * it: whatever the application writes has to make sense to this reader.
 */
final class TileDecoder
{
    /**
     * @return array<string, array{version: int, extent: int, features: list<array{id: int, type: int,
     *               properties: array<string, mixed>, rings: list<list<array{int, int}>>}>}> layers by name
     */
    public static function decode(string $tile): array
    {
        $layers = [];

        foreach (self::fields($tile) as [$number, $value]) {
            if ($number === 3) {
                $layer = self::decodeLayer($value);
                $layers[$layer['name']] = $layer;
            }
        }

        return $layers;
    }

    /**
     * Replays drawing commands with a pen and returns the rings it drew.
     *
     * @param list<int> $commands
     *
     * @return list<list<array{int, int}>>
     */
    public static function decodeGeometry(array $commands): array
    {
        $rings = [];
        $ring = [];
        $x = 0;
        $y = 0;
        $i = 0;

        while ($i < count($commands)) {
            $id = $commands[$i] & 0x7;
            $count = $commands[$i] >> 3;
            $i++;

            if ($id === 7) {
                $rings[] = $ring;
                $ring = [];

                continue;
            }

            if ($id !== 1 && $id !== 2) {
                throw new RuntimeException('Unknown geometry command ' . $id);
            }

            for ($n = 0; $n < $count; $n++) {
                $x += self::unzigzag($commands[$i++]);
                $y += self::unzigzag($commands[$i++]);
                $ring[] = [$x, $y];
            }
        }

        if ($ring !== []) {
            throw new RuntimeException('The geometry ends inside a ring that was never closed.');
        }

        return $rings;
    }

    /**
     * @return array{name: string, version: int, extent: int, features: list<array<string, mixed>>}
     */
    private static function decodeLayer(string $bytes): array
    {
        $layer = ['name' => '', 'version' => 1, 'extent' => 4096, 'features' => []];
        $keys = [];
        $values = [];
        $rawFeatures = [];

        foreach (self::fields($bytes) as [$number, $value]) {
            match ($number) {
                1 => $layer['name'] = $value,
                2 => $rawFeatures[] = $value,
                3 => $keys[] = $value,
                4 => $values[] = self::decodeValue($value),
                5 => $layer['extent'] = $value,
                15 => $layer['version'] = $value,
                default => throw new RuntimeException('Unknown layer field ' . $number),
            };
        }

        foreach ($rawFeatures as $rawFeature) {
            $feature = ['id' => 0, 'type' => 0, 'properties' => [], 'rings' => []];

            foreach (self::fields($rawFeature) as [$number, $value]) {
                if ($number === 1) {
                    $feature['id'] = $value;
                } elseif ($number === 2) {
                    $tags = self::packed($value);

                    for ($t = 0; $t < count($tags); $t += 2) {
                        $feature['properties'][$keys[$tags[$t]]] = $values[$tags[$t + 1]];
                    }
                } elseif ($number === 3) {
                    $feature['type'] = $value;
                } elseif ($number === 4) {
                    $feature['rings'] = self::decodeGeometry(self::packed($value));
                } else {
                    throw new RuntimeException('Unknown feature field ' . $number);
                }
            }

            $layer['features'][] = $feature;
        }

        return $layer;
    }

    private static function decodeValue(string $bytes): mixed
    {
        foreach (self::fields($bytes) as [$number, $value]) {
            return match ($number) {
                1 => $value,            // string
                4, 5 => $value,         // int64, uint64
                7 => $value !== 0,      // bool
                default => throw new RuntimeException('Value type ' . $number . ' is not used by this application.'),
            };
        }

        throw new RuntimeException('Empty value.');
    }

    /**
     * Splits a message into its fields.
     *
     * @return list<array{int, int|string}> [field number, value]; a varint as int, a block of bytes as string
     */
    private static function fields(string $bytes): array
    {
        $fields = [];
        $offset = 0;
        $length = strlen($bytes);

        while ($offset < $length) {
            $key = self::varint($bytes, $offset);
            $wireType = $key & 0x7;

            if ($wireType === 0) {
                $fields[] = [$key >> 3, self::varint($bytes, $offset)];
            } elseif ($wireType === 2) {
                $size = self::varint($bytes, $offset);

                if ($offset + $size > $length) {
                    throw new RuntimeException('A field claims more bytes than the message has.');
                }

                $fields[] = [$key >> 3, substr($bytes, $offset, $size)];
                $offset += $size;
            } else {
                throw new RuntimeException('Wire type ' . $wireType . ' is not used by vector tiles written here.');
            }
        }

        return $fields;
    }

    /**
     * @return list<int>
     */
    private static function packed(string $bytes): array
    {
        $numbers = [];
        $offset = 0;

        while ($offset < strlen($bytes)) {
            $numbers[] = self::varint($bytes, $offset);
        }

        return $numbers;
    }

    private static function varint(string $bytes, int &$offset): int
    {
        $value = 0;
        $shift = 0;

        do {
            if ($offset >= strlen($bytes)) {
                throw new RuntimeException('A varint runs past the end of the message.');
            }

            $byte = ord($bytes[$offset++]);
            $value |= ($byte & 0x7F) << $shift;
            $shift += 7;
        } while ($byte & 0x80);

        return $value;
    }

    private static function unzigzag(int $value): int
    {
        return ($value >> 1) ^ -($value & 1);
    }
}
