<?php

namespace App\Services\Matches;

/**
 * "Il nostro insight" (display only, never a betting suggestion): one headline about the 1X2 prediction plus at most
 * MAX_SIGNALS short signals picked from every statistic the match page already computes.
 *
 * Thresholds come from the read-only audit of 2026-12-19 (713 finished 2026/27 matches of the 5 core leagues, values as of
 * kick-off): a signal fires only when the value is in the most extreme ~20% of matches AND the audit showed that matches
 * past that threshold really went that way more often. Indicators that showed no effect on the result (rest days, number of
 * absentees, head-to-head) are only reported as NEUTRAL facts, with low priority and no "so ..." wording.
 *
 * Pure: arrays in, array out. Any missing input simply produces no signal (fail-closed).
 *
 * Input context (every key optional except home/away/x12):
 *   home, away: team names; x12: [home, draw, away] probabilities;
 *   over25, btts: goal-market probabilities;
 *   families: [corner|sot|fouls|yellows => expected total];
 *   form: [home|away => points in the last 5, only with 5 matches];
 *   away_venue_wins: wins of the away team in its last 5 away matches (only with 5);
 *   absences: [home|away => [out => int, suspended => int]] (certified pre-match snapshot only);
 *   h2h: [n, over, btts] counted on the most recent meetings;
 *   schedule: [home|away => [rest_days => ?int, m14 => ?int]].
 *
 * @return array{headline: string, signals: list<array{key: string, cat: string, tone: string, text: string, go: string, href: string, strength: float}>}
 */
final class MatchInsightBuilder
{
    public const MAX_SIGNALS = 4;

    // headline: gap between the most likely outcome and the second one
    public const GAP_NET = 0.40;
    public const GAP_CLEAR = 0.25;
    public const GAP_BALANCED = 0.10;

    // goals (Over 2.5 probability): p80 / p90 and p20 / p10 of the audit
    public const MANY_GOALS = 0.65;
    public const MANY_GOALS_P90 = 0.68;
    public const FEW_GOALS = 0.52;
    public const FEW_GOALS_P10 = 0.50;
    public const BTTS_HIGH = 0.63;

    /** family => [p10, p20, p50 (typical), p80, p90, high fires, low fires] (expected totals per match). */
    public const FAMILY = [
        'corner'  => [9.23, 9.34, 9.6, 9.9, 10.1, true, false],
        'sot'     => [8.33, 8.55, 9.1, 9.7, 10.2, true, false],
        'fouls'   => [20.9, 21.7, 23.1, 24.8, 26.0, true, true],
        'yellows' => [3.44, 3.54, 3.8, 4.1, 4.38, true, true],
    ];

    public const GOOD_FORM = 12;
    public const BAD_FORM = 3;

    // neutral facts
    public const MANY_ABSENT = 4;
    public const H2H_MIN = 4;
    public const BUSY_14_DAYS = 4;
    public const SHORT_REST = 3;

    private const FAMILY_TEXT = [
        'corner'  => ['Partita da molti calci d\'angolo', 'calci d\'angolo', 'Partita da pochi calci d\'angolo'],
        'sot'     => ['Partita da molti tiri in porta', 'tiri in porta', 'Partita da pochi tiri in porta'],
        'fouls'   => ['Partita molto fallosa', 'falli', 'Partita poco fallosa'],
        'yellows' => ['Partita da molti cartellini gialli', 'gialli', 'Partita da pochi cartellini gialli'],
    ];

