<?php

namespace App\Services\Matches;

use App\Models\MatchPlayerStatistic;
use App\Services\Analytics\TeamEloCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Plain-language readings for "Statistiche Dettagliate" (display only: nothing here feeds a prediction).
 *
 * The thresholds are descriptive, not a validated model. They were set on the real distribution of the five core leagues
 * between September and December 2026, so that each level describes a recognisable share of the teams.
 */
class MatchDetailsBuilder
{
    /** Below this number of matches with data (either team) an average is not shown. */
    private const MIN_MATCHES = 3;

    /** Fewer rated teams than this and "x-th strongest of the competition" means nothing. */
    private const MIN_RATED_TEAMS = 6;

    /**
     * How tired a team arrives, from TeamScheduleLoadCalculator output. Level 4 = rested ... 1 = very tired.
     *
     * @return array{level: int, label: string, reason: string}|null  null = no previous match
     */
    public static function workload(array $load): ?array
    {
        $rest = $load['rest_days'];
        if ($rest === null) {
            return null;
        }
        $m14 = (int) $load['matches_last_14_days'];
        $m30 = (int) $load['matches_last_30_days'];
        $score = ($rest <= 2 ? 3 : ($rest === 3 ? 2 : ($rest === 4 ? 1 : 0)))
            + ($m14 >= 4 ? 2 : ($m14 === 3 ? 1 : 0))
            + ($m30 >= 7 ? 2 : ($m30 === 6 ? 1 : 0));
        [$level, $label] = match (true) {
            $score === 0 => [4, 'Riposata'],
            $score <= 2  => [3, 'Carico normale'],
            $score <= 4  => [2, 'Affaticata'],
            default      => [1, 'Molto affaticata'],
        };
        $reason = ($rest === 0 ? 'Ha giocato meno di un giorno fa' : ($rest === 1 ? '1 giorno di riposo' : $rest . ' giorni di riposo')) . ' e '
            . ($m14 === 0 ? 'nessuna partita' : ($m14 === 1 ? '1 partita' : $m14 . ' partite')) . ' nelle ultime 2 settimane';

        return ['level' => $level, 'label' => $label, 'reason' => $reason];
    }

    /**
     * Importance of a player, from the share of minutes played when available.
     *
     * @return array{key: string, label: string, weight: int}
     */
    public static function playerRole(?float $share): array
    {
        return match (true) {
            $share === null => ['key' => 'na', 'label' => 'Non valutabile', 'weight' => 0],
            $share >= 0.75  => ['key' => 'fixed', 'label' => 'Presenza fissa', 'weight' => 3],
            $share >= 0.50  => ['key' => 'starter', 'label' => 'Titolare', 'weight' => 2],
            $share >= 0.25  => ['key' => 'rotation', 'label' => 'Rotazione', 'weight' => 1],
            $share > 0      => ['key' => 'reserve', 'label' => 'Riserva', 'weight' => 0],
            default         => ['key' => 'unused', 'label' => 'Mai impiegato', 'weight' => 0],
        };
    }

    /**
     * Overall weight of a team's absences.
     *
     * @param  list<array{key: string, weight: int}>  $roles
     * @return array{level: int, label: string}  level 0-3
     */
    public static function absenceWeight(array $roles): array
    {
        $sum = array_sum(array_column($roles, 'weight'));
        if ($sum === 0 && $roles !== [] && ! array_filter($roles, fn ($r) => $r['key'] !== 'na')) {
            return ['level' => 0, 'label' => 'Peso non valutabile'];
        }

        return match (true) {
            $sum === 0 => ['level' => 0, 'label' => 'Nessuna assenza importante'],
            $sum <= 2  => ['level' => 1, 'label' => 'Assenze leggere'],
            $sum <= 5  => ['level' => 2, 'label' => 'Assenze importanti'],
            default    => ['level' => 3, 'label' => 'Assenze pesanti'],
        };
    }

    /** @return array{level: int, label: string}|null  level 3 = almost always the same eleven */
    public static function stability(?float $startersKept): ?array
    {
        return match (true) {
            $startersKept === null => null,
            $startersKept >= 9.75  => ['level' => 3, 'label' => 'Formazione quasi fissa'],
            $startersKept >= 8.5   => ['level' => 2, 'label' => 'Qualche cambio'],
            default                => ['level' => 1, 'label' => 'Molti cambi'],
        };
    }

