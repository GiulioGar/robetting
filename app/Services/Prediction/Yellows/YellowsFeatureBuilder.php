<?php

namespace App\Services\Prediction\Yellows;

use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Services\Matches\PreferredMatchStatisticResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pre-match YELLOW CARDS features (model C), defined exactly as tools/scripts/yellows_v1_experiment.py (Steps 113-118), rule "new":
 *  - every match gets a yellow STATE (recorded / inferred_zero / disputed / missing, see classify()); only recorded and inferred_zero (read as 0-0) are valid
 *    yellow observations, in the windows AND in the competition-season means. The original database values are never touched.
 *  - last N (5, 10) finished matches of each team in ANY competition, strictly before the kickoff; the window is cut BEFORE filtering. Per window: yellows
 *    received (yf), yellows received by the opponents in the team's previous matches = provoked (ya), valid-match count (ny); fouls committed (ff) / suffered
 *    (fa) over the window matches with fouls of BOTH teams. Averages are null when no match of the window is valid.
 *  - competition-season mean of home / away yellows over earlier valid matches and their number.
 * Keys follow yellows_experiment.FEATS_C: {h|a}_{yf5,ya5,ny5,yf10,ya10,ny10} + lg_home, lg_away, lg_n + {h|a}_{ff5,fa5,ff10,fa10}.
 * The evidence of every match involved (statistics, events, player statistics) is fetched in a handful of batched queries (no per-match queries).
 */
final class YellowsFeatureBuilder
{
    public const WINDOWS = [5, 10];
    public const STATES = ['recorded', 'inferred_zero', 'disputed', 'missing'];
    private const CHUNK = 500;

    /** @return array<string, float|int|null> */
    public static function forMatch(FootballMatch $match): array
    {
        return self::build($match)['features'];
    }

    /**
     * @return array{features: array<string, float|int|null>, meta: array<string, mixed>}
     */
    public static function build(FootballMatch $match): array
    {
        $kickoff = $match->kickoff_at;
        $windows = [
            'h' => self::lastMatches((int) $match->home_team_id, $kickoff, max(self::WINDOWS)),
            'a' => self::lastMatches((int) $match->away_team_id, $kickoff, max(self::WINDOWS)),
        ];
        $leagueIds = FootballMatch::where('competition_id', $match->competition_id)
            ->where('season_id', $match->season_id)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $kickoff)
            ->pluck('id');

        $ids = $windows['h']->pluck('id')->merge($windows['a']->pluck('id'))->merge($leagueIds)->unique()->values();
        $evidence = self::evidence($ids);

        $f = [];
        $meta = ['teams' => []];
        foreach (['h' => (int) $match->home_team_id, 'a' => (int) $match->away_team_id] as $side => $teamId) {
            $last = $windows[$side];
            foreach (self::WINDOWS as $n) {
                $slice = $last->take($n);
                [$f["{$side}_yf{$n}"], $f["{$side}_ya{$n}"], $f["{$side}_ny{$n}"]] = self::yellowAverage($slice, $teamId, $evidence);
                [$f["{$side}_ff{$n}"], $f["{$side}_fa{$n}"], $foulsN] = self::foulsAverage($slice, $teamId, $evidence);
                $meta['teams'][$side]["fouls_matches_{$n}"] = $foulsN;
                $meta['teams'][$side]["excluded_{$n}"] = [
                    'disputed' => $slice->filter(fn ($m) => ($evidence[$m->id]['state'] ?? 'missing') === 'disputed')->count(),
                    'missing' => $slice->filter(fn ($m) => ($evidence[$m->id]['state'] ?? 'missing') === 'missing')->count(),
                ];
            }
        }

        $home = $away = 0;
        $n = 0;
        foreach ($leagueIds as $id) {
            $v = self::yellowValue($evidence[$id] ?? null);
            if ($v === null) {
                continue;
            }
            $home += $v[0];
            $away += $v[1];
            $n++;
        }
        $f['lg_home'] = $n === 0 ? null : $home / $n;
        $f['lg_away'] = $n === 0 ? null : $away / $n;
        $f['lg_n'] = $n;

