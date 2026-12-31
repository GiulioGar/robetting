<?php

namespace App\Services\Matches;

/**
 * The insight box while "Statistiche Dettagliate" is open: a comment on the numbers of that tab (display only, never a betting
 * suggestion and never a forecast: it only says what happened so far).
 *
 * A signal fires when a team is among the most extreme ~20% of the 96 teams of the five core leagues (distribution measured on
 * 2026-12-31, season 2026/27). One signal per topic, the strongest team wins the topic; missing input = no signal.
 *
 * Input: the $matchDetails array of MatchController::buildPreMatchData() plus the average number of starters kept.
 */
final class MatchStatsInsightBuilder
{
    public const MAX_SIGNALS = 4;

    /** Differences between the two teams that make the headline. */
    public const POSSESSION_GAP = 6.0;
    public const XG_GAP = 0.35;

    /** Goals needed before talking about when a team scores or concedes. */
    public const MIN_GOALS = 10;

    /**
     * @param  array<string, mixed>  $details
     * @param  array{home: ?float, away: ?float}  $startersKept
     * @return array{headline: string, signals: list<array<string, mixed>>}|null
     */
    public static function build(string $home, string $away, array $details, array $startersKept = ['home' => null, 'away' => null]): ?array
    {
        $names = ['home' => $home, 'away' => $away];
        $style = [];
        foreach ($details['style'] ?? [] as $group) {
            foreach ($group['rows'] as $row) {
                $style[$row['key']] = $row;
            }
        }
        [$headline, $xgUsed] = self::headline($names, $style);

        $signals = [];
        $add = function (string $topic, string $cat, string $tone, string $text, string $section, float $strength) use (&$signals): void {
            if (! isset($signals[$topic]) || $strength > $signals[$topic]['strength']) {
                $signals[$topic] = ['key' => 'stats-' . $topic, 'cat' => $cat, 'tone' => $tone, 'text' => $text, 'go' => 'dettagli', 'href' => '#' . $section,
                    'strength' => round(min(3.0, $strength), 4)];
            }
        };

        foreach ($names as $side => $name) {
            self::timing($add, $name, $details['timing'][$side] ?? null);
            self::people($add, $name, $details['leaders'][$side] ?? null, $details['players'] ?? [], $details['timing'][$side] ?? null);

            $load = $details['workload'][$side] ?? null;
            if ($load !== null && $load['level'] <= 2) {
                $add('rest', 'calendario', 'down', $name . ' arriva ' . mb_strtolower($load['label']) . ': ' . mb_strtolower($load['reason']) . '.', 'dt-rest', $load['level'] === 1 ? 2.6 : 1.8);
            }

            $kept = $startersKept[$side] ?? null;
            if ($kept !== null && $kept <= 7.5) {
                $add('lineup', 'forma', 'info', $name . ' cambia spesso formazione: in media ' . self::dec(11 - $kept) . ' titolari diversi da una partita all\'altra.', 'dt-lineup', 1 + (7.5 - $kept) / 2);
            }

            $v = fn (string $k): ?float => isset($style[$k]) ? (float) $style[$k][$side] : null;
            if (($x = $v('save_rate')) !== null) {
                if ($x >= 74.3) {
                    $add('keeper', 'keeper', 'up', $name . ' ha un portiere in gran forma: para il ' . self::dec($x, 0) . '% dei tiri in porta (di solito il 68%).', 'dt-style', 1 + ($x - 74.3) / 3);
                } elseif ($x <= 63.2) {
                    $add('keeper', 'keeper', 'down', $name . ' para poco: il ' . self::dec($x, 0) . '% dei tiri in porta (di solito il 68%).', 'dt-style', 1 + (63.2 - $x) / 2.5);
                }
            }
            if (($x = $v('xg_against')) !== null && $x >= 1.89) {
                $add('chances-against', 'sot', 'down', $name . ' concede molte occasioni: ' . self::dec($x, 2) . ' gol attesi subiti a partita (di solito 1,6).', 'dt-style', 1 + ($x - 1.89) / 0.19);
            }
            if (! $xgUsed && ($x = $v('xg')) !== null) {
                if ($x >= 1.91) {
                    $add('chances', 'gol', 'up', $name . ' crea molte occasioni: ' . self::dec($x, 2) . ' gol attesi a partita (di solito 1,5).', 'dt-style', 1 + ($x - 1.91) / 0.23);
                } elseif ($x <= 1.21) {
                    $add('chances', 'gol', 'down', $name . ' crea poco: ' . self::dec($x, 2) . ' gol attesi a partita (di solito 1,5).', 'dt-style', 1 + (1.21 - $x) / 0.12);
                }
            }
            if (($x = $v('dribbles')) !== null && $x >= 8.3) {
                $add('dribbles', 'forma', 'up', $name . ' punta spesso l\'uomo: ' . self::dec($x) . ' dribbling riusciti a partita (di solito 7).', 'dt-style', 0.8 + ($x - 8.3) / 1.2);
            }
            if (($x = $v('tackles')) !== null && $x >= 17.7) {
                $add('tackles', 'fouls', 'info', $name . ' lotta su ogni pallone: ' . self::dec($x) . ' contrasti a partita (di solito 16).', 'dt-style', 0.7 + ($x - 17.7) / 0.8);
            }
        }

        $signals = array_values($signals);
        usort($signals, fn ($a, $b) => $b['strength'] <=> $a['strength']);
        $signals = array_slice($signals, 0, self::MAX_SIGNALS);
        if ($headline === null && $signals === []) {
            return null;
        }

        return ['headline' => $headline ?? 'Ecco cosa raccontano le statistiche di questa stagione.', 'signals' => $signals];
    }

