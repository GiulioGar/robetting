<?php

namespace Tests\Unit\Support;

use App\Support\FairOdds;
use PHPUnit\Framework\TestCase;

class FairOddsTest extends TestCase
{
    public function test_fair_odds_is_inverse_of_probability(): void
    {
        $this->assertEqualsWithDelta(2.0, FairOdds::fromProbability(0.5), 1e-12);
        $this->assertEqualsWithDelta(1.0, FairOdds::fromProbability(1.0), 1e-12);
    }

    public function test_invalid_probabilities_give_null(): void
    {
        foreach ([null, 0.0, -0.1, 1.2, NAN, INF] as $p) {
            $this->assertNull(FairOdds::fromProbability($p));
        }
    }

    public function test_double_chance_sums_unrounded_probabilities(): void
    {
        $dc = FairOdds::doubleChance(0.49123, 0.24711, 0.26166);

        $this->assertEqualsWithDelta(0.73834, $dc['1X'], 1e-12);
        $this->assertEqualsWithDelta(0.50877, $dc['X2'], 1e-12);
        $this->assertEqualsWithDelta(0.75289, $dc['12'], 1e-12);
    }

    public function test_double_chance_is_null_on_missing_or_invalid_input(): void
    {
        $this->assertNull(FairOdds::doubleChance(null, 0.3, 0.3));
        $this->assertNull(FairOdds::doubleChance(0.4, NAN, 0.3));
        $this->assertNull(FairOdds::doubleChance(0.4, 0.3, 1.5));
    }
}
