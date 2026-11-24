<?php

namespace App\Services\Prediction\Fouls;

use App\Models\FootballMatch;
use App\Services\Prediction\Corner\CornerMath;
use App\Services\Prediction\Sot\SotModelService;
use RuntimeException;

/**
 * FOULS model inference (EXPERIMENTAL, not wired to any page or stored prediction).
 *
 * Reads the versioned artifact tools/models/fouls_nb_v1.json (no fitting at request time): median imputation -> standardisation -> direct NB2 means
 * for home / away fouls committed -> individual pmfs -> total pmf as the convolution of the two INDEPENDENT pmfs (no copula, Step 110). The NB pmf and the
 * convolution / Over-Under helpers are the ones of the CORNER / SoT modules (CornerMath::nbPmf, SotModelService::convolve / lines).
 * Pmfs are truncated at max_fouls_per_side and NEVER renormalised: Under x.5 = P(Y <= floor(x.5)) from the pmf, Over = 1 - Under (so the truncated
 * tail counts as Over), and the lost mass is returned in `truncated_mass`.
 * Available only for the five core leagues and only when both teams have contributing fouls data in their last-10 window; otherwise it returns
 * available=false with a reason and NO probabilities. Known limit (Steps 107-110): moderate discrimination, weaker in Premier League / Bundesliga.
 */
class FoulsModelService
{
    public const ARTIFACT_FILE = 'fouls_nb_v1.json';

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

        $features = FoulsFeatureBuilder::forMatch($match);
        if (($features['h_n10'] ?? 0) < 1 || ($features['a_n10'] ?? 0) < 1) {
            return ['available' => false, 'reason' => 'insufficient_fouls_history', 'features' => $features];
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
        $k = (int) $art['max_fouls_per_side'];
        $homePmf = CornerMath::nbPmf($muH, (float) $art['home_model']['dispersion'], $k);
        $awayPmf = CornerMath::nbPmf($muA, (float) $art['away_model']['dispersion'], $k);
        $totalPmf = SotModelService::convolve($homePmf, $awayPmf);

        return [
            'available' => true,
            'model_key' => $art['model_key'],
            'model_version' => $art['model_version'],
            'status' => $art['status'],
            'features' => array_intersect_key($features, array_flip($art['features'])),
            'history' => self::history($features),
            'mu_home' => $muH,
            'mu_away' => $muA,
            'expected_total' => $muH + $muA,
            'home_pmf' => $homePmf,
            'away_pmf' => $awayPmf,
            'total_pmf' => $totalPmf,
            'team_lines' => ['home' => SotModelService::lines($homePmf, $art['team_lines']), 'away' => SotModelService::lines($awayPmf, $art['team_lines'])],
            'total_lines' => SotModelService::lines($totalPmf, $art['total_lines']),
            'truncated_mass' => ['home' => 1.0 - array_sum($homePmf), 'away' => 1.0 - array_sum($awayPmf), 'total' => 1.0 - array_sum($totalPmf)],
        ];
    }

    /**
     * Pre-match historical means and sample sizes, straight from the features (null = no data, never 0).
     *
     * @param  array<string, float|int|null>  $f
     * @return array<string, mixed>
     */
    private static function history(array $f): array
    {
        $team = fn (string $s): array => [
            'committed_5' => $f["{$s}_ff5"] ?? null, 'suffered_5' => $f["{$s}_fa5"] ?? null, 'matches_5' => (int) ($f["{$s}_n5"] ?? 0),
            'committed_10' => $f["{$s}_ff10"] ?? null, 'suffered_10' => $f["{$s}_fa10"] ?? null, 'matches_10' => (int) ($f["{$s}_n10"] ?? 0),
        ];

        return ['home_team' => $team('h'), 'away_team' => $team('a'),
            'league' => ['home_mean' => $f['lg_home'] ?? null, 'away_mean' => $f['lg_away'] ?? null, 'matches' => (int) ($f['lg_n'] ?? 0)]];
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
            throw new RuntimeException("Fouls artifact not found: {$path}");
        }
        $art = json_decode((string) file_get_contents($path), true);
        foreach (['features', 'imputer', 'scaler', 'home_model', 'away_model', 'max_fouls_per_side', 'team_lines', 'total_lines', 'model_version', 'model_key', 'status'] as $key) {
            if (! is_array($art) || ! array_key_exists($key, $art)) {
                throw new RuntimeException("Fouls artifact invalid: missing '{$key}'");
            }
        }

        return self::$artifacts[$path] = $art;
    }
}