    public static function build(array $ctx): array
    {
        $home = (string) $ctx['home'];
        $away = (string) $ctx['away'];
        $signals = [];

        // goals
        $over = $ctx['over25'] ?? null;
        if ($over !== null) {
            if ($over >= self::MANY_GOALS) {
                $both = ($ctx['btts'] ?? 0) >= self::BTTS_HIGH ? ', con buone possibilità che segnino entrambe' : '';
                $signals[] = self::signal('goals', 'gol', 'up', 'Ci aspettiamo diversi gol: ' . self::pct($over) . ' di probabilità di almeno 3 gol' . $both . '.',
                    'analisi', '#fam-goal', 1 + ($over - self::MANY_GOALS) / (self::MANY_GOALS_P90 - self::MANY_GOALS));
            } elseif ($over <= self::FEW_GOALS) {
                $signals[] = self::signal('goals', 'gol', 'down', 'Partita da pochi gol: almeno 3 gol solo con il ' . self::pct($over) . ' di probabilità.',
                    'analisi', '#fam-goal', 1 + (self::FEW_GOALS - $over) / (self::FEW_GOALS - self::FEW_GOALS_P10));
            }
        }

        // corner / shots on target / fouls / yellows: expected total vs a typical match
        foreach (self::FAMILY as $k => [$p10, $p20, $p50, $p80, $p90, $hi, $lo]) {
            $v = $ctx['families'][$k] ?? null;
            if ($v === null) { continue; }
            [$highText, $unit, $lowText] = self::FAMILY_TEXT[$k];
            $tail = ': ne stimiamo ' . self::dec($v) . ' (in una partita tipica sono circa ' . self::dec($p50) . ').';
            if ($hi && $v >= $p80) {
                $signals[] = self::signal($k, $k, 'up', $highText . $tail, 'analisi', '#fam-' . $k, 1 + ($v - $p80) / ($p90 - $p80));
            } elseif ($lo && $v <= $p20) {
                $signals[] = self::signal($k, $k, 'down', $lowText . $tail, 'analisi', '#fam-' . $k, 1 + ($p20 - $v) / ($p20 - $p10));
            }
        }

        // form (one signal for both teams)
        $fh = $ctx['form']['home'] ?? null;
        $fa = $ctx['form']['away'] ?? null;
        $parts = [];
        $bad = [];
        $strength = 0.0;
        foreach ([[$home, $fh], [$away, $fa]] as [$name, $pts]) {
            if ($pts === null) { continue; }
            if ($pts >= self::GOOD_FORM) {
                $parts[] = $name . ' arriva in ottima forma (' . $pts . ' punti nelle ultime 5)';
                $strength = max($strength, 1 + ($pts - self::GOOD_FORM) / 3);
            } elseif ($pts <= self::BAD_FORM) {
                $parts[] = $name . ' attraversa un momento difficile (' . $pts . ' ' . ($pts === 1 ? 'punto' : 'punti') . ' nelle ultime 5)';
                $bad[] = $name . ' ' . $pts . ' ' . ($pts === 1 ? 'punto' : 'punti');
                $strength = max($strength, 1 + (self::BAD_FORM - $pts) / 3);
            }
        }
        if (count($bad) === 2) {
            $parts = ['Entrambe attraversano un momento difficile: ' . implode(', ', $bad) . ' nelle ultime 5'];
        }
        if ($parts !== []) {
            $signals[] = self::signal('form', 'forma', 'info', implode(', mentre ', $parts) . '.', 'confronto', '#pane-confronto', $strength);
        }

        // away side that never wins away
        if (($ctx['away_venue_wins'] ?? null) === 0) {
            $signals[] = self::signal('venue', 'casa', 'down', $away . ' non ha vinto nessuna delle ultime 5 partite in trasferta.', 'confronto', '#pane-confronto', 1.2);
        }

        // ── neutral facts (no "so ...": the audit found no effect on the result) ─────────────────────────────────────
        $absent = [];
        foreach (['home' => $home, 'away' => $away] as $side => $name) {
            $a = $ctx['absences'][$side] ?? null;
            if ($a === null) { continue; }
            $out = (int) ($a['out'] ?? 0);
            $susp = (int) ($a['suspended'] ?? 0);
            if ($out >= self::MANY_ABSENT || $susp > 0) {
                $absent[] = [$out, $name . ' senza ' . $out . ' ' . ($out === 1 ? 'giocatore' : 'giocatori')
                    . ($susp > 0 ? ', tra cui ' . $susp . ' ' . ($susp === 1 ? 'squalificato' : 'squalificati') : '')];
            }
        }
        if ($absent !== []) {
            usort($absent, fn ($x, $y) => $y[0] <=> $x[0]);
            $signals[] = self::signal('absences', 'assenze', 'info', implode('; ', array_column($absent, 1)) . '.', 'analisi', '#rb-side-absences', 0.5);
        }

        $h = $ctx['h2h'] ?? null;
        if ($h !== null && (int) $h['n'] >= self::H2H_MIN) {
            $n = (int) $h['n'];
            $text = match (true) {
                (int) $h['over'] === $n => 'Negli ultimi ' . $n . ' precedenti si sono sempre segnati almeno 3 gol.',
                (int) $h['over'] === 0 => 'Negli ultimi ' . $n . ' precedenti non si sono mai segnati più di 2 gol.',
                (int) $h['btts'] === $n => 'Negli ultimi ' . $n . ' precedenti hanno sempre segnato entrambe le squadre.',
                default => null,
            };
            if ($text !== null) {
                $signals[] = self::signal('h2h', 'precedenti', 'info', $text, 'analisi', '#side-h2h', 0.4);
            }
        }

        $busy = [];
        foreach (['home' => $home, 'away' => $away] as $side => $name) {
            $s = $ctx['schedule'][$side] ?? null;
            if ($s === null) { continue; }
            if (($s['m14'] ?? 0) >= self::BUSY_14_DAYS) {
                $busy[] = $name . ': ' . self::ordinal((int) $s['m14'] + 1) . ' partita in 15 giorni';
            } elseif (($s['rest_days'] ?? null) !== null && $s['rest_days'] <= self::SHORT_REST) {
                $busy[] = $name . ' ha giocato solo ' . $s['rest_days'] . ' ' . ($s['rest_days'] === 1 ? 'giorno' : 'giorni') . ' fa';
            }
        }
        if ($busy !== []) {
            $signals[] = self::signal('schedule', 'calendario', 'info', implode('; ', $busy) . '.', 'confronto', '#pane-confronto', 0.3);
        }

        // strongest first, one per category (the builder emits one per category already), at most MAX_SIGNALS
        usort($signals, fn ($x, $y) => $y['strength'] <=> $x['strength']);

        return ['headline' => self::headline($home, $away, $ctx['x12']), 'signals' => array_slice($signals, 0, self::MAX_SIGNALS)];
    }

