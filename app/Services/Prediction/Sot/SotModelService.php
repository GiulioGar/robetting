<?php

namespace App\Services\Prediction\Sot;

use App\Models\FootballMatch;
use App\Services\Prediction\Corner\CornerMath;
use RuntimeException;

/**
 * SHOTS-ON-TARGET model inference (EXPERIMENTAL, not wired to any page or stored prediction).
 *
 * Reads the versioned artifact tools/models/sot_nb_v1.json (no fitting at request time): median imputation -> standardisation -> direct NB2 means
 * for home / away SoT -> individual pmfs -> total pmf as the convolution of the two INDEPENDENT pmfs (no copula, Step 99).
 * Pmfs are truncated at max_sot_per_side and NEVER renormalised: Under x.5 = P(Y <= floor(x.5)) from the pmf, Over = 1 - Under (so the truncated
 * tail counts as Over), and the lost mass is returned in `truncated_mass`.
 * Available only for the five core leagues and only when both teams have contributing SoT data in their last-10 window; otherwise it returns
 * available=false with a reason and NO probabilities. Known limit (Step 98/99 holdout): SoT slightly underestimated, high-total Overs underestimated.
 */
class SotModelService
{
    public const ARTIFACT_FILE = 'sot_nb_v1.json';

    /** @var array<string, array> */
    private static array $artifacts = [];

    public function __construct(private readonly ?string $artifactPath = null)
    {
    }

    /** @return array<string, mixed> */
    public function predictForMatch(FootballMatch $match): array
    {
        $slug = (string) $match->competition?->slug;
        $scope = \App\Services\Prediction\StatFamilyScope::resolve($slug);
        if ($scope === null) {
            return ['available' => false, 'reason' => 'competition_not_supported'];
        }
        if ($match->kickoff_at === null) {
            return ['available' => false, 'reason' => 'no_kickoff'];
        }
        try {
            $this->artifact();
        } catch (RuntimeException) {
            return ['available' => false, 'reason' => 'artifact_unavailable'];
        }

        $features = SotFeatureBuilder::forMatch($match);
        if (($features['h_n10'] ?? 0) < 1 || ($features['a_n10'] ?? 0) < 1) {
            return ['available' => false, 'reason' => 'insufficient_sot_history', 'features' => $features];
        }

        return \App\Services\Prediction\StatFamilyScope::tag($this->predictFromFeatures($features), $scope);
    }

    /**
     * Pure inference from a feature vector keyed by the artifact feature names (null = missing -> artifact median).
     *
     * @param  array<string, float|int|null>  $features
     * @return array<string, mixed>
     */
    public function predictFromFeatures(array $features): array
    {
        $art = $this->artifact();
        $z = [];
        foreach ($art['features'] as $i => $name) {
            $raw = $features[$name] ?? null;
            $value = $raw === null ? (float) $art['imputer']['values'][$i] : (float) $raw;
            $z[$i] = ($value - (float) $art['scaler']['mean'][$i]) / (float) $art['scaler']['scale'][$i];
        }
        $muH = self::mean($art['home_model'], $z);
        $muA = self::mean($art['away_model'], $z);
        $k = (int) $art['max_sot_per_side'];
        $homePmf = CornerMath::nbPmf($muH, (float) $art['home_model']['dispersion'], $k);
        $awayPmf = CornerMath::nbPmf($muA, (float) $art['away_model']['dispersion'], $k);
        $totalPmf = self::convolve($homePmf, $awayPmf);

        return [
            'available' => true,
            'model_key' => $art['model_key'],
            'model_version' => $art['model_version'],
            'status' => $art['status'],
            'features' => array_intersect_key($features, array_flip($art['features'])),
            'mu_home' => $muH,
            'mu_away' => $muA,
            'expected_total' => $muH + $muA,
            'home_pmf' => $homePmf,
            'away_pmf' => $awayPmf,
            'total_pmf' => $totalPmf,
            'team_lines' => ['home' => self::lines($homePmf, $art['team_lines']), 'away' => self::lines($awayPmf, $art['team_lines'])],
            'total_lines' => self::lines($totalPmf, $art['total_lines']),
            'truncated_mass' => ['home' => 1.0 - array_sum($homePmf), 'away' => 1.0 - array_sum($awayPmf), 'total' => 1.0 - array_sum($totalPmf)],
        ];
    }

    /**
     * Over/Under per line from a (truncated, not renormalised) pmf: Under = P(Y <= floor(line)), Over = 1 - Under (they sum to 1).
     *
     * @param  float[]  $pmf
     * @param  float[]  $lines
     * @return array<string, array{over: float, under: float}>
     */
    public static function lines(array $pmf, array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $under = min(1.0, array_sum(array_slice($pmf, 0, (int) floor((float) $line) + 1)));
            $out[(string) $line] = ['over' => 1.0 - $under, 'under' => $under];
        }

        return $out;
    }

    /**
     * Pmf of the sum of two independent counts (length |a| + |b| - 1).
     *
     * @param  float[]  $a
     * @param  float[]  $b
     * @return float[]
     */
    public static function convolve(array $a, array $b): array
    {
        $out = array_fill(0, count($a) + count($b) - 1, 0.0);
        foreach ($a as $i => $pa) {
            foreach ($b as $j => $pb) {
                $out[$i + $j] += $pa * $pb;
            }
        }

        return $out;
    }

    private static function mean(array $model, array $z): float
    {
        $eta = (float) $model['intercept'];
        foreach ($model['coefficients'] as $i => $c) {
            $eta += (float) $c * $z[$i];
        }

        return exp($eta);
    }

    /** @return array<string, mixed> */
    private function artifact(): array
    {
        $path = $this->artifactPath ?? base_path('tools/models/' . self::ARTIFACT_FILE);
        if (isset(self::$artifacts[$path])) {
            return self::$artifacts[$path];
        }
        if (! is_file($path)) {
            throw new RuntimeException("SoT artifact not found: {$path}");
        }
        $art = json_decode((string) file_get_contents($path), true);
        foreach (['features', 'imputer', 'scaler', 'home_model', 'away_model', 'max_sot_per_side', 'team_lines', 'total_lines', 'model_version', 'model_key', 'status'] as $key) {
            if (! is_array($art) || ! array_key_exists($key, $art)) {
                throw new RuntimeException("SoT artifact invalid: missing '{$key}'");
            }
        }

        return self::$artifacts[$path] = $art;
    }
}
