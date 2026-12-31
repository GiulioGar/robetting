<?php

namespace App\Services\Matches;

use App\Models\MatchEvent;
use App\Models\MatchPlayerStatistic;
use Illuminate\Support\Collection;

/**
 * Numbers behind the "Grafici" tab (display only, nothing here feeds a prediction): goals against expected goals, the map of the
 * competition, where the shots come from and the average ratings of the usual eleven.
 *
 * Thresholds measured on 2026-12-31 on the five core leagues, season 2026/27.
 */
final class MatchChartsBuilder
{
    /** Fewer matches than this and a season average says little. */
    public const MIN_MATCHES = 5;

    /** Teams needed to draw the map of a competition. */
    public const MIN_TEAMS = 8;

    /** Share of shots from inside the box: extreme ~20% of the 96 teams on each side. */
    public const INSIDE_HIGH = 69.0;
    public const INSIDE_LOW = 61.0;

    /** Last five ratings against the earlier ones: about one player in five on each side. */
    public const TREND = 0.3;
    public const TREND_WINDOW = 5;

    private const ATTACK = [-2 => 'Molto sprecona', -1 => 'Sprecona', 0 => 'Nella norma', 1 => 'Concreta', 2 => 'Molto concreta'];
    private const DEFENCE = [-2 => 'Paga molto caro', -1 => 'Paga caro', 0 => 'Nella norma', 1 => 'Resiste bene', 2 => 'Resiste molto bene'];

    /**
     * Goals against expected goals, scored and conceded. Own goals are left out: expected goals do not contain them.
     *
     * @param  Collection<int, mixed>  $matches  finished matches of the team
     * @param  Collection<int, mixed>  $statistics  keyed by match id
     * @return array<string, mixed>|null  null = fewer than MIN_MATCHES matches with expected goals of both teams
     */
    public static function finishing(int $teamId, Collection $matches, Collection $statistics): ?array
    {
        $own = self::ownGoals($matches->pluck('id'));
        $n = $for = $against = 0;
        $xgFor = $xgAgainst = 0.0;
        foreach ($matches as $m) {
            $s = $statistics->get($m->id);
            if ($s === null || $s->home_expected_goals === null || $s->away_expected_goals === null) {
                continue;
            }
            [$us, $them, $opponentId] = (int) $m->home_team_id === $teamId ? ['home', 'away', (int) $m->away_team_id] : ['away', 'home', (int) $m->home_team_id];
            $n++;
            $for += self::goals($m, $us, $teamId, $own);
            $against += self::goals($m, $them, $opponentId, $own);
            $xgFor += (float) $s->{$us . '_expected_goals'};
            $xgAgainst += (float) $s->{$them . '_expected_goals'};
        }
        if ($n < self::MIN_MATCHES || $xgFor <= 0 || $xgAgainst <= 0) {
            return null;
        }
        $attack = self::level($for, $xgFor);
        $defence = -self::level($against, $xgAgainst);

        return [
            'matches' => $n, 'total' => $matches->count(),
            'attack'  => ['goals' => $for, 'xg' => round($xgFor, 1), 'level' => $attack, 'label' => self::ATTACK[$attack]],
            'defence' => ['goals' => $against, 'xg' => round($xgAgainst, 1), 'level' => $defence, 'label' => self::DEFENCE[$defence]],
        ];
    }

    /**
     * How far the goals are from the expected ones, in units of the normal random swing (square root of the expected goals), so that
     * a short season needs a proportionally larger gap before the team gets a label.
     */
    public static function level(int $goals, float $xg): int
    {
        $z = ($goals - $xg) / sqrt($xg);

        return match (true) {
            $z >= 2 => 2, $z >= 1 => 1, $z <= -2 => -2, $z <= -1 => -1, default => 0,
        };
    }

    /**
     * Every team of the competition by chances created (x) and conceded (y), per match.
     *
     * @return array<string, mixed>|null  null when one of the two teams or too many others have no expected goals
     */
    public static function leagueMap(Collection $matches, Collection $statistics, int $homeId, int $awayId): ?array
    {
        $sum = [];
        foreach ($matches as $m) {
            $s = $statistics->get($m->id);
            if ($s === null || $s->home_expected_goals === null || $s->away_expected_goals === null) {
                continue;
            }
            $h = (float) $s->home_expected_goals;
            $a = (float) $s->away_expected_goals;
            foreach ([[(int) $m->home_team_id, $h, $a], [(int) $m->away_team_id, $a, $h]] as [$id, $for, $against]) {
                $sum[$id] ??= [0, 0.0, 0.0];
                $sum[$id] = [$sum[$id][0] + 1, $sum[$id][1] + $for, $sum[$id][2] + $against];
            }
        }
        $sum = array_filter($sum, fn ($t) => $t[0] >= self::MIN_MATCHES);
        if (count($sum) < self::MIN_TEAMS || ! isset($sum[$homeId], $sum[$awayId])) {
            return null;
        }
        $for = array_map(fn ($t) => $t[1] / $t[0], $sum);
        $against = array_map(fn ($t) => $t[2] / $t[0], $sum);
        $avgFor = array_sum($for) / count($for);
        $avgAgainst = array_sum($against) / count($against);
        // A margin keeps the crests inside the plot and off the corner labels. Up = concedes less.
        $scale = fn (float $v, array $all, int $edge): float => max($all) > min($all) ? $edge + ($v - min($all)) / (max($all) - min($all)) * (100 - 2 * $edge) : 50.0;
        $teams = [];
        foreach (array_keys($sum) as $id) {
            $teams[$id] = [
                'team_id' => $id, 'for' => $for[$id], 'against' => $against[$id],
                'x' => $scale($for[$id], $for, 8), 'y' => 100 - $scale($against[$id], $against, 15),
                'rank_for' => 1 + count(array_filter($for, fn ($v) => $v > $for[$id])),
                'rank_against' => 1 + count(array_filter($against, fn ($v) => $v < $against[$id])),
                'label' => ($for[$id] >= $avgFor ? 'Crea più della media' : 'Crea meno della media')
                    . (($for[$id] >= $avgFor) === ($against[$id] <= $avgAgainst) ? ' e ' : ', ma ')
                    . ($against[$id] <= $avgAgainst ? 'concede poco' : 'concede tanto'),
            ];
        }

        return ['teams' => $teams, 'home' => $teams[$homeId], 'away' => $teams[$awayId], 'avg_x' => $scale($avgFor, $for, 8), 'avg_y' => 100 - $scale($avgAgainst, $against, 15)];
    }

