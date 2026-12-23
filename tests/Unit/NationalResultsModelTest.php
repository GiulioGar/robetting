<?php

namespace Tests\Unit;

use App\Services\Prediction\NationalResultsModel;
use PHPUnit\Framework\TestCase;

class NationalResultsModelTest extends TestCase
{
    /** Double round robin of four teams: 1 is the strongest, 4 the weakest. */
    private function roundRobin(): array
    {
        $out = [];
        foreach ([1, 2, 3, 4] as $h) {
            foreach ([1, 2, 3, 4] as $a) {
                if ($h !== $a) {
                    $out[] = ['home' => $h, 'away' => $a, 'home_goals' => max(0, $a - $h) + 1, 'away_goals' => max(0, $h - $a)];
                }
            }
        }

        return $out;
    }

    public function test_probabilities_sum_to_one_and_follow_team_strength_and_home_advantage(): void
    {
        $model = NationalResultsModel::fit($this->roundRobin(), 1.0);
        $strong = $model->predict(1, 4);
        $weak = $model->predict(4, 1);

        $this->assertEqualsWithDelta(1.0, $strong['p1'] + $strong['px'] + $strong['p2'], 1e-12);
        $this->assertGreaterThan($strong['p2'], $strong['p1']);
        $this->assertGreaterThan($weak['p1'], $strong['p1']);
        $this->assertGreaterThan(0, $model->home);
        $this->assertSame(6, $strong['home_matches']);
    }

    public function test_fit_reproduces_the_total_goals(): void
    {
        $matches = $this->roundRobin();
        $model = NationalResultsModel::fit($matches, 1.0);
        $expected = 0.0;
        foreach ($matches as $m) {
            $p = $model->predict($m['home'], $m['away']);
            $expected += $p['lambda_home'] + $p['lambda_away'];
        }

        // Score equation of the (practically unpenalised) intercept: fitted goals = observed goals.
        $this->assertEqualsWithDelta(array_sum(array_column($matches, 'home_goals')) + array_sum(array_column($matches, 'away_goals')), $expected, 1e-3);
    }

    public function test_an_unknown_team_is_treated_as_average_and_reports_zero_matches(): void
    {
        $model = NationalResultsModel::fit($this->roundRobin(), 1.0);
        $p = $model->predict(99, 98);

        $this->assertSame(0, $p['home_matches']);
        $this->assertEqualsWithDelta(exp($model->mu + $model->home), $p['lambda_home'], 1e-12);
        $this->assertEqualsWithDelta(exp($model->mu), $p['lambda_away'], 1e-12);
    }

    public function test_stronger_ridge_pulls_teams_towards_the_average(): void
    {
        $spread = fn (float $ridge) => max(NationalResultsModel::fit($this->roundRobin(), $ridge)->attack);

        $this->assertLessThan($spread(1.0), $spread(50.0));
    }

    public function test_no_training_matches_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        NationalResultsModel::fit([], 1.0);
    }
}
