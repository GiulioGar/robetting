<?php

namespace Tests\Unit\Services\Prediction;

use App\Services\Prediction\Fouls\FoulsModelService;
use RuntimeException;
use Tests\TestCase;

/**
 * Numerical parity of the PHP FOULS backend with the Python reference (tools/scripts/fouls_export_artifact.py).
 * tests/Fixtures/fouls_golden.json holds feature vectors of real 2026/27 matches (null = missing, incl. the match with the most missing features
 * and one with a single-match history) and the scipy reference outputs (NB pmfs, convolution, Over probabilities).
 */
class FoulsModelServiceTest extends TestCase
{
    private function golden(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/fouls_golden.json')), true);
    }

    private function artifact(): array
    {
        return json_decode((string) file_get_contents(base_path('tools/models/fouls_nb_v1.json')), true);
    }

    private function named(array $vector): array
    {
        return array_combine($this->artifact()['features'], $vector);
    }

    public function test_artifact_is_the_frozen_configuration(): void
    {
        $art = $this->artifact();
        $this->assertSame('experimental', $art['status']);
        $this->assertSame(3510, $art['training_matches']);
        $this->assertSame([2024, 2025], $art['trained_years']);
        $this->assertCount(15, $art['features']);
        $this->assertSame(0.1, $art['home_model']['alpha']);
        $this->assertSame(1.0, $art['away_model']['alpha']);
        $this->assertCount(15, $art['home_model']['coefficients']);
        $this->assertSame([8.5, 10.5, 12.5, 14.5], $art['team_lines']);
        $this->assertSame([18.5, 20.5, 22.5, 24.5, 26.5, 28.5], $art['total_lines']);
    }

    public function test_php_matches_python_on_the_golden_matches(): void
    {
        $svc = new FoulsModelService();
        $cases = $this->golden()['cases'];
        $this->assertGreaterThanOrEqual(4, count($cases));
        $this->assertTrue(collect($cases)->contains(fn ($c) => in_array(null, $c['features'], true)), 'a golden case must contain missing features');

        foreach ($cases as $case) {
            $out = $svc->predictFromFeatures($this->named($case['features']));
            $exp = $case['expected'];
            $id = (string) $case['match_id'];
            $this->assertTrue($out['available']);
            $this->assertSame('experimental', $out['status']);
            foreach (['mu_home', 'mu_away', 'expected_total'] as $k) {
                $this->assertEqualsWithDelta($exp[$k], $out[$k], 1e-9, "$k $id");
            }
            foreach (['home' => 'home_over', 'away' => 'away_over'] as $side => $key) {
                foreach ($exp[$key] as $line => $p) {
                    $this->assertEqualsWithDelta($p, $out['team_lines'][$side][$line]['over'], 1e-9, "$side over $line $id");
                }
            }
            foreach ($exp['total_over'] as $line => $p) {
                $this->assertEqualsWithDelta($p, $out['total_lines'][$line]['over'], 1e-9, "total over $line $id");
            }
            foreach ($exp['total_pmf_0_50'] as $i => $p) {
                $this->assertEqualsWithDelta($p, $out['total_pmf'][$i], 1e-10, "total pmf $i $id");
            }
            foreach ($exp['home_pmf_0_30'] as $i => $p) {
                $this->assertEqualsWithDelta($p, $out['home_pmf'][$i], 1e-10, "home pmf $i $id");
            }
            foreach ($exp['away_pmf_0_30'] as $i => $p) {
                $this->assertEqualsWithDelta($p, $out['away_pmf'][$i], 1e-10, "away pmf $i $id");
            }
            foreach (['home', 'away', 'total'] as $part) {
                $this->assertEqualsWithDelta($exp['truncated_mass'][$part], $out['truncated_mass'][$part], 1e-10, "tail $part $id");
                $this->assertLessThan(1e-6, $out['truncated_mass'][$part], "tail mass $part $id");   // truncation loses no meaningful mass
            }
        }
    }

    public function test_over_plus_under_is_one_and_lines_are_monotone(): void
    {
        $svc = new FoulsModelService();
        foreach ($this->golden()['cases'] as $case) {
            $out = $svc->predictFromFeatures($this->named($case['features']));
            $this->assertSame(['8.5', '10.5', '12.5', '14.5'], array_keys($out['team_lines']['home']));
            $this->assertSame(['18.5', '20.5', '22.5', '24.5', '26.5', '28.5'], array_keys($out['total_lines']));
            foreach ([$out['team_lines']['home'], $out['team_lines']['away'], $out['total_lines']] as $set) {
                $prev = -1.0;
                foreach ($set as $p) {
                    $this->assertEqualsWithDelta(1.0, $p['over'] + $p['under'], 1e-12);
                    $this->assertGreaterThanOrEqual($prev, $p['under']);                         // Under grows with the line
                    $prev = $p['under'];
                }
            }
        }
    }

    public function test_marginals_and_convolution_are_consistent_and_not_renormalised(): void
    {
        $out = (new FoulsModelService())->predictFromFeatures($this->named($this->golden()['cases'][1]['features']));
        $mean = fn (array $pmf) => array_sum(array_map(fn ($p, $k) => $p * $k, $pmf, array_keys($pmf)));
        $this->assertEqualsWithDelta($out['mu_home'], $mean($out['home_pmf']), 1e-6);
        $this->assertEqualsWithDelta($out['mu_away'], $mean($out['away_pmf']), 1e-6);
        $this->assertEqualsWithDelta($out['expected_total'], $mean($out['total_pmf']), 1e-6);
        $this->assertCount(91, $out['total_pmf']);                                              // 46 + 46 - 1
        $this->assertEqualsWithDelta(1.0 - array_sum($out['home_pmf']), $out['truncated_mass']['home'], 1e-15);
        $this->assertLessThanOrEqual(1.0 + 1e-9, array_sum($out['total_pmf']));                 // a truncated pmf is never scaled up to 1
    }

    public function test_history_block_reports_means_and_sample_sizes(): void
    {
        $case = $this->golden()['cases'][1];
        $out = (new FoulsModelService())->predictFromFeatures($this->named($case['features']));
        $f = $this->named($case['features']);
        $this->assertSame((int) $f['h_n10'], $out['history']['home_team']['matches_10']);
        $this->assertSame($f['a_ff10'], $out['history']['away_team']['committed_10']);
        $this->assertSame($f['lg_home'], $out['history']['league']['home_mean']);
        $this->assertSame((int) $f['lg_n'], $out['history']['league']['matches']);
    }

    public function test_missing_features_use_the_artifact_median_not_zero(): void
    {
        $svc = new FoulsModelService();
        $vector = $this->golden()['cases'][1]['features'];
        $art = $this->artifact();

        $vector[0] = null;                                                       // h_ff5 missing
        $withMissing = $svc->predictFromFeatures($this->named($vector));
        $vector[0] = $art['imputer']['values'][0];                               // explicitly the median
        $explicit = $svc->predictFromFeatures($this->named($vector));
        $vector[0] = 0.0;                                                        // a real zero must differ
        $zero = $svc->predictFromFeatures($this->named($vector));

        $this->assertEqualsWithDelta($explicit['mu_home'], $withMissing['mu_home'], 1e-12);
        $this->assertNotEquals($zero['mu_home'], $withMissing['mu_home']);
    }

    public function test_missing_artifact_is_reported(): void
    {
        $this->expectException(RuntimeException::class);
        (new FoulsModelService(base_path('tools/models/does_not_exist.json')))->predictFromFeatures([]);
    }
}
