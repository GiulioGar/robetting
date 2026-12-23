<?php

namespace App\Services\Prediction;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Models\Prediction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Public 1X2 estimates of the national leagues listed in config/national-prediction.php (NationalResultsModel, results only).
 *
 * Stored as purpose=public_latest rows under their OWN model_key through PublicPredictionRecorder (one current row per match, at most one
 * update per Rome day, never after kickoff). Home and match page both read that row, so they always show the same numbers. Everything
 * that requires Candidate47 (goal markets, VALUE, market comparison, official predictions) ignores these rows by model_key.
 */
class NationalPredictionService
{
    private const MODEL_VERSION = 'v1';
    private const FEATURE_SET_VERSION = 'results_only_v1';

    public static function modelKey(): string
    {
        return (string) config('national-prediction.model_key');
    }

    /** Leagues whose estimates are generated and shown (empty while the switch is off). @return list<string> */
    public static function publicSlugs(): array
    {
        return config('national-prediction.public') ? array_values((array) config('national-prediction.competitions')) : [];
    }

    public static function supports(?string $slug): bool
    {
        return $slug !== null && in_array($slug, self::publicSlugs(), true);
    }

    /** @return array{eligible: int, created: int, updated: int, skipped_today: int, unavailable: int, errors: int} */
    public function refresh(CarbonImmutable $now, int $days): array
    {
        $counts = ['eligible' => 0, 'created' => 0, 'updated' => 0, 'skipped_today' => 0, 'unavailable' => 0, 'errors' => 0];
        foreach (Competition::whereIn('slug', self::publicSlugs())->get() as $competition) {
            $upcoming = FootballMatch::with('season:id,year_start')->where('competition_id', $competition->id)->where('status', 'scheduled')
                ->where('kickoff_at', '>', $now)->where('kickoff_at', '<=', $now->addDays($days))->orderBy('kickoff_at')->get();
            $finished = null;
            $models = [];
            foreach ($upcoming as $match) {
                $counts['eligible']++;
                try {
                    if (PublicPredictionRecorder::alreadyUpdatedToday($match->id, self::modelKey(), $now)) {
                        $counts['skipped_today']++;
                        continue;
                    }
                    $finished ??= $this->finishedMatches($competition->id);
                    $year = (int) $match->season->year_start;
                    if (! array_key_exists($year, $models)) {
                        $models[$year] = $this->fit($this->trainingMatches($finished, $year, $now));
                    }
                    if ($models[$year] === null) {
                        $counts['unavailable']++;
                        continue;
                    }
                    $outcome = $this->store($match, $models[$year], $now);
                    $counts[strtolower($outcome)]++;
                } catch (Throwable $e) {
                    Log::warning("national 1X2: match {$match->id} failed: {$e->getMessage()}");
                    $counts['errors']++;
                }
            }
        }

        return $counts;
    }

    /** Stored estimate of a match, only when it was generated before its kickoff. */
    public function stored(FootballMatch $match): ?Prediction
    {
        if (! self::supports($match->competition?->slug) || $match->kickoff_at === null) {
            return null;
        }

        return Prediction::where('match_id', $match->id)->where('purpose', Prediction::PURPOSE_PUBLIC_LATEST)
            ->where('model_key', self::modelKey())->where('generated_at', '<', $match->kickoff_at)
            ->orderByDesc('generated_at')->first();
    }

    /** Finished matches of a competition with their score and season, oldest first. */
    public function finishedMatches(int $competitionId): Collection
    {
        return FootballMatch::with('season:id,year_start')->where('competition_id', $competitionId)->where('status', 'finished')
            ->whereNotNull('kickoff_at')->whereNotNull('home_score_ft')->whereNotNull('away_score_ft')
            ->orderBy('kickoff_at')->orderBy('id')->get();
    }

    /** Matches strictly before the cutoff, in the season of the predicted match and the configured previous ones. */
    public function trainingMatches(Collection $finished, int $year, CarbonImmutable $before): Collection
    {
        $from = $year - (int) config('national-prediction.previous_seasons');

        return $finished->filter(fn ($m) => $m->kickoff_at->lt($before) && $m->season->year_start >= $from && $m->season->year_start <= $year);
    }

    /** Null when the league has too few matches for an estimate. */
    public function fit(Collection $training): ?NationalResultsModel
    {
        return $training->count() < max(1, (int) config('national-prediction.min_training_matches')) ? null : NationalResultsModel::fit(
            $training->map(fn ($m) => ['home' => (int) $m->home_team_id, 'away' => (int) $m->away_team_id, 'home_goals' => (int) $m->home_score_ft, 'away_goals' => (int) $m->away_score_ft]),
            (float) config('national-prediction.ridge'),
        );
    }

    /** @param array{home_matches: int, away_matches: int} $estimate  output of NationalResultsModel::predict() */
    public static function isLimited(array $estimate): bool
    {
        return min($estimate['home_matches'], $estimate['away_matches']) < (int) config('national-prediction.limited_history_matches');
    }

    private function store(FootballMatch $match, NationalResultsModel $model, CarbonImmutable $now): string
    {
        $p = $model->predict((int) $match->home_team_id, (int) $match->away_team_id);

        return PublicPredictionRecorder::upsert([
            'match_id'            => $match->id,
            'model_key'           => self::modelKey(),
            'model_version'       => self::MODEL_VERSION,
            'feature_set_version' => self::FEATURE_SET_VERSION,
            'kickoff_at'          => $match->kickoff_at,
            'lambda_home'         => $p['lambda_home'],
            'lambda_away'         => $p['lambda_away'],
            'lambda3'             => null,
            'probability_home'    => $p['p1'],
            'probability_draw'    => $p['px'],
            'probability_away'    => $p['p2'],
            'features_json'       => [
                'training_matches' => $model->matchCount,
                'home_matches'     => $p['home_matches'],
                'away_matches'     => $p['away_matches'],
                'limited_history'  => self::isLimited($p),
                'ridge'            => (float) config('national-prediction.ridge'),
            ],
        ], $now)['outcome'];
    }
}
