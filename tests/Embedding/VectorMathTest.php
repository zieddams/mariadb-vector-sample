<?php

declare(strict_types=1);

namespace App\Tests\Embedding;

use App\Embedding\MeanAccumulator;
use App\Embedding\VectorMath;
use PHPUnit\Framework\TestCase;

final class VectorMathTest extends TestCase
{
    public function testNormaliseGivesAUnitVectorAndLeavesZeroAlone(): void
    {
        self::assertEqualsWithDelta([0.6, 0.8], VectorMath::normalise([3.0, 4.0]), 1e-12);
        self::assertSame([0.0, 0.0], VectorMath::normalise([0.0, 0.0]));
    }

    public function testCentringRemovesTheSharedPartThatMakesAllNoticesLookAlike(): void
    {
        // Two notices that share a large common direction ("Acquisition de…") and differ a little.
        $a = VectorMath::normalise([1.0, 0.3, 0.0]);
        $b = VectorMath::normalise([1.0, 0.0, 0.3]);
        $mean = (new MeanAccumulator(3))->add($a)->add($b)->mean();

        self::assertGreaterThan(0.9, VectorMath::dot($a, $b), 'Raw: almost the same.');
        self::assertLessThan(-0.9, VectorMath::dot(VectorMath::centre($a, $mean), VectorMath::centre($b, $mean)), 'Centred: what is left differs.');
        self::assertEqualsWithDelta(1.0, VectorMath::dot(VectorMath::centre($a, $mean), VectorMath::centre($a, $mean)), 1e-12, 'Centred vectors are unit vectors.');
    }

    public function testTheMeanOfNothingIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        (new MeanAccumulator(3))->mean();
    }
}