    private static function headline(string $home, string $away, array $x12): string
    {
        $p = ['home' => (float) $x12['home'], 'draw' => (float) $x12['draw'], 'away' => (float) $x12['away']];
        arsort($p);
        $top = array_key_first($p);
        $vals = array_values($p);
        $gap = $vals[0] - $vals[1];

        if ($top === 'draw') {
            return 'Partita molto equilibrata: il pareggio è l\'esito più probabile (' . self::pct($p['draw']) . ').';
        }
        $fav = $top === 'home' ? $home : $away;
        $other = $top === 'home' ? $away : $home;

        return match (true) {
            $gap >= self::GAP_NET => $fav . ' è nettamente favorito: ' . self::pct($p[$top]) . ' di probabilità di vittoria.',
            $gap >= self::GAP_CLEAR => $fav . ' parte favorito (' . self::pct($p[$top]) . '), ma ' . $other . ' ha comunque le sue possibilità.',
            $gap > self::GAP_BALANCED => $fav . ' è leggermente favorito: partita aperta.',
            default => 'Partita equilibrata: le due squadre hanno possibilità simili di vincere.',
        };
    }

    private static function signal(string $key, string $cat, string $tone, string $text, string $go, string $href, float $strength): array
    {
        return ['key' => $key, 'cat' => $cat, 'tone' => $tone, 'text' => $text, 'go' => $go, 'href' => $href, 'strength' => round($strength, 4)];
    }

    private static function pct(float $p): string
    {
        return number_format($p * 100, 0, ',', '') . '%';
    }

    private static function dec(float $v): string
    {
        return number_format($v, 1, ',', '');
    }

    private static function ordinal(int $n): string
    {
        return [4 => 'quarta', 5 => 'quinta', 6 => 'sesta', 7 => 'settima'][$n] ?? $n . 'ª';
    }
}
