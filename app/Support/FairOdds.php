<?php

namespace App\Support;

/**
 * Display-only helpers: fair odds (1/p) and double-chance probabilities derived from 1X2.
 * No model logic, no rounding: callers pass the original probabilities.
 */
class FairOdds
{
    /** 1/p, or null when the probability is missing, non-finite or outside (0, 1]. */
    public static function fromProbability(?float $p): ?float
    {
        if ($p === null || ! is_finite($p) || $p <= 0.0 || $p > 1.0) {
            return null;
        }

        return 1.0 / $p;
    }

    /**
     * Double chance from 1X2 probabilities: 1X = P1+PX, X2 = PX+P2, 12 = P1+P2.
     * Null when any input is missing or outside [0, 1].
     *
     * @return array{1X: float, X2: float, 12: float}|null
     */
    public static function doubleChance(?float $p1, ?float $px, ?float $p2): ?array
    {
        foreach ([$p1, $px, $p2] as $p) {
            if ($p === null || ! is_finite($p) || $p < 0.0 || $p > 1.0) {
                return null;
            }
        }

        return ['1X' => $p1 + $px, 'X2' => $px + $p2, '12' => $p1 + $p2];
    }
}