    /**
     * Where the two teams stand among the teams of the same competition, by rating before the kickoff.
     *
     * @param  array<int, float>  $ratings  every rated team, TeamEloCalculator::calculateRatingsBefore()
     * @param  iterable<int>  $leagueTeamIds
     * @return array<string, mixed>|null  null = one of the two teams is not rated, or too few teams to compare
     */
    public static function strength(array $ratings, iterable $leagueTeamIds, int $homeId, int $awayId): ?array
    {
        if (! isset($ratings[$homeId], $ratings[$awayId])) {
            return null;
        }
        $league = [];
        foreach ($leagueTeamIds as $id) {
            if (isset($ratings[(int) $id])) {
                $league[(int) $id] = $ratings[(int) $id];
            }
        }
        $league[$homeId] = $ratings[$homeId];
        $league[$awayId] = $ratings[$awayId];
        $n = count($league);
        $min = min($league);
        $span = max($league) - $min;
        if ($n < self::MIN_RATED_TEAMS || $span <= 0) {
            return null;
        }
        $position = fn (float $elo): float => round(max(0, min(100, ($elo - $min) / $span * 100)), 1);
        arsort($league);
        $sorted = array_values($league);
        $side = function (int $id) use ($league, $position, $n): array {
            $rank = 1 + count(array_filter($league, fn ($r) => $r > $league[$id]));
            [$level, $label] = match (true) {
                $rank / $n <= 0.15 => [5, 'Di vertice'],
                $rank / $n <= 0.40 => [4, 'Forte'],
                $rank / $n <= 0.60 => [3, 'Nella media'],
                $rank / $n <= 0.85 => [2, 'Sotto la media'],
                default            => [1, 'Tra le più deboli'],
            };

            return ['rank' => $rank, 'level' => $level, 'label' => $label, 'position' => $position($league[$id])];
        };

        return [
            'teams'  => $n,
            'ticks'  => array_map($position, $sorted),
            'strong' => $sorted[(int) floor($n / 3) - 1],   // the top third starts here
            'weak'   => $sorted[$n - (int) floor($n / 3)],  // the bottom third starts here
            'home'   => $side($homeId),
            'away'   => $side($awayId),
        ];
    }

    /**
     * Difficulty of the latest opponents, on the scale of strength().
     *
     * @param  list<array<string, mixed>>  $rows  MatchController::matchRows(), oldest first
     * @param  array<int, array{home_elo: float, away_elo: float}>  $eloByMatch  ratings before each match
     * @return array{label: string, level: int, matches: list<array<string, mixed>>}|null
     */
    public static function opponents(array $rows, array $eloByMatch, ?array $strength): ?array
    {
        if ($strength === null) {
            return null;
        }
        $out = [];
        foreach (array_reverse($rows) as $row) {
            $elo = $eloByMatch[$row['match_id']] ?? null;
            if ($elo === null) {
                continue;
            }
            $opp = (float) ($row['venue'] === 'C' ? $elo['away_elo'] : $elo['home_elo']);
            $out[] = $row + ['difficulty' => $opp >= $strength['strong'] ? 3 : ($opp <= $strength['weak'] ? 1 : 2)];
        }
        if (count($out) < self::MIN_MATCHES) {
            return null;
        }
        // From the difficulties shown one by one, so the summary never contradicts them.
        $mean = array_sum(array_column($out, 'difficulty')) / count($out);
        [$level, $label] = $mean >= 2.3 ? [3, 'Più difficili della media'] : ($mean <= 1.7 ? [1, 'Più facili della media'] : [2, 'Nella media']);

        return ['label' => $label, 'level' => $level, 'matches' => $out];
    }

