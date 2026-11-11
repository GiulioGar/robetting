<?php

namespace Tests\Unit\Services\Prediction;

use App\Services\Prediction\Yellows\YellowsModelService;
use RuntimeException;
use Tests\TestCase;

/**
 * Numerical parity of the PHP YELLOW CARDS backend with the Python reference (tools/scripts/yellows_export_artifact.py).
 * tests/Fixtures/yellows_golden.json holds feature vectors of real 2026/27 matches (null = missing) — complete history, an inferred_zero and a disputed match
 * inside the windows, a one-match history, the match with the most missing features — and the scipy reference outputs (binomial pmfs, exact convolution,
 * Over probabilities, masses).
 */
class YellowsModelServiceTest extends TestCase
{
    private function golden(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/yellows_golden.json')), true);
    }

    private function artifact(): array
    {
        return json_decode((string) file_get_contents(base_path('tools/models/yellows_binomial_v1.json')), true);
    }

    private function named(array $vector): array
    {
        return array_combine($this->artifact()['features'], $vector);
    }

    public function test_artifact_is_the_frozen_configuration(): void
    {
        $art = $this->artifact();
        $this->assertSame('experimental', $art['status']);
        $this->assertSame('yellows_binomial', $art['model_key']);
        $this->assertSame(3507, $art['training_matches']);
        $this->assertSame([2024, 2025], $art['trained_years']);
        $this->assertCount(23, $art['features']);
        $this->assertSame(1.0, $art['home_model']['alpha']);
        $this->assertSame(1.0, $art['away_model']['alpha']);
        $this->assertSame(20, $art['home_model']['n']);
        $this->assertSame(26, $art['away_model']['n']);
        $this->assertCount(23, $art['home_model']['coefficients']);
        $this->assertCount(23, $art['imputer']['values']);
        $this->assertSame([1.5, 2.5, 3.5], $art['team_lines']);
        $this->assertSame([2.5, 3.5, 4.5, 5.5, 6.5], $art['total_lines']);
        $this->assertSame(['recorded', 'inferred_zero', 'disputed', 'missing'], array_keys($art['state_rule']));
    }

    public function test_php_matches_python_on_the_golden_matches(): void
    {
        $svc = new YellowsModelService();
        $cases = $this->golden()['cases'];
        $labels = array_column($cases, 'label');
        foreach (['complete', 'inferred_zero_in_window', 'disputed_in_window', 'incomplete_history', 'most_missing'] as $needed) {
            $this->assertContains($needed, $labels);
        }
        $this->assertTrue(collect($cases)->contains(fn ($c) => in_array(null, $c['features'], true)), 'a golden case must contain missing features');

        foreach ($cases as $case) {
            $out = $svc->predictFromFeatures($this->named($case['features']));
            $exp = $case['expected'];
            $id = $case['label'] . ' ' . $case['match_id'];
            $this->assertTrue($out['available'], $id);
            $this->assertSame('experimental', $out['status']);
            foreach (['mu_home', 'mu_away', 'expected_total'] as $k) {
                $this->assertEqualsWithDelta($exp[$k], $out[$k], 1e-9, "$k $id");
            }
            foreach (['home' => 'home_over', 'away' => 'away_over'] as $side => $key) {
                foreach ($exp[$key] as $line => $p) {
                    $this->assertEqualsWithDelta($p, $out['team_lines'][$side][$line]['over'], 1e-9, "$side over $line $id");
                    $this->assertEqualsWithDelta(1.0 - $p, $out['team_lines'][$side][$line]['under'], 1e-9, "$side under $line $id");
                }
            }
            foreach ($exp['total_over'] as $line => $p) {
                $this->assertEqualsWithDelta($p, $out['total_lines'][$line]['over'], 1e-9, "total over $line $id");
                $this->assertEqualsWithDelta(1.0 - $p, $out['total_lines'][$line]['under'], 1e-9, "total under $line $id");
            }
            $this->assertCount(count($exp['home_pmf']), $out['home_pmf']);
            $this->assertCount(count($exp['away_pmf']), $out['away_pmf']);
            $this->assertCount(count($exp['total_pmf']), $out['total_pmf']);
            foreach (['home_pmf', 'away_pmf', 'total_pmf'] as $key) {
                foreach ($exp[$key] as $i => $p) {
                    $this->assertEqualsWithDelta($p, $out[$key][$i], 1e-10, "$key $i $id");
                }
            }
            foreach (['home', 'away', 'total'] as $part) {
                $this->assertEqualsWithDelta($exp['mass'][$part], $out['mass'][$part], 1e-12, "mass $part $id");
                $this->assertEqualsWithDelta(1.0, $out['mass'][$part], 1e-12, "mass $part $id");
            }
        }
    }

    public function test_supports_are_complete_and_over_plus_under_is_one_and_monotone(): void
    {
        $svc = new YellowsModelService();
        foreach ($this->golden()['cases'] as $case) {
            $out = $svc->predictFromFeatures($this->named($case['features']));
            $this->assertCount(21, $out['home_pmf']);                                       // 0..N_home
            $this->assertCount(27, $out['away_pmf']);                                       // 0..N_away
            $this->assertCount(47, $out['total_pmf']);                                      // 0..N_home + N_away
            $this->assertSame(['1.5', '2.5', '3.5'], array_keys($out['team_lines']['home']));
            $this->assertSame(['2.5', '3.5', '4.5', '5.5', '6.5'], array_keys($out['total_lines']));
            foreach ([$out['team_lines']['home'], $out['team_lines']['away'], $out['total_lines']] as $set) {
                $prev = -1.0;
                foreach ($set as $p) {
                    $this->assertEqualsWithDelta(1.0, $p['over'] + $p['under'], 1e-12);
                    $this->assertGreaterThanOrEqual($prev, $p['under']);
                    $prev = $p['under'];
                }
            }
        }
    }

