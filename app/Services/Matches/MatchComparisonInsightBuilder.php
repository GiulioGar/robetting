<?php

namespace App\Services\Matches;

/**
 * The insight box while "Confronto Squadre" is open: a comment on the season of the two teams, for ONE scope (all matches or this
 * competition only), so that it always talks about the numbers on screen. Display only: it says what happened, never a forecast.
 *
 * A signal fires when a team is among the most extreme ~20% of the 96 teams of the five core leagues (distribution measured on
 * 2026-12-31, season 2026/27). One signal per topic, the strongest team wins the topic; missing input = no signal.
 *
 * Input: one scope of MatchController::scopeData().
 */
final class MatchComparisonInsightBuilder
{
    public const MAX_SIGNALS = 4;

    /** Fewer matches than this and season numbers say little. */
    public const MIN_MATCHES = 5;

    /** Points-per-match gap between two clearly different seasons / two similar ones. */
    public const CLEAR_GAP = 0.5;
    public const SIMILAR_GAP = 0.2;

    public const STREAK = 4;

    /**
     * @param  array<string, mixed>  $scope
     * @param  ?string  $competition  named in the streak when the scope is one competition only (a cup match may have broken it)
     * @return array{headline: string, signals: list<array<string, mixed>>}|null
     */
    public static function build(string $home, string $away, array $scope, ?string $competition = null): ?array
    {
        $names = ['home' => $home, 'away' => $away];
        $season = $scope['season'];
        if (min($season['home']['summary']['matches_played'], $season['away']['summary']['matches_played']) < self::MIN_MATCHES) {
            return null;
        }
        $key = $scope['key'];
        $signals = [];
        $add = function (string $topic, string $cat, string $tone, string $text, string $section, float $strength) use (&$signals, $key): void {
            if (! isset($signals[$topic]) || $strength > $signals[$topic]['strength']) {
                $signals[$topic] = ['key' => 'compare-' . $topic, 'cat' => $cat, 'tone' => $tone, 'text' => $text, 'go' => 'confronto', 'href' => '#' . $section . '-' . $key,
                    'strength' => round(min(3.0, $strength), 4)];
            }
        };

        foreach ($names as $side => $name) {
            $s = $season[$side]['summary'];
            $t = $season[$side]['technical'] ?? [];
            self::streak($add, $name, $scope['tooltips'][$side]['last10'] ?? [], $key === 'competition' && $competition !== null ? ' in ' . $competition : '');
            self::venue($add, $name, $side, $scope['split'][$side]['summary'] ?? null);

            if ($s['avg_goals_for'] >= 1.93) {
                $add('attack', 'gol', 'up', $name . ' segna tanto: ' . self::dec($s['avg_goals_for']) . ' gol a partita (di solito 1,5).', 'cs-season', 1 + ($s['avg_goals_for'] - 1.93) / 0.38);
            } elseif ($s['avg_goals_for'] <= 1.0) {
                $add('attack', 'gol', 'down', $name . ' segna poco: ' . self::dec($s['avg_goals_for']) . ' gol a partita (di solito 1,5).', 'cs-season', 1 + (1.0 - $s['avg_goals_for']) / 0.11);
            }
            if ($s['avg_goals_against'] <= 1.06) {
                $clean = $s['clean_sheets'] > 0 ? ' e ' . self::matches($s['clean_sheets']) . ' senza subirne' : '';
                $add('defence', 'keeper', 'up', $name . ' ha una difesa solida: ' . self::dec($s['avg_goals_against']) . ' gol subiti a partita' . $clean . '.', 'cs-season', 1 + (1.06 - $s['avg_goals_against']) / 0.13);
            } elseif ($s['avg_goals_against'] >= 2.0) {
                $add('defence', 'keeper', 'down', $name . ' subisce molto: ' . self::dec($s['avg_goals_against']) . ' gol a partita (di solito 1,5).', 'cs-season', 1 + ($s['avg_goals_against'] - 2.0) / 0.14);
            }
            $diff = $t['avg_shot_diff'] ?? null;
            if ($diff !== null && ($diff >= 4.2 || $diff <= -3.5)) {
                $add('shots', 'sot', $diff > 0 ? 'up' : 'down', $name . ' tira ' . ($diff > 0 ? 'molto più' : 'molto meno') . ' degli avversari: ' . self::dec($t['avg_shots_for'], 0) . ' tiri a partita contro '
                    . self::dec($t['avg_shots_against'], 0) . '.', 'cs-season', 0.9 + ($diff > 0 ? ($diff - 4.2) / 1.8 : (-3.5 - $diff) / 2.1));
            }
            $yellow = $t['avg_yellow_cards'] ?? null;
            if ($yellow !== null && $yellow >= 2.3) {
                $add('cards', 'yellows', 'info', $name . ' prende molti cartellini: ' . self::dec($yellow, 1) . ' gialli a partita (di solito 1,9).', 'cs-season', 0.6 + ($yellow - 2.3) / 0.3);
            }
        }
        self::goals($add, $names, $season);

        $signals = array_values($signals);
        usort($signals, fn ($a, $b) => $b['strength'] <=> $a['strength']);

        return ['headline' => self::headline($names, $season), 'signals' => array_slice($signals, 0, self::MAX_SIGNALS)];
    }