    /** @return array{0: ?string, 1: bool}  text, and whether it already quotes the expected goals */
    private static function headline(array $names, array $style): array
    {
        $lead = function (string $key, float $gap) use ($style): ?string {
            if (! isset($style[$key])) {
                return null;
            }
            $d = $style[$key]['home'] - $style[$key]['away'];

            return abs($d) >= $gap ? ($d > 0 ? 'home' : 'away') : null;
        };
        if (! isset($style['possession']) && ! isset($style['xg'])) {
            return [null, false];
        }
        $versus = function (string $key, string $side, int $dec, string $unit) use ($style): string {
            return self::dec((float) $style[$key][$side], $dec) . $unit . ' contro ' . self::dec((float) $style[$key][$side === 'home' ? 'away' : 'home'], $dec) . $unit;
        };
        $ball = $lead('possession', self::POSSESSION_GAP);
        $xg = $lead('xg', self::XG_GAP);

        return match (true) {
            $ball !== null && $ball === $xg => [$names[$ball] . ' tiene di più il pallone (' . $versus('possession', $ball, 0, '%') . ') e crea più occasioni (' . $versus('xg', $xg, 2, '') . ' gol attesi).', true],
            $ball !== null && $xg !== null  => [$names[$ball] . ' tiene di più il pallone, ma ' . $names[$xg] . ' crea più occasioni (' . $versus('xg', $xg, 2, '') . ' gol attesi).', true],
            $ball !== null => [$names[$ball] . ' tiene di più il pallone: ' . $versus('possession', $ball, 0, '%') . ' di possesso medio.', false],
            $xg !== null   => [$names[$xg] . ' crea più occasioni: ' . $versus('xg', $xg, 2, '') . ' gol attesi a partita.', true],
            default        => ['Nel gioco le due squadre si somigliano: possesso e occasioni create sono molto vicini.', false],
        };
    }

    private static function timing(callable $add, string $name, ?array $t): void
    {
        if ($t === null) {
            return;
        }
        $for = array_sum($t['for']);
        $against = array_sum($t['against']);
        if ($against >= self::MIN_GOALS && ($share = $t['against'][5] / $against) >= 0.30) {
            $add('late-against', 'calendario', 'down', $name . ' soffre nel finale: ' . $t['against'][5] . ' dei ' . $against . ' gol subiti sono arrivati dopo il 75° minuto.', 'dt-timing', 1.2 + ($share - 0.30) / 0.04);
        }
        if ($for >= self::MIN_GOALS && ($share = $t['for'][5] / $for) >= 0.32) {
            $add('late-for', 'gol', 'up', $name . ' colpisce nel finale: ' . $t['for'][5] . ' dei ' . $for . ' gol segnati sono arrivati dopo il 75° minuto.', 'dt-timing', 1.2 + ($share - 0.32) / 0.05);
        }
        $share = $t['first'] / $t['matches'];
        if ($t['matches'] >= 8 && $share >= 0.59) {
            $add('first', 'forma', 'up', $name . ' parte forte: ha segnato per prima in ' . $t['first'] . ' partite su ' . $t['matches'] . '.', 'dt-timing', 1 + ($share - 0.59) / 0.10);
        } elseif ($t['matches'] >= 8 && $share <= 0.33) {
            $times = $t['first'] === 0 ? 'non ha mai segnato per prima in ' . $t['matches'] . ' partite'
                : 'ha segnato per prima solo in ' . $t['first'] . ' ' . ($t['first'] === 1 ? 'partita' : 'partite') . ' su ' . $t['matches'];
            $add('first', 'forma', 'down', $name . ' parte spesso in salita: ' . $times . '.', 'dt-timing', 1 + (0.33 - $share) / 0.05);
        }
    }

    private static function people(callable $add, string $name, ?array $leaders, array $players, ?array $timing): void
    {
        if ($leaders === null) {
            return;
        }
        $who = fn (int $id): string => (string) ($players[$id]['name'] ?? '');
        $isOut = fn (?array $x): bool => $x !== null && ($players[$x['player_id']]['absent'] ?? false) && $who($x['player_id']) !== '';
        $scorers = [];
        foreach ($leaders['categories'] as $c) {
            if ($c['key'] === 'goals') {
                $scorers = $c['top'];
            }
        }
        $best = $scorers[0] ?? null;
        // A top scorer is one player with at least 3 goals, not one of several with the same number.
        if ($best !== null && ($best['value'] < 3 || ($scorers[1]['value'] ?? 0) === $best['value'])) {
            $best = null;
        }
        $rated = $leaders['rated'][0] ?? null;
        if ($isOut($best)) {
            $add('key-absent', 'assenze', 'down', $name . ' deve fare a meno di ' . $who($best['player_id']) . ', il suo miglior marcatore (' . $best['value'] . ' gol).', 'disponibilita-rosa', 2.9);
        } elseif ($isOut($rated)) {
            $add('key-absent', 'assenze', 'down', $name . ' deve fare a meno di ' . $who($rated['player_id']) . ', il giocatore con il voto medio più alto (' . self::dec($rated['rating'], 2) . ').', 'disponibilita-rosa', 2.8);
        } elseif ($best !== null && $timing !== null && $best['value'] >= 5 && $who($best['player_id']) !== '') {
            $goals = array_sum($timing['for']);
            if ($goals >= self::MIN_GOALS && $best['value'] <= $goals && ($share = $best['value'] / $goals) >= 0.33) {
                $add('scorer', 'gol', 'info', $who($best['player_id']) . ' è l\'uomo gol di ' . $name . ': ' . $best['value'] . ' reti in questa stagione.', 'dt-leaders', 1 + ($share - 0.33) / 0.08);
            }
        }
    }

    private static function dec(float $v, int $decimals = 1): string
    {
        return number_format($v, $decimals, ',', '');
    }
}
