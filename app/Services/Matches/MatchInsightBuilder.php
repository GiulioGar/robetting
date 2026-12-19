<?php

namespace App\Services\Matches;

/**
 * "Il nostro insight" of the Match page: two or three plain-language sentences built ONLY from numbers the page already shows
 * (1X2 and GOAL probabilities of the same public prediction, recent form). Pure: arrays in, sentences out; no DB, no wording
 * that suggests a bet. Thresholds are fixed and documented here so the text never says more than the numbers.
 *
 *   favourite   gap = top win probability - other win probability:  >= 0.15 "favorito", >= 0.06 "leggermente favorito", else balanced;
 *               a draw that is the single most probable outcome is always "equilibrata".
 *   goals       P(Over 2.5) >= 0.60 "molti gol", <= 0.40 "pochi gol", else "numero di gol nella media"; BTTS >= 0.60 / <= 0.40 adds a clause.
 *   form        last-5 points (0-15) >= 12 "in ottima forma", <= 4 "in un momento difficile" (only with 5 valid matches).
 */
final class MatchInsightBuilder
{
    public const STRONG_GAP = 0.15;
    public const SLIGHT_GAP = 0.06;
    public const MANY_GOALS = 0.60;
    public const FEW_GOALS = 0.40;
    public const GOOD_FORM = 12;
    public const BAD_FORM = 4;

    /**
     * @param  array{home: float, draw: float, away: float}  $x12
     * @param  array{over25?: ?float, btts?: ?float}  $goals
     * @param  array{home?: ?array{available: bool, points: ?int, matches: int}, away?: ?array{available: bool, points: ?int, matches: int}}  $form
     * @return list<string>
     */
    public static function build(string $home, string $away, array $x12, array $goals = [], array $form = []): array
    {
        $out = [self::outcome($home, $away, (float) $x12['home'], (float) $x12['draw'], (float) $x12['away'])];

        $goalLine = self::goals($goals['over25'] ?? null, $goals['btts'] ?? null);
        if ($goalLine !== null) {
            $out[] = $goalLine;
        }

        $formLine = self::form($home, $away, $form['home'] ?? null, $form['away'] ?? null);
        if ($formLine !== null) {
            $out[] = $formLine;
        }

        return $out;
    }

    private static function outcome(string $home, string $away, float $h, float $d, float $a): string
    {
        if ($d > $h && $d > $a) {
            return 'Partita molto equilibrata: il pareggio è l\'esito più probabile.';
        }
        $gap = abs($h - $a);
        $fav = $h >= $a ? $home : $away;
        $other = $h >= $a ? $away : $home;

        return match (true) {
            $gap >= self::STRONG_GAP => "{$fav} parte favorito, ma {$other} ha comunque le sue possibilità.",
            $gap >= self::SLIGHT_GAP => "{$fav} è leggermente favorito: partita aperta.",
            default => 'Partita equilibrata: le due squadre hanno possibilità simili di vincere.',
        };
    }

    private static function goals(?float $over25, ?float $btts): ?string
    {
        if ($over25 === null) {
            return null;
        }
        $base = match (true) {
            $over25 >= self::MANY_GOALS => 'Ci aspettiamo una partita con diversi gol',
            $over25 <= self::FEW_GOALS => 'Ci aspettiamo una partita con pochi gol',
            default => 'Il numero di gol atteso è nella media',
        };
        $clause = match (true) {
            $btts === null => '',
            $btts >= self::MANY_GOALS => ' e che segnino entrambe le squadre',
            $btts <= self::FEW_GOALS => ', con almeno una delle due squadre che potrebbe non segnare',
            default => '',
        };

        return $base . $clause . '.';
    }

    /** @param  ?array{available: bool, points: ?int, matches: int}  $h */
    private static function form(string $home, string $away, ?array $h, ?array $a): ?string
    {
        $state = function (?array $f): ?string {
            if ($f === null || ! ($f['available'] ?? false) || ($f['points'] ?? null) === null || (int) ($f['matches'] ?? 0) < 5) {
                return null;
            }
            return match (true) {
                (int) $f['points'] >= self::GOOD_FORM => 'in ottima forma',
                (int) $f['points'] <= self::BAD_FORM => 'in un momento difficile',
                default => null,
            };
        };
        $sh = $state($h);
        $sa = $state($a);
        if ($sh !== null && $sh === $sa) {
            return "Entrambe le squadre arrivano {$sh}.";
        }
        $parts = [];
        if ($sh !== null) {
            $parts[] = "{$home} arriva {$sh} ({$h['points']} punti nelle ultime 5)";
        }
        if ($sa !== null) {
            $parts[] = "{$away} arriva {$sa} ({$a['points']} punti nelle ultime 5)";
        }

        return $parts === [] ? null : implode(', mentre ', $parts) . '.';
    }
}