    private static function headline(array $names, array $season): string
    {
        $perMatch = fn (string $side): float => $season[$side]['summary']['points'] / $season[$side]['summary']['matches_played'];
        $wins = function (string $side) use ($season): string {
            $s = $season[$side]['summary'];

            return $s['wins'] . ' ' . ($s['wins'] === 1 ? 'vittoria' : 'vittorie') . ' in ' . $s['matches_played'] . ' partite';
        };
        $gap = $perMatch('home') - $perMatch('away');
        $best = $gap >= 0 ? 'home' : 'away';
        $other = $best === 'home' ? 'away' : 'home';

        return match (true) {
            abs($gap) >= self::CLEAR_GAP  => 'Finora ' . $names[$best] . ' ha fatto molto meglio: ' . $wins($best) . ', contro ' . $wins($other) . ' di ' . $names[$other] . '.',
            abs($gap) >= self::SIMILAR_GAP => 'Finora ' . $names[$best] . ' ha fatto un po\' meglio: ' . $wins($best) . ', contro ' . $wins($other) . ' di ' . $names[$other] . '.',
            default                        => 'Due stagioni simili: ' . $wins('home') . ' per ' . $names['home'] . ', ' . $wins('away') . ' per ' . $names['away'] . '.',
        };
    }

    /** @param  list<array<string, mixed>>  $rows  latest matches, oldest first (at most 10) */
    private static function streak(callable $add, string $name, array $rows, string $where): void
    {
        $results = array_reverse(array_column($rows, 'result'));
        $run = function (string $stop) use ($results): int {
            $at = array_search($stop, $results, true);

            return $at === false ? count($results) : $at;
        };
        // The window holds ten matches: a run that fills it may be longer.
        $text = fn (int $n): string => ($n >= 10 ? 'almeno ' : '') . $n . ' partite';
        $noWin = $run('W');
        $noLoss = $run('L');
        if ($noWin >= self::STREAK) {
            $add('streak', 'forma', 'down', $name . ' non vince da ' . $text($noWin) . $where . '.', 'recent-matches', 1.4 + ($noWin - self::STREAK) / 3);
        } elseif ($noLoss >= self::STREAK) {
            $add('streak', 'forma', 'up', $name . ' non perde da ' . $text($noLoss) . $where . '.', 'recent-matches', 1.4 + ($noLoss - self::STREAK) / 3);
        }
    }

    private static function venue(callable $add, string $name, string $side, ?array $s): void
    {
        if ($s === null || $s['matches_played'] < self::MIN_MATCHES) {
            return;
        }
        $where = $side === 'home' ? 'in casa' : 'in trasferta';
        [$low, $high] = $side === 'home' ? [25.0, 62.5] : [12.5, 50.0];
        $pct = $s['wins'] / $s['matches_played'] * 100;
        $won = $s['wins'] === 0 ? 'nessuna vittoria' : $s['wins'] . ' ' . ($s['wins'] === 1 ? 'vittoria' : 'vittorie');
        if ($pct >= $high) {
            $add('venue-' . $side, 'casa', 'up', $name . ' va forte ' . $where . ': ' . $won . ' in ' . $s['matches_played'] . ' partite.', 'cs-venue', 1.1 + ($pct - $high) / 12.5);
        } elseif ($pct <= $low) {
            $add('venue-' . $side, 'casa', 'down', $name . ' fatica ' . $where . ': ' . $won . ' in ' . $s['matches_played'] . ' partite.', 'cs-venue', 1.1 + ($low - $pct) / 12.5);
        }
    }

    /** Matches with many or few goals: stronger when both teams go the same way. */
    private static function goals(callable $add, array $names, array $season): void
    {
        $o = [];
        foreach ($names as $side => $name) {
            $x = $season[$side]['market_trends']['full_time_goals']['over_2_5'] ?? null;
            if ($x === null || $x['percentage'] === null) {
                return;
            }
            $o[$side] = $x;
        }
        $count = fn (string $side): string => $o[$side]['count'] . ' su ' . $o[$side]['total'];
        foreach ([[1, 72.0, 'up', 'molti'], [-1, 42.0, 'down', 'pochi']] as [$sign, $limit, $tone, $word]) {
            $hit = array_keys(array_filter($o, fn ($x) => $sign * ($x['percentage'] - $limit) >= 0));
            if (count($hit) === 2) {
                $add('goals', 'gol', $tone, 'Le partite di entrambe hanno ' . $word . ' gol: almeno 3 in ' . $count('home') . ' per ' . $names['home'] . ' e in ' . $count('away') . ' per ' . $names['away'] . '.', 'cs-trend', 2.2);
            } elseif (count($hit) === 1) {
                $add('goals', 'gol', $tone, 'Nelle partite di ' . $names[$hit[0]] . ' si vedono ' . $word . ' gol: almeno 3 in ' . $count($hit[0]) . '.', 'cs-trend', 1 + abs($o[$hit[0]]['percentage'] - $limit) / 9);
            }
        }
    }

    private static function matches(int $n): string
    {
        return $n . ' ' . ($n === 1 ? 'partita' : 'partite');
    }

    private static function dec(float $v, int $decimals = 2): string
    {
        return number_format($v, $decimals, ',', '');
    }
}