    /**
     * The eleven players who started most in the team's last 5 matches with player data, plus the changes from match to match.
     *
     * @param  Collection<int, int>  $matchIds  finished matches of the team, newest first
     * @return array{matches: int, positions: array<int, string>, lines: array<string, list<array{player_id: int, starts: int}>>, changes: array<int, ?int>}
     */
    public static function usualEleven(int $teamId, Collection $matchIds): array
    {
        $recent = $matchIds->take(15)->values();
        $rows = $recent->isEmpty() ? collect() : MatchPlayerStatistic::whereIn('match_id', $recent)->where('team_id', $teamId)
            ->get(['match_id', 'player_id', 'games_minutes', 'games_substitute', 'games_position']);
        $withData = $rows->pluck('match_id')->unique()->flip();
        $last5 = $recent->filter(fn ($id) => $withData->has($id))->take(5)->values();
        $rows = $rows->whereIn('match_id', $last5->all());

        $positions = [];
        $players = [];
        foreach ($rows->groupBy('player_id') as $playerId => $own) {
            $starts = $own->where('games_substitute', false);
            $position = ($starts->isNotEmpty() ? $starts : $own)->pluck('games_position')->filter()->countBy()->sortDesc()->keys()->first();
            if ($position !== null) {
                $positions[(int) $playerId] = (string) $position;
            }
            if ($starts->isNotEmpty() && $position !== null) {
                $players[] = ['player_id' => (int) $playerId, 'starts' => $starts->count(), 'position' => (string) $position, 'minutes' => (int) $own->sum('games_minutes')];
            }
        }
        usort($players, fn ($a, $b) => [$b['starts'], $b['minutes'], $a['player_id']] <=> [$a['starts'], $a['minutes'], $b['player_id']]);
        $keepers = array_slice(array_values(array_filter($players, fn ($p) => $p['position'] === 'G')), 0, 1);
        $outfield = array_slice(array_values(array_filter($players, fn ($p) => $p['position'] !== 'G')), 0, 10);
        $lines = [];
        if (count($keepers) + count($outfield) === 11) {
            foreach (['F', 'M', 'D', 'G'] as $line) {
                foreach (array_merge($keepers, $outfield) as $p) {
                    if ($p['position'] === $line) {
                        $lines[$line][] = ['player_id' => $p['player_id'], 'starts' => $p['starts']];
                    }
                }
            }
        }

        // Changes: only between two matches whose starting eleven is complete.
        $xi = [];
        foreach ($last5 as $id) {
            $ids = $rows->where('match_id', $id)->where('games_substitute', false)->pluck('player_id')->all();
            $xi[$id] = count($ids) === 11 ? $ids : null;
        }
        $changes = [];
        foreach ($last5 as $i => $id) {
            $previous = $xi[$last5[$i + 1] ?? 0] ?? null;
            $changes[$id] = $xi[$id] !== null && $previous !== null ? count(array_diff($xi[$id], $previous)) : null;
        }

        return ['matches' => $last5->count(), 'positions' => $positions, 'lines' => $lines, 'changes' => $changes];
    }

