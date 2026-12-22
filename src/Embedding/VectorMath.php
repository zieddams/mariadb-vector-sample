<?php

declare(strict_types=1);

namespace App\Embedding;

/** The few vector operations matching needs: unit length, dot product, centring. */
final class VectorMath
{
    /**
     * @param list<float> $vector
     *
     * @return list<float>
     */
    public static function normalise(array $vector): array
    {
        $sum = 0.0;
        foreach ($vector as $x) {
            $sum += $x * $x;
        }
        if ($sum <= 0.0) {
            return $vector;
        }
        $norm = sqrt($sum);

        return array_map(static fn (float $x): float => $x / $norm, $vector);
    }

    /**
     * The cosine of two unit vectors.
     *
     * @param list<float> $a
     * @param list<float> $b
     */
    public static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $x) {
            $sum += $x * $b[$i];
        }

        return $sum;
    }

    /**
     * Subtracts the average notice vector, then normalises: what all notices share ("Acquisition
     * de…") no longer counts in the comparison.
     *
     * @param list<float> $vector
     * @param list<float> $mean
     *
     * @return list<float>
     */
    public static function centre(array $vector, array $mean): array
    {
        $out = [];
        foreach ($vector as $i => $x) {
            $out[] = $x - $mean[$i];
        }

        return self::normalise($out);
    }
}
