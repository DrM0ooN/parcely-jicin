<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use InvalidArgumentException;
use ParcelMap\Tiles\Protobuf;
use ParcelMap\Tiles\TileLayer;
use PHPUnit\Framework\TestCase;

final class TileLayerTest extends TestCase
{
    /** The ring (3,6) (8,12) (20,34) from the specification, as drawing commands. */
    private const TRIANGLE = [9, 6, 12, 18, 10, 12, 24, 44, 15];

    public function testALayerCanBeReadBack(): void
    {
        $layer = new TileLayer('parcels');
        $layer->addPolygon(99632534010, self::TRIANGLE, ['landType' => 'BuiltUpArea', 'area' => 5]);
        $layer->addPolygon(61816674010, self::TRIANGLE, ['landType' => 'Garden', 'area' => 132]);

        $decoded = $this->decode($layer);

        self::assertSame('parcels', $decoded['name']);
        self::assertSame(2, $decoded['version']);
        self::assertSame(4096, $decoded['extent']);
        self::assertSame(
            [
                [
                    'id' => 99632534010,
                    'type' => 3,
                    'properties' => ['landType' => 'BuiltUpArea', 'area' => 5],
                    'rings' => [[[3, 6], [8, 12], [20, 34]]],
                ],
                [
                    'id' => 61816674010,
                    'type' => 3,
                    'properties' => ['landType' => 'Garden', 'area' => 132],
                    'rings' => [[[3, 6], [8, 12], [20, 34]]],
                ],
            ],
            $decoded['features'],
        );
    }

    public function testEqualValuesAreStoredOnce(): void
    {
        $layer = new TileLayer('parcels');

        for ($id = 1; $id <= 100; $id++) {
            $layer->addPolygon($id, self::TRIANGLE, ['landType' => 'Garden', 'area' => 132]);
        }

        $bytes = $layer->toBytes();

        self::assertSame(100, $layer->featureCount());
        self::assertSame(1, substr_count($bytes, 'Garden'));
        self::assertSame(1, substr_count($bytes, 'landType'));
        self::assertCount(100, $this->decode($layer)['features']);
    }

    public function testATextAndANumberThatLookAlikeStayDifferentValues(): void
    {
        $layer = new TileLayer('units');
        $layer->addPolygon(1, self::TRIANGLE, ['code' => 659541, 'name' => '659541']);

        self::assertSame(['code' => 659541, 'name' => '659541'], $this->decode($layer)['features'][0]['properties']);
    }

    public function testAFeatureMayHaveNoProperties(): void
    {
        $layer = new TileLayer('parcels');
        $layer->addPolygon(7, self::TRIANGLE, []);

        self::assertSame([], $this->decode($layer)['features'][0]['properties']);
    }

    public function testCzechNamesSurvive(): void
    {
        $layer = new TileLayer('units');
        $layer->addPolygon(1, self::TRIANGLE, ['name' => 'Čejkovice u Jičína']);

        self::assertSame('Čejkovice u Jičína', $this->decode($layer)['features'][0]['properties']['name']);
    }

    public function testAFeatureWithoutGeometryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TileLayer('parcels'))->addPolygon(1, [], ['landType' => 'Garden']);
    }

    /**
     * @return array{name: string, version: int, extent: int, features: list<array<string, mixed>>}
     */
    private function decode(TileLayer $layer): array
    {
        // A tile is nothing more than its layers, each as field number 3.
        $layers = TileDecoder::decode(Protobuf::bytesField(3, $layer->toBytes()));

        self::assertCount(1, $layers);

        return array_values($layers)[0];
    }
}