        return ['features' => $f, 'meta' => $meta];
    }

    /**
     * Yellow state of each match id, from the original values and the evidence in the database.
     *
     * @param  iterable<int>  $matchIds
     * @return array<int, string> match id => state
     */
    public static function statesForMatchIds(iterable $matchIds): array
    {
        return array_map(fn (array $e) => $e['state'], self::evidence(collect($matchIds)->unique()->values()));
    }

    /**
     * State rule, identical to yellows_v1_experiment.classify().
     *
     * @param  array{hy: ?int, ay: ?int, fouls_ok: bool, raw_present: bool, raw_null_home: bool, raw_null_away: bool, events_fetched: bool, n_events: int, yel_player: int, pl_rows: int, pl_yellow: int}  $e
     */
    public static function classify(array $e): string
    {
        $hy = $e['hy'];
        $ay = $e['ay'];
        if ($hy !== null && $ay !== null) {
            $total = $hy + $ay;
            if ($e['events_fetched'] && $total === 0 && $e['yel_player'] >= 1) {
                return 'disputed';
            }
            if ($total === 0 && $e['pl_rows'] > 0 && $e['pl_yellow'] > 0) {
                return 'disputed';
            }
            if ($e['events_fetched'] && $e['yel_player'] > $total) {
                return 'disputed';
            }

            return 'recorded';
        }
        if ($hy === null && $ay === null
            && $e['raw_present'] && $e['raw_null_home'] && $e['raw_null_away'] && $e['fouls_ok']
            && $e['events_fetched'] && $e['n_events'] > 0 && $e['yel_player'] === 0
            && ($e['pl_rows'] === 0 || $e['pl_yellow'] === 0)) {
            return 'inferred_zero';
        }

        return 'missing';
    }

    /** @return array{0: int, 1: int}|null valid yellow observation (home, away) of a match, or null (disputed / missing / unknown) */
    private static function yellowValue(?array $e): ?array
    {
        if ($e === null) {
            return null;
        }

        return match ($e['state']) {
            'recorded' => [(int) $e['hy'], (int) $e['ay']],
            'inferred_zero' => [0, 0],
            default => null,
        };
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

    /**
     * Evidence + state of every match id (batched: matches, preferred statistics, events aggregate, player-statistics aggregate).
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private static function evidence(Collection $ids): array
    {
        $out = [];
        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $chunk = $chunk->values();
            $fetched = FootballMatch::whereIn('id', $chunk)->pluck('events_fetched_at', 'id');
            $stats = PreferredMatchStatisticResolver::forMatchIds($chunk);
            $events = DB::table('match_events')->whereIn('match_id', $chunk)->groupBy('match_id')
                ->selectRaw("match_id, COUNT(*) AS n, SUM(CASE WHEN event_type = 'yellow_card' AND player_external_id IS NOT NULL AND player_external_id <> '' THEN 1 ELSE 0 END) AS yp")
                ->get()->keyBy('match_id');
            $players = DB::table('match_player_statistics')->whereIn('match_id', $chunk)->groupBy('match_id')
                ->selectRaw('match_id, COUNT(*) AS n, SUM(cards_yellow) AS y')->get()->keyBy('match_id');

            foreach ($chunk as $id) {
                /** @var MatchStatistic|null $s */
                $s = $stats->get($id);
                $raw = $s?->raw_stats;
                $e = [
                    'hy' => $s?->home_yellow_cards !== null ? (int) $s->home_yellow_cards : null,
                    'ay' => $s?->away_yellow_cards !== null ? (int) $s->away_yellow_cards : null,
                    'hf' => $s?->home_fouls !== null ? (int) $s->home_fouls : null,
                    'af' => $s?->away_fouls !== null ? (int) $s->away_fouls : null,
                    'raw_present' => $raw !== null,
                    'raw_null_home' => is_array($raw) && is_array($raw['home'] ?? null) && array_key_exists('Yellow Cards', $raw['home']) && $raw['home']['Yellow Cards'] === null,
                    'raw_null_away' => is_array($raw) && is_array($raw['away'] ?? null) && array_key_exists('Yellow Cards', $raw['away']) && $raw['away']['Yellow Cards'] === null,
                    'events_fetched' => $fetched->get($id) !== null,
                    'n_events' => (int) ($events->get($id)->n ?? 0),
                    'yel_player' => (int) ($events->get($id)->yp ?? 0),
                    'pl_rows' => (int) ($players->get($id)->n ?? 0),
                    'pl_yellow' => (int) ($players->get($id)->y ?? 0),
                ];
                $e['fouls_ok'] = $e['hf'] !== null && $e['af'] !== null;
                $e['state'] = self::classify($e);
                $out[(int) $id] = $e;
            }
        }

        return $out;
    }

    /** @return array{0: float|null, 1: float|null, 2: int} yellows received, yellows provoked (received by the opponents), valid matches */
    private static function yellowAverage(Collection $window, int $teamId, array $evidence): array
    {
        $yf = $ya = 0;
        $n = 0;
        foreach ($window as $m) {
            $v = self::yellowValue($evidence[$m->id] ?? null);
            if ($v === null) {
                continue;
            }
            $isHome = (int) $m->home_team_id === $teamId;
            $yf += $isHome ? $v[0] : $v[1];
            $ya += $isHome ? $v[1] : $v[0];
            $n++;
        }

        return $n === 0 ? [null, null, 0] : [$yf / $n, $ya / $n, $n];
    }

    /** @return array{0: float|null, 1: float|null, 2: int} fouls committed, fouls suffered, matches with fouls of both teams */
    private static function foulsAverage(Collection $window, int $teamId, array $evidence): array
    {
        $ff = $fa = 0;
        $n = 0;
        foreach ($window as $m) {
            $e = $evidence[$m->id] ?? null;
            if ($e === null || ! $e['fouls_ok']) {
                continue;
            }
            $isHome = (int) $m->home_team_id === $teamId;
            $ff += $isHome ? $e['hf'] : $e['af'];
            $fa += $isHome ? $e['af'] : $e['hf'];
            $n++;
        }

        return $n === 0 ? [null, null, 0] : [$ff / $n, $fa / $n, $n];
    }
}
