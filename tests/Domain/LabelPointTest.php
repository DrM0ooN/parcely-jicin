<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Domain;

use ParcelMap\Domain\LabelPoint;
use PHPUnit\Framework\TestCase;

final class LabelPointTest extends TestCase
{
    public function testASquareIsLabelledInItsCentre(): void
    {
        $square = [[[15.0, 50.0], [15.5, 50.0], [15.5, 50.25], [15.0, 50.25], [15.0, 50.0]]];

        self::assertSame([15.25, 50.125], LabelPoint::of([$square]));
    }

    public function testTheDirectionOfTheRingDoesNotMatter(): void
    {
        $clockwise = [[[15.0, 50.0], [15.0, 50.25], [15.5, 50.25], [15.5, 50.0], [15.0, 50.0]]];

        self::assertSame([15.25, 50.125], LabelPoint::of([$clockwise]));
    }

    public function testItIsTheCentreOfGravityNotTheCentreOfTheBoundingBox(): void
    {
        // An L made of three unit squares: its centre of gravity is at (5/6, 5/6),
        // the centre of its bounding box would be (1, 1).
        $shape = [[[0.0, 0.0], [2.0, 0.0], [2.0, 1.0], [1.0, 1.0], [1.0, 2.0], [0.0, 2.0], [0.0, 0.0]]];

        self::assertSame([0.8333333, 0.8333333], LabelPoint::of([$shape]));
    }

    public function testOfSeveralPiecesTheLargestOneGetsTheLabel(): void
    {
        $small = [[[10.0, 10.0], [11.0, 10.0], [11.0, 11.0], [10.0, 11.0], [10.0, 10.0]]];
        $large = [[[0.0, 0.0], [4.0, 0.0], [4.0, 4.0], [0.0, 4.0], [0.0, 0.0]]];

        self::assertSame([2.0, 2.0], LabelPoint::of([$small, $large]));
    }

    public function testAHoleIsIgnored(): void
    {
        $outer = [[0.0, 0.0], [4.0, 0.0], [4.0, 4.0], [0.0, 4.0], [0.0, 0.0]];
        $hole = [[0.5, 0.5], [0.5, 1.0], [1.0, 1.0], [1.0, 0.5], [0.5, 0.5]];

        self::assertSame([2.0, 2.0], LabelPoint::of([[$outer, $hole]]));
    }

    public function testThereIsNoPointWithoutAnArea(): void
    {
        self::assertNull(LabelPoint::of([]));
        self::assertNull(LabelPoint::of([[[]]]));
        self::assertNull(LabelPoint::of([[[[15.0, 50.0], [15.5, 50.25], [15.0, 50.0]]]]), 'a line there and back');
    }
}
