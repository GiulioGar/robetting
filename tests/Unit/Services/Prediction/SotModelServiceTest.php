<?php

namespace Tests\Unit\Services\Prediction;

use App\Services\Prediction\Sot\SotModelService;
use RuntimeException;
use Tests\TestCase;

/**
 * Numerical parity of the PHP SoT backend with the Python reference (tools/scripts/sot_export_artifact.py).
 * tests/Fixtures/sot_golden.json holds feature vectors of real 2026/27 matches (null = missing, incl. the match with the most missing features)
 * and the scipy reference outputs (NB pmfs, convolution, Over probabilities).
 */
class SotModelServiceTest extends TestCase
{
    private function golden(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/sot_golden.json')), true);
    }

    private function named(array $vector): array
    {
        $art = json_decode((string) file_get_contents(base_path('tools/models/sot_nb_v1.json')), true);

        return array_combine($art['features'], $vector);
    }

    public function test_php_matches_python_on_the_golden_matches(): void
    {
        $svc = new SotModelService();
        $cases = $this->golden()['cases'];
        $this->assertGreaterThanOrEqual(3, count($cases));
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
            foreach ($exp['total_pmf_0_30'] as $i => $p) {
                $this->assertEqualsWithDelta($p, $out['total_pmf'][$i], 1e-10, "total pmf $i $id");
            }
            foreach ($exp['home_pmf_0_20'] as $i => $p) {
                $this->assertEqualsWithDelta($p, $out['home_pmf'][$i], 1e-10);
            }
            foreach (['home', 'away', 'total'] as $part) {
                $this->assertEqualsWithDelta($exp['truncated_mass'][$part], $out['truncated_mass'][$part], 1e-10);
                $this->assertLessThan(1e-6, $out['truncated_mass'][$part], "tail mass $part $id");   // truncation loses no meaningful mass
            }
        }
    }

    public function test_over_plus_under_is_one_and_lines_are_monotone(): void
    {
        $svc = new SotModelService();
        foreach ($this->golden()['cases'] as $case) {
            $out = $svc->predictFromFeatures($this->named($case['features']));
            $this->assertSame(['2.5', '3.5', '4.5', '5.5', '6.5'], array_keys($out['team_lines']['home']));
            $this->assertSame(['6.5', '7.5', '8.5', '9.5', '10.5', '11.5'], array_keys($out['total_lines']));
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
        $out = (new SotModelService())->predictFromFeatures($this->named($this->golden()['cases'][1]['features']));
        $mean = fn (array $pmf) => array_sum(array_map(fn ($p, $k) => $p * $k, $pmf, array_keys($pmf)));
        $this->assertEqualsWithDelta($out['mu_home'], $mean($out['home_pmf']), 1e-6);
        $this->assertEqualsWithDelta($out['mu_away'], $mean($out['away_pmf']), 1e-6);
        $this->assertEqualsWithDelta($out['expected_total'], $mean($out['total_pmf']), 1e-6);
        $this->assertCount(81, $out['total_pmf']);                                              // 41 + 41 - 1
        $this->assertEqualsWithDelta(1.0 - array_sum($out['home_pmf']), $out['truncated_mass']['home'], 1e-15);
        $this->assertLessThanOrEqual(1.0 + 1e-9, array_sum($out['total_pmf']));                 // a truncated pmf is never scaled up to 1
    }

    public function test_convolution_of_known_pmfs(): void
    {
        $this->assertEqualsWithDelta([0.25, 0.5, 0.25], SotModelService::convolve([0.5, 0.5], [0.5, 0.5]), 1e-15);
        $l = SotModelService::lines([0.2, 0.3, 0.5], [0.5, 1.5]);
        $this->assertEqualsWithDelta(0.2, $l['0.5']['under'], 1e-15);
        $this->assertEqualsWithDelta(0.5, $l['1.5']['under'], 1e-15);
        $this->assertEqualsWithDelta(0.5, $l['1.5']['over'], 1e-15);
    }

    public function test_missing_features_use_the_artifact_median_not_zero(): void
    {
        $svc = new SotModelService();
        $vector = $this->golden()['cases'][1]['features'];
        $art = json_decode((string) file_get_contents(base_path('tools/models/sot_nb_v1.json')), true);

        $vector[0] = null;                                                       // h_tf5 missing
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
        (new SotModelService(base_path('tools/models/does_not_exist.json')))->predictFromFeatures([]);
    }
}
