<?php

namespace App\Services\Prediction\Sot;

use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Services\Matches\PreferredMatchStatisticResolver;
use Illuminate\Support\Collection;

/**
 * Pre-match SHOTS-ON-TARGET features, defined exactly as in tools/scripts/sot_experiment.py (Step 97):
 *  - last N (5, 10) finished matches of each team in ANY competition, strictly before the kickoff; the averages (SoT for/against, total shots
 *    for/against) run over the window matches that CONTRIBUTE, i.e. where BOTH teams have shots on target AND total shots (null when none), plus
 *    that count (a real 0 when none);
 *  - venue form: last 10 home matches (home team) / last 10 away matches (away team) for SoT only, same rules;
 *  - competition-season mean of home / away SoT over earlier contributing matches, and their number.
 * A match without statistics never contributes (and is never a 0). Values are unrounded floats (training used unrounded values).
 * Keys follow sot_experiment.FEATS: {h|a}_{tf5,ta5,sf5,sa5,n5,tf10,ta10,sf10,sa10,n10,vtf,vta,vn} + lg_home, lg_away, lg_n.
 */
final class SotFeatureBuilder
{
    public const WINDOWS = [5, 10];
    public const VENUE_WINDOW = 10;

    /** @return array<string, float|int|null> */
    public static function forMatch(FootballMatch $match): array
    {
        $kickoff = $match->kickoff_at;
        $f = [];
        foreach (['h' => [(int) $match->home_team_id, 'home'], 'a' => [(int) $match->away_team_id, 'away']] as $side => [$teamId, $venue]) {
            $last = self::lastMatches($teamId, $kickoff, null, max(self::WINDOWS));
            $venueLast = self::lastMatches($teamId, $kickoff, $venue, self::VENUE_WINDOW);
            $stats = PreferredMatchStatisticResolver::forMatchIds($last->pluck('id')->merge($venueLast->pluck('id')));
            foreach (self::WINDOWS as $n) {
                [$tf, $ta, $sf, $sa, $cnt] = self::average($last->take($n), $teamId, $stats);
                $f["{$side}_tf{$n}"] = $tf;
                $f["{$side}_ta{$n}"] = $ta;
                $f["{$side}_sf{$n}"] = $sf;
                $f["{$side}_sa{$n}"] = $sa;
                $f["{$side}_n{$n}"] = $cnt;
            }
            [$f["{$side}_vtf"], $f["{$side}_vta"], , , $f["{$side}_vn"]] = self::average($venueLast, $teamId, $stats);
        }

        [$f['lg_home'], $f['lg_away'], $f['lg_n']] = self::leagueMeans($match);

        return $f;
    }

    /** Both teams' SoT and total shots must be present for a match to contribute (Python: `ok`). */
    private static function complete(?MatchStatistic $s): bool
    {
        return $s !== null && $s->home_shots_on_target !== null && $s->away_shots_on_target !== null
            && $s->home_shots !== null && $s->away_shots !== null;
    }

    /** @return Collection<int, FootballMatch> newest first (kickoff desc, id desc) */
    private static function lastMatches(int $teamId, $kickoff, ?string $venue, int $limit): Collection
    {
        // Step 150: the national-league batch import never enters the last-N windows (window = ANY competition otherwise).
        return FootballMatch::notNationalImport()->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $kickoff)
            ->where(function ($q) use ($teamId, $venue): void {
                if ($venue === 'home') {
                    $q->where('home_team_id', $teamId);
                } elseif ($venue === 'away') {
                    $q->where('away_team_id', $teamId);
                } else {
                    $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
                }
            })
            ->orderByDesc('kickoff_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'home_team_id', 'away_team_id']);
    }

    /** @return array{0: float|null, 1: float|null, 2: float|null, 3: float|null, 4: int} SoT for, SoT against, shots for, shots against, contributing matches */
    private static function average(Collection $window, int $teamId, Collection $stats): array
    {
        $tf = $ta = $sf = $sa = 0;
        $n = 0;
        foreach ($window as $m) {
            $s = $stats->get($m->id);
            if (! self::complete($s)) {
                continue;
            }
            $isHome = (int) $m->home_team_id === $teamId;
            $tf += (int) ($isHome ? $s->home_shots_on_target : $s->away_shots_on_target);
            $ta += (int) ($isHome ? $s->away_shots_on_target : $s->home_shots_on_target);
            $sf += (int) ($isHome ? $s->home_shots : $s->away_shots);
            $sa += (int) ($isHome ? $s->away_shots : $s->home_shots);
            $n++;
        }

        return $n === 0 ? [null, null, null, null, 0] : [$tf / $n, $ta / $n, $sf / $n, $sa / $n, $n];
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
            $home += (int) $s->home_shots_on_target;
            $away += (int) $s->away_shots_on_target;
            $n++;
        }

        return $n === 0 ? [null, null, 0] : [$home / $n, $away / $n, $n];
    }
}