    public function test_binomial_marginals_are_underdispersed_and_the_convolution_is_consistent(): void
    {
        $out = (new YellowsModelService())->predictFromFeatures($this->named($this->golden()['cases'][1]['features']));
        $moments = function (array $pmf): array {
            $m = array_sum(array_map(fn ($p, $k) => $p * $k, $pmf, array_keys($pmf)));
            $v = array_sum(array_map(fn ($p, $k) => $p * ($k - $m) ** 2, $pmf, array_keys($pmf)));

            return [$m, $v];
        };
        [$mh, $vh] = $moments($out['home_pmf']);
        [$ma, $va] = $moments($out['away_pmf']);
        [$mt, $vt] = $moments($out['total_pmf']);
        $this->assertEqualsWithDelta($out['mu_home'], $mh, 1e-9);
        $this->assertEqualsWithDelta($out['mu_away'], $ma, 1e-9);
        $this->assertEqualsWithDelta($out['expected_total'], $mt, 1e-9);
        $this->assertEqualsWithDelta($out['mu_home'] * (1 - $out['mu_home'] / 20), $vh, 1e-9);   // variance mu (1 - mu / N) < mu
        $this->assertEqualsWithDelta($out['mu_away'] * (1 - $out['mu_away'] / 26), $va, 1e-9);
        $this->assertLessThan($mh, $vh);
        $this->assertEqualsWithDelta($vh + $va, $vt, 1e-9);                                        // independence: variances add
    }

    public function test_history_block_reports_means_and_sample_sizes(): void
    {
        $case = $this->golden()['cases'][0];
        $f = $this->named($case['features']);
        $out = (new YellowsModelService())->predictFromFeatures($f, ['teams' => ['h' => ['fouls_matches_10' => 9, 'fouls_matches_5' => 5, 'excluded_10' => ['disputed' => 1, 'missing' => 0]], 'a' => []]]);
        $this->assertSame((int) $f['h_ny10'], $out['history']['home_team']['matches_10']);
        $this->assertSame($f['a_yf10'], $out['history']['away_team']['received_10']);
        $this->assertSame($f['h_ya5'], $out['history']['home_team']['provoked_5']);
        $this->assertSame($f['h_ff10'], $out['history']['home_team']['fouls_committed_10']);
        $this->assertSame($f['a_fa5'], $out['history']['away_team']['fouls_suffered_5']);
        $this->assertSame(9, $out['history']['home_team']['fouls_matches_10']);
        $this->assertSame(['disputed' => 1, 'missing' => 0], $out['history']['home_team']['excluded_10']);
        $this->assertSame($f['lg_home'], $out['history']['league']['home_mean']);
        $this->assertSame((int) $f['lg_n'], $out['history']['league']['matches']);
    }

    public function test_missing_features_use_the_artifact_median_not_zero(): void
    {
        $svc = new YellowsModelService();
        $vector = $this->golden()['cases'][0]['features'];
        $art = $this->artifact();

        $vector[0] = null;                                                       // h_yf5 missing
        $withMissing = $svc->predictFromFeatures($this->named($vector));
        $vector[0] = $art['imputer']['values'][0];                               // explicitly the median
        $explicit = $svc->predictFromFeatures($this->named($vector));
        $vector[0] = 0.0;                                                        // a real zero must differ
        $zero = $svc->predictFromFeatures($this->named($vector));

        $this->assertEqualsWithDelta($explicit['mu_home'], $withMissing['mu_home'], 1e-12);
        $this->assertNotEquals($zero['mu_home'], $withMissing['mu_home']);
    }

    public function test_a_mean_incompatible_with_n_is_reported_not_clipped(): void
    {
        $art = $this->artifact();
        $art['home_model']['n'] = 1;                                             // mu_home is > 1 for any realistic feature vector
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yellows_artifact_n1_' . uniqid() . '.json';
        file_put_contents($path, json_encode($art));
        try {
            $out = (new YellowsModelService($path))->predictFromFeatures($this->named($this->golden()['cases'][0]['features']));
        } finally {
            @unlink($path);
        }
        $this->assertFalse($out['available']);
        $this->assertSame('mean_incompatible_with_n', $out['reason']);
        $this->assertArrayNotHasKey('total_lines', $out);
        $this->assertArrayNotHasKey('home_pmf', $out);
    }

    public function test_binomial_pmf_known_values_and_domain(): void
    {
        $pmf = YellowsModelService::binomialPmf(1.0, 2);                         // Binomial(2, 0.5)
        $this->assertEqualsWithDelta([0.25, 0.5, 0.25], $pmf, 1e-15);
        $this->assertEqualsWithDelta(1.0, array_sum(YellowsModelService::binomialPmf(2.0, 20)), 1e-12);
        $this->expectException(RuntimeException::class);
        YellowsModelService::binomialPmf(20.0, 20);                              // mu == N: not compatible
    }

    public function test_missing_artifact_is_reported(): void
    {
        $this->expectException(RuntimeException::class);
        (new YellowsModelService(base_path('tools/models/does_not_exist.json')))->predictFromFeatures([]);
    }
}