    /**
     * Short names ("S. McTominay") used by the official line-ups of the two teams, keyed by API-Football player id.
     *
     * @param  list<int>  $teamIds
     * @return array<string, string>
     */
    public static function shortNames(array $teamIds, Collection $matchIds, Collection $externalIds): array
    {
        if ($matchIds->isEmpty() || $externalIds->isEmpty()) {
            return [];
        }

        return DB::table('match_lineups as l')->join('match_lineup_players as p', 'p.match_lineup_id', '=', 'l.id')
            ->whereIn('l.team_id', $teamIds)->whereIn('l.match_id', $matchIds)
            ->whereIn('p.player_external_id', $externalIds->map(fn ($id) => (string) $id)->values())
            ->orderBy('p.id')->pluck('p.player_name', 'p.player_external_id')
            // The provider stores some names HTML-encoded (N&apos;Diaye).
            ->map(fn ($name) => html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5))->all();
    }

    /**
     * Playing style: the season averages that "Analisi Match" and "Confronto Squadre" do not show.
     *
     * @param  Collection<int, mixed>  $statistics  preferred match statistics keyed by match id
     * @return list<array{key: string, title: string, rows: list<array<string, mixed>>}>  only metrics available for both teams
     */
    public static function style(int $homeId, Collection $homeMatches, int $awayId, Collection $awayMatches, Collection $statistics): array
    {
        $values = ['home' => self::styleValues($homeId, $homeMatches, $statistics), 'away' => self::styleValues($awayId, $awayMatches, $statistics)];
        $groups = [
            ['possession', 'Possesso e passaggi', [
                ['possession', 'Possesso palla', '%'], ['passes', 'Passaggi', ''], ['pass_accuracy', 'Passaggi riusciti', '%'],
            ]],
            ['attack', 'Attacco', [
                ['xg', 'Gol attesi (xG)', '2'], ['inside', 'Tiri da dentro l\'area', '1'], ['key_passes', 'Passaggi che portano al tiro', '1'],
                ['dribbles', 'Dribbling riusciti', '1'], ['offsides', 'Fuorigioco', '1'],
            ]],
            ['defence', 'Difesa', [
                ['xg_against', 'Gol attesi concessi (xG)', '2'], ['tackles', 'Contrasti', '1'], ['interceptions', 'Palloni intercettati', '1'],
                ['blocks', 'Tiri respinti', '1'], ['duels', 'Duelli vinti', '%'],
            ]],
            ['keeper', 'Portiere', [
                ['saves', 'Parate', '1'], ['save_rate', 'Tiri in porta parati', '%'],
            ]],
        ];
        $out = [];
        foreach ($groups as [$key, $title, $metrics]) {
            $rows = [];
            foreach ($metrics as [$metric, $label, $format]) {
                $h = $values['home'][$metric];
                $a = $values['away'][$metric];
                if ($h['value'] === null || $a['value'] === null || min($h['n'], $a['n']) < self::MIN_MATCHES) {
                    continue;
                }
                $rows[] = ['key' => $metric, 'label' => $label, 'format' => $format, 'home' => $h['value'], 'away' => $a['value'],
                    'home_n' => $h['n'], 'away_n' => $a['n'],
                    // Told to the reader when the average covers clearly fewer matches than those played.
                    'partial' => $h['n'] < 0.7 * $homeMatches->count() || $a['n'] < 0.7 * $awayMatches->count()];
            }
            if ($rows !== []) {
                $out[] = ['key' => $key, 'title' => $title, 'rows' => $rows];
            }
        }

        return $out;
    }

    /** @return array<string, array{value: ?float, n: int}> */
    private static function styleValues(int $teamId, Collection $matches, Collection $statistics): array
    {
        $players = $matches->isEmpty() ? collect() : MatchPlayerStatistic::whereIn('match_id', $matches->pluck('id'))->where('team_id', $teamId)
            ->groupBy('match_id')
            // An empty count means zero for this provider; a match without duels at all has no detailed player data.
            ->havingRaw('SUM(duels_total) > 0')
            ->selectRaw('match_id, COALESCE(SUM(passes_key),0) key_passes, COALESCE(SUM(dribbles_success),0) dribbles, COALESCE(SUM(tackles_total),0) tackles,'
                . ' COALESCE(SUM(tackles_interceptions),0) interceptions, COALESCE(SUM(tackles_blocks),0) blocks, SUM(duels_total) duels_total, COALESCE(SUM(duels_won),0) duels_won')
            ->get();

        $team = [];
        foreach ($matches as $m) {
            $s = $statistics->get($m->id);
            if ($s === null) {
                continue;
            }
            [$own, $opp] = (int) $m->home_team_id === $teamId ? ['home', 'away'] : ['away', 'home'];
            $team[] = [
                'possession' => $s->{$own . '_possession'}, 'passes' => $s->{$own . '_passes_total'}, 'passes_ok' => $s->{$own . '_passes_accurate'},
                'xg' => $s->{$own . '_expected_goals'}, 'xg_against' => $s->{$opp . '_expected_goals'}, 'inside' => $s->{$own . '_shots_insidebox'},
                'offsides' => $s->{$own . '_offsides'}, 'saves' => $s->{$own . '_goalkeeper_saves'},
                'conceded' => (int) ($own === 'home' ? $m->away_score_ft : $m->home_score_ft),
            ];
        }
        $team = collect($team);
        $avg = function (Collection $rows, string $key): array {
            $v = $rows->pluck($key)->filter(fn ($x) => $x !== null);

            return ['value' => $v->isEmpty() ? null : (float) $v->avg(), 'n' => $v->count()];
        };
        $rate = function (Collection $rows, callable $part, callable $total): array {
            $sum = $rows->sum($total);

            return ['value' => $sum > 0 ? $rows->sum($part) / $sum * 100 : null, 'n' => $rows->count()];
        };
        $passes = $team->filter(fn ($r) => $r['passes'] !== null && $r['passes_ok'] !== null);
        $saves = $team->filter(fn ($r) => $r['saves'] !== null);
        $out = [
            'pass_accuracy' => $rate($passes, fn ($r) => $r['passes_ok'], fn ($r) => $r['passes']),
            'save_rate'     => $rate($saves, fn ($r) => $r['saves'], fn ($r) => $r['saves'] + $r['conceded']),
            'duels'         => $rate($players, fn ($r) => $r->duels_won, fn ($r) => $r->duels_total),
        ];
        foreach (['possession', 'passes', 'xg', 'xg_against', 'inside', 'offsides', 'saves'] as $k) {
            $out[$k] = $avg($team, $k);
        }
        foreach (['key_passes', 'dribbles', 'tackles', 'interceptions', 'blocks'] as $k) {
            $out[$k] = $avg($players, $k);
        }

        return $out;
    }

    /** Rating of a team in the given map, or the starting value. */
    public static function ratingOf(array $ratings, int $teamId): float
    {
        return (float) ($ratings[$teamId] ?? TeamEloCalculator::INITIAL_ELO);
    }
}
