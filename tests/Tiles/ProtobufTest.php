<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use InvalidArgumentException;
use ParcelMap\Tiles\Protobuf;
use PHPUnit\Framework\TestCase;

final class ProtobufTest extends TestCase
{
    public function testSmallNumbersTakeOneByte(): void
    {
        self::assertSame('00', bin2hex(Protobuf::varint(0)));
        self::assertSame('01', bin2hex(Protobuf::varint(1)));
        self::assertSame('7f', bin2hex(Protobuf::varint(127)));
    }

    public function testLargerNumbersContinueInTheNextByte(): void
    {
        self::assertSame('8001', bin2hex(Protobuf::varint(128)));
        // The example from the Protocol Buffers documentation.
        self::assertSame('ac02', bin2hex(Protobuf::varint(300)));
    }

    public function testAParcelIdFitsAVarint(): void
    {
        // 12 digits need 37 bits, that is six bytes of seven bits each.
        $bytes = Protobuf::varint(104201967010);

        self::assertSame(6, strlen($bytes));
        self::assertSame(104201967010, $this->decodeVarint($bytes));
    }

    public function testTheLargestIntegerSurvives(): void
    {
        self::assertSame(PHP_INT_MAX, $this->decodeVarint(Protobuf::varint(PHP_INT_MAX)));
    }

    public function testNegativeNumbersAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Protobuf::varint(-1);
    }

    public function testAnIntegerFieldIsItsKeyAndItsValue(): void
    {
        // Field 15 (the layer version) with wire type 0: (15 << 3) | 0 = 0x78.
        self::assertSame('7802', bin2hex(Protobuf::varintField(15, 2)));
        // Field 5 (the layer extent): (5 << 3) | 0 = 0x28; 4096 = 80 20.
        self::assertSame('288020', bin2hex(Protobuf::varintField(5, 4096)));
    }

    public function testABytesFieldCarriesItsLength(): void
    {
        // Field 1 with wire type 2: (1 << 3) | 2 = 0x0a; then the length 7; then the text.
        self::assertSame('0a07' . bin2hex('parcels'), bin2hex(Protobuf::bytesField(1, 'parcels')));
    }

    public function testAFieldNumberAbove15NeedsATwoByteKey(): void
    {
        // (16 << 3) | 2 = 130 = 82 01.
        self::assertSame('820100', bin2hex(Protobuf::bytesField(16, '')));
    }

    public function testAPackedFieldStoresTheNumbersBackToBack(): void
    {
        // Field 4 (geometry): (4 << 3) | 2 = 0x22; three bytes follow: 09, then 300 as ac 02.
        self::assertSame('220309ac02', bin2hex(Protobuf::packedField(4, [9, 300])));
    }

    private function decodeVarint(string $bytes): int
    {
        $value = 0;

        foreach (str_split($bytes) as $position => $byte) {
            $value |= (ord($byte) & 0x7F) << (7 * $position);
        }

        return $value;
    }
}