    /** Shots from inside and outside the box, and how many shots a goal takes. */
    public static function shotZones(int $teamId, Collection $matches, Collection $statistics): ?array
    {
        $own = self::ownGoals($matches->pluck('id'));
        $n = $inside = $outside = $goals = 0;
        foreach ($matches as $m) {
            $s = $statistics->get($m->id);
            $us = (int) $m->home_team_id === $teamId ? 'home' : 'away';
            if ($s === null || $s->{$us . '_shots_insidebox'} === null || $s->{$us . '_shots_outsidebox'} === null) {
                continue;
            }
            $n++;
            $inside += (int) $s->{$us . '_shots_insidebox'};
            $outside += (int) $s->{$us . '_shots_outsidebox'};
            $goals += self::goals($m, $us, $teamId, $own);
        }
        $shots = $inside + $outside;
        if ($n < self::MIN_MATCHES || $shots === 0) {
            return null;
        }
        $share = $inside / $shots * 100;

        return [
            'matches' => $n, 'share' => $share, 'inside' => $inside / $n, 'outside' => $outside / $n,
            'shots_per_goal' => $goals > 0 ? $shots / $goals : null,
            'label' => match (true) {
                $share >= self::INSIDE_HIGH => 'Cerca il tiro da vicino',
                $share <= self::INSIDE_LOW => 'Prova spesso da lontano',
                default => 'Mescola tiri da vicino e da lontano',
            },
        ];
    }

    /**
     * Average rating of some players in the team's matches, and how the last five compare with the earlier ones.
     *
     * @param  Collection<int, mixed>  $matches
     * @param  list<int>  $playerIds
     * @return array<int, array{rating: float, rated: int, recent: ?float, trend: ?string}>  keyed by player id; no rating = no entry
     */
    public static function ratings(int $teamId, Collection $matches, array $playerIds): array
    {
        if ($matches->isEmpty() || $playerIds === []) {
            return [];
        }
        $when = $matches->pluck('kickoff_at', 'id');
        // A rating of 0 means "not rated" for this provider.
        $rows = MatchPlayerStatistic::whereIn('match_id', $matches->pluck('id'))->where('team_id', $teamId)->whereIn('player_id', $playerIds)
            ->where('games_minutes', '>', 0)->where('games_rating', '>', 0)->get(['match_id', 'player_id', 'games_rating'])
            ->unique(fn ($r) => $r->match_id . '-' . $r->player_id)
            ->sortBy(fn ($r) => $when[$r->match_id]);
        $out = [];
        foreach ($rows->groupBy('player_id') as $id => $own) {
            $values = $own->map(fn ($r) => (float) $r->games_rating)->values();
            $recent = $trend = null;
            if ($values->count() >= self::TREND_WINDOW + 3) {
                $recent = (float) $values->slice(-self::TREND_WINDOW)->avg();
                $change = round($recent - (float) $values->slice(0, -self::TREND_WINDOW)->avg(), 4);
                $trend = $change >= self::TREND ? 'up' : ($change <= -self::TREND ? 'down' : null);
            }
            $out[(int) $id] = ['rating' => (float) $values->avg(), 'rated' => $values->count(), 'recent' => $recent, 'trend' => $trend];
        }

        return $out;
    }

    /** @return array<string, int>  "match-team" => own goals credited to that team in regulation time */
    private static function ownGoals(Collection $matchIds): array
    {
        return $matchIds->isEmpty() ? [] : MatchEvent::whereIn('match_id', $matchIds)->where('event_type', 'own_goal')->whereBetween('minute', [1, 90])
            ->get(['match_id', 'team_id'])->countBy(fn ($e) => $e->match_id . '-' . $e->team_id)->all();
    }

    private static function goals(object $m, string $side, int $teamId, array $ownGoals): int
    {
        // The provider credits an own goal to the team that benefits from it.
        return max(0, (int) $m->{$side . '_score_ft'} - ($ownGoals[$m->id . '-' . $teamId] ?? 0));
    }
}
