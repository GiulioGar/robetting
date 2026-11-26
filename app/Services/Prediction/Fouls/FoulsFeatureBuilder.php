<?php

namespace App\Services\Prediction\Fouls;

use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Services\Matches\PreferredMatchStatisticResolver;
use Illuminate\Support\Collection;

/**
 * Pre-match FOULS features, defined exactly as in tools/scripts/fouls_experiment.py (Step 107):
 *  - last N (5, 10) finished matches of each team in ANY competition, strictly before the kickoff; the averages (fouls committed by the team / fouls
 *    suffered = committed by the opponent) run over the window matches that CONTRIBUTE, i.e. where BOTH teams' fouls are present (null when none),
 *    plus that count (a real 0 when none);
 *  - competition-season mean of home / away fouls over earlier contributing matches, and their number.
 * A match without statistics never contributes (and is never a 0); a real 0 fouls value is kept. Values are unrounded floats.
 * Keys follow fouls_experiment.FEATS: {h|a}_{ff5,fa5,n5,ff10,fa10,n10} + lg_home, lg_away, lg_n.
 */
final class FoulsFeatureBuilder
{
    public const WINDOWS = [5, 10];

    /** @return array<string, float|int|null> */
    public static function forMatch(FootballMatch $match): array
    {
        $kickoff = $match->kickoff_at;
        $f = [];
        foreach (['h' => (int) $match->home_team_id, 'a' => (int) $match->away_team_id] as $side => $teamId) {
            $last = self::lastMatches($teamId, $kickoff, max(self::WINDOWS));
            $stats = PreferredMatchStatisticResolver::forMatchIds($last->pluck('id'));
            foreach (self::WINDOWS as $n) {
                [$f["{$side}_ff{$n}"], $f["{$side}_fa{$n}"], $f["{$side}_n{$n}"]] = self::average($last->take($n), $teamId, $stats);
            }
        }

        [$f['lg_home'], $f['lg_away'], $f['lg_n']] = self::leagueMeans($match);

        return $f;
    }

    /** Both teams' fouls must be present for a match to contribute (Python: `ok`). */
    private static function complete(?MatchStatistic $s): bool
    {
        return $s !== null && $s->home_fouls !== null && $s->away_fouls !== null;
    }

    /** @return Collection<int, FootballMatch> newest first (kickoff desc, id desc) */
    private static function lastMatches(int $teamId, $kickoff, int $limit): Collection
    {
        // Step 150: the national-league batch import never enters the last-N windows (window = ANY competition otherwise).
        return FootballMatch::notNationalImport()->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $kickoff)
            ->where(function ($q) use ($teamId): void {
                $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->orderByDesc('kickoff_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'home_team_id', 'away_team_id']);
    }

    /** @return array{0: float|null, 1: float|null, 2: int} fouls committed, fouls suffered, contributing matches */
    private static function average(Collection $window, int $teamId, Collection $stats): array
    {
        $ff = $fa = 0;
        $n = 0;
        foreach ($window as $m) {
            $s = $stats->get($m->id);
            if (! self::complete($s)) {
                continue;
            }
            $isHome = (int) $m->home_team_id === $teamId;
            $ff += (int) ($isHome ? $s->home_fouls : $s->away_fouls);
            $fa += (int) ($isHome ? $s->away_fouls : $s->home_fouls);
            $n++;
        }

        return $n === 0 ? [null, null, 0] : [$ff / $n, $fa / $n, $n];
    }

    /** @return array{0: float|null, 1: float|null, 2: int} */
    private static function leagueMeans(FootballMatch $match): array
    {
        $ids = FootballMatch::where('competition_id', $match->competition_id)
            ->where('season_id', $match->season_id)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->pluck('id');
        $home = $away = 0;
        $n = 0;
        foreach (PreferredMatchStatisticResolver::forMatchIds($ids) as $s) {
            if (! self::complete($s)) {
                continue;
            }
            $home += (int) $s->home_fouls;
            $away += (int) $s->away_fouls;
            $n++;
        }

        return $n === 0 ? [null, null, 0] : [$home / $n, $away / $n, $n];
    }
}
