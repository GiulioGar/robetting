<?php

namespace App\Services\Matches;

use App\Models\FootballMatch;
use App\Services\Prediction\Yellows\YellowsFeatureBuilder;
use Illuminate\Support\Collection;

/**
 * REAL totals of the market selected on the home, for FINISHED matches only (the finished cards show what happened, never a prediction).
 * Read-only and batched: no feature builder runs here, no per-match query, no prediction of any kind, available for every competition.
 *
 *  - GOAL: the final score (home_score_ft / away_score_ft), both required.
 *  - corner / sot / fouls: the preferred statistic row; an explicit ZERO is a valid value, NULL (on either side) is "not available" - never a zero.
 *  - yellows: the existing recorded/disputed rule (YellowsFeatureBuilder::statesForMatchIds, batched). Only `recorded` is shown; `disputed`
 *    (contradicted by events / player statistics), `missing` and `inferred_zero` (a 0-0 inferred from corroborating evidence, not read from the
 *    feed) give no value.
 */
class HomeFinishedMarketResolver
{
    private const COLUMNS = [
        'corner'  => ['home_corners', 'away_corners'],
        'sot'     => ['home_shots_on_target', 'away_shots_on_target'],
        'fouls'   => ['home_fouls', 'away_fouls'],
        'yellows' => ['home_yellow_cards', 'away_yellow_cards'],
    ];

    /**
     * @param  Collection<int, FootballMatch>  $finished
     * @param  array{family: ?string, line: float}  $market
     * @return array<int, array{home: int, away: int, total: int, over: bool}>  match id => real values (matches without a valid value are absent)
     */
    public function resolve(Collection $finished, array $market): array
    {
        $finished = $finished->filter(fn (FootballMatch $m) => $m->status === 'finished')->values();
        if ($finished->isEmpty()) {
            return [];
        }

        $values = $market['family'] === null ? $this->goals($finished) : $this->statistics($finished, (string) $market['family']);

        $out = [];
        foreach ($values as $id => [$home, $away]) {
            $out[$id] = ['home' => $home, 'away' => $away, 'total' => $home + $away, 'over' => ($home + $away) > $market['line']];
        }

        return $out;
    }

    /** @return array<int, array{0: int, 1: int}> */
    private function goals(Collection $finished): array
    {
        $out = [];
        foreach ($finished as $m) {
            if ($m->home_score_ft !== null && $m->away_score_ft !== null) {
                $out[(int) $m->id] = [(int) $m->home_score_ft, (int) $m->away_score_ft];
            }
        }

        return $out;
    }

    /** @return array<int, array{0: int, 1: int}> */
    private function statistics(Collection $finished, string $family): array
    {
        $columns = self::COLUMNS[$family] ?? null;
        if ($columns === null) {
            return [];
        }
        $ids = $finished->pluck('id')->map(fn ($i) => (int) $i)->values();
        $stats = PreferredMatchStatisticResolver::forMatchIds($ids);   // one batched read
        $recorded = $family === 'yellows' ? array_keys(array_filter(YellowsFeatureBuilder::statesForMatchIds($ids), fn ($s) => $s === 'recorded')) : null;

        $out = [];
        foreach ($ids as $id) {
            if ($recorded !== null && ! in_array($id, $recorded, true)) {
                continue;
            }
            $s = $stats->get($id);
            $home = $s?->{$columns[0]};
            $away = $s?->{$columns[1]};
            if ($home === null || $away === null) {
                continue;   // NULL is not zero
            }
            $out[$id] = [(int) $home, (int) $away];
        }

        return $out;
    }
}
