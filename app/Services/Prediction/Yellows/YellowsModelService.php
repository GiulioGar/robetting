<?php

namespace App\Services\Prediction\Yellows;

use App\Models\FootballMatch;
use App\Services\Prediction\Sot\SotModelService;
use RuntimeException;

/**
 * YELLOW CARDS model inference (EXPERIMENTAL, not wired to any page or stored prediction).
 *
 * Reads the versioned artifact tools/models/yellows_binomial_v1.json (no fitting at request time): median imputation -> standardisation -> Poisson-regression
 * mean mu (log link) for the yellows received by home / away -> individual Binomial(N, mu/N) with the artifact N (support 0..N, variance mu(1 - mu/N), i.e.
 * under-dispersed) -> total pmf as the EXACT convolution of the two independent pmfs (support 0..N_home + N_away, no copula, Step 119). The convolution and
 * the Over/Under helpers are the ones of the SoT module (SotModelService::convolve / lines).
 * A mean that is not compatible with the binomial (mu <= 0 or mu >= N) is NOT clipped: the prediction is returned as available=false with a specific reason.
 * Pmfs are complete over their support and never renormalised; the mass is returned (it equals 1 up to rounding).
 * Available only for the five core leagues and only when both teams have at least one valid yellow observation in their last-10 window; otherwise
 * available=false with a reason and NO probabilities. Known limits (Steps 113-119): weak discrimination, no referee data, residual home/away dependence ignored.
 */
class YellowsModelService
{
    public const ARTIFACT_FILE = 'yellows_binomial_v1.json';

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

        $built = YellowsFeatureBuilder::build($match);
        $features = $built['features'];
        if (($features['h_ny10'] ?? 0) < 1 || ($features['a_ny10'] ?? 0) < 1) {
            return ['available' => false, 'reason' => 'insufficient_yellows_history', 'features' => $features];
        }

        return \App\Services\Prediction\StatFamilyScope::tag($this->predictFromFeatures($features, $built['meta']), $scope);
    }

    /**
     * Pure inference from a feature vector keyed by the artifact feature names (null = missing -> artifact median).
     *
     * @param  array<string, float|int|null>  $features
     * @param  array<string, mixed>  $meta  optional builder meta (fouls sample sizes, windows exclusions), passed through to `history`
     * @return array<string, mixed>
     */
    public function predictFromFeatures(array $features, array $meta = []): array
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
        $nH = (int) $art['home_model']['n'];
        $nA = (int) $art['away_model']['n'];
        if (! ($muH > 0.0 && $muH < $nH) || ! ($muA > 0.0 && $muA < $nA)) {
            return ['available' => false, 'reason' => 'mean_incompatible_with_n', 'mu_home' => $muH, 'mu_away' => $muA,
                'n_home' => $nH, 'n_away' => $nA];
        }

        $homePmf = self::binomialPmf($muH, $nH);
        $awayPmf = self::binomialPmf($muA, $nA);
        $totalPmf = SotModelService::convolve($homePmf, $awayPmf);

        return [
            'available' => true,
            'model_key' => $art['model_key'],
            'model_version' => $art['model_version'],
            'status' => $art['status'],
            'features' => array_intersect_key($features, array_flip($art['features'])),
            'history' => self::history($features, $meta),
            'mu_home' => $muH,
            'mu_away' => $muA,
            'expected_total' => $muH + $muA,
            'n_home' => $nH,
            'n_away' => $nA,
            'home_pmf' => $homePmf,
            'away_pmf' => $awayPmf,
            'total_pmf' => $totalPmf,
            'team_lines' => ['home' => SotModelService::lines($homePmf, $art['team_lines']), 'away' => SotModelService::lines($awayPmf, $art['team_lines'])],
            'total_lines' => SotModelService::lines($totalPmf, $art['total_lines']),
            'mass' => ['home' => array_sum($homePmf), 'away' => array_sum($awayPmf), 'total' => array_sum($totalPmf)],
        ];
    }

    /**
     * Binomial(N, mu/N) pmf over its full support 0..N (recurrence P(k+1) = P(k) (N-k)/(k+1) p/(1-p)). Requires 0 < mu < N.
     *
     * @return float[]
     */
    public static function binomialPmf(float $mu, int $n): array
    {
        if ($n < 1 || ! ($mu > 0.0 && $mu < $n)) {
            throw new RuntimeException("Binomial mean {$mu} is not compatible with N={$n}");
        }
        $p = $mu / $n;
        $ratio = $p / (1.0 - $p);
        $pmf = [exp($n * log1p(-$p))];
        for ($k = 0; $k < $n; $k++) {
            $pmf[] = $pmf[$k] * ($n - $k) / ($k + 1) * $ratio;
        }

        return $pmf;
    }

    /**
     * Historical means and sample sizes, straight from the features (null = no valid data, never 0).
     *
     * @param  array<string, float|int|null>  $f
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function history(array $f, array $meta): array
    {
        $team = function (string $s) use ($f, $meta): array {
            $m = $meta['teams'][$s] ?? [];

            return [
                'received_5' => $f["{$s}_yf5"] ?? null, 'provoked_5' => $f["{$s}_ya5"] ?? null, 'matches_5' => (int) ($f["{$s}_ny5"] ?? 0),
                'received_10' => $f["{$s}_yf10"] ?? null, 'provoked_10' => $f["{$s}_ya10"] ?? null, 'matches_10' => (int) ($f["{$s}_ny10"] ?? 0),
                'fouls_committed_5' => $f["{$s}_ff5"] ?? null, 'fouls_suffered_5' => $f["{$s}_fa5"] ?? null, 'fouls_matches_5' => $m['fouls_matches_5'] ?? null,
                'fouls_committed_10' => $f["{$s}_ff10"] ?? null, 'fouls_suffered_10' => $f["{$s}_fa10"] ?? null, 'fouls_matches_10' => $m['fouls_matches_10'] ?? null,
                'excluded_10' => $m['excluded_10'] ?? null,
            ];
        };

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
            throw new RuntimeException("Yellows artifact not found: {$path}");
        }
        $art = json_decode((string) file_get_contents($path), true);
        foreach (['features', 'imputer', 'scaler', 'home_model', 'away_model', 'team_lines', 'total_lines', 'model_version', 'model_key', 'status'] as $key) {
            if (! is_array($art) || ! array_key_exists($key, $art)) {
                throw new RuntimeException("Yellows artifact invalid: missing '{$key}'");
            }
        }
        foreach (['home_model', 'away_model'] as $side) {
            foreach (['intercept', 'coefficients', 'n'] as $key) {
                if (! array_key_exists($key, $art[$side])) {
                    throw new RuntimeException("Yellows artifact invalid: missing '{$side}.{$key}'");
                }
            }
        }

        return self::$artifacts[$path] = $art;
    }
}
