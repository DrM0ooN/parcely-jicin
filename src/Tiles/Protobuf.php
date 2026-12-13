<?php

declare(strict_types=1);

namespace ParcelMap\Tiles;

use InvalidArgumentException;

/**
 * The small part of the Protocol Buffers wire format that a vector tile uses.
 *
 * A protobuf message is a row of fields. Each field starts with a key that
 * holds its number and how its value is stored ("wire type"). A vector tile
 * needs only two wire types: a single integer (varint) and a block of bytes
 * with its length in front. A block of bytes is how strings, nested messages
 * and "packed" lists of integers are all stored.
 *
 * The functions are pure (same input, same output, nothing remembered), which
 * is why they are static.
 */
final class Protobuf
{
    private const WIRE_TYPE_VARINT = 0;
    private const WIRE_TYPE_BYTES = 2;

    /**
     * An integer in as few bytes as it needs: seven bits per byte, lowest
     * bits first, and the top bit of a byte says "another byte follows".
     * 300 becomes the two bytes AC 02.
     */
    public static function varint(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('Only non-negative integers can be written as a varint here.');
        }

        $bytes = '';

        while ($value > 0x7F) {
            $bytes .= chr(($value & 0x7F) | 0x80);
            $value >>= 7;
        }

        return $bytes . chr($value);
    }

    /** A field that holds one integer. */
    public static function varintField(int $fieldNumber, int $value): string
    {
        return self::key($fieldNumber, self::WIRE_TYPE_VARINT) . self::varint($value);
    }

    /** A field that holds a string or an already encoded nested message. */
    public static function bytesField(int $fieldNumber, string $bytes): string
    {
        return self::key($fieldNumber, self::WIRE_TYPE_BYTES) . self::varint(strlen($bytes)) . $bytes;
    }

    /**
     * A field that holds a list of integers stored back to back ("packed").
     *
     * @param list<int> $values
     */
    public static function packedField(int $fieldNumber, array $values): string
    {
        $bytes = '';

        foreach ($values as $value) {
            // Most numbers in a tile are small; skipping the function call for them is measurable.
            $bytes .= $value >= 0 && $value <= 0x7F ? chr($value) : self::varint($value);
        }

        return self::bytesField($fieldNumber, $bytes);
    }

    private static function key(int $fieldNumber, int $wireType): string
    {
        return self::varint(($fieldNumber << 3) | $wireType);
    }
}
