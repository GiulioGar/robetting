<?php

namespace App\Services\Prediction;

use InvalidArgumentException;

/**
 * Results-only 1X2 model for one league. Pure (arrays in, arrays out): no DB, no config, no market data.
 *
 *   goals_home ~ Pois(exp(mu + home + att_h - def_a)),  goals_away ~ Pois(exp(mu + att_a - def_h)), independent.
 *
 * Penalised maximum likelihood (Newton): `ridge` shrinks attack and defence towards the league average, so a team with few or no
 * matches gets an average strength. The caller is responsible for passing only matches played BEFORE the predicted one.
 */
final class NationalResultsModel
{
    private const MAX_ITERATIONS = 30;
    private const TOLERANCE = 1e-8;
    private const FREE_PENALTY = 1e-6;   // mu and home advantage are practically unpenalised (only keeps the system solvable)
    private const MAX_GOALS = 12;

    /**
     * @param  array<int, float>  $attack   team id => attack (log scale)
     * @param  array<int, float>  $defence  team id => defence (log scale, higher = concedes less)
     * @param  array<int, int>    $played   team id => training matches
     */
    private function __construct(
        public readonly float $mu,
        public readonly float $home,
        public readonly array $attack,
        public readonly array $defence,
        public readonly array $played,
        public readonly int $matchCount,
    ) {
    }

    /** @param iterable<array{home: int, away: int, home_goals: int, away_goals: int}> $matches */
    public static function fit(iterable $matches, float $ridge): self
    {
        if ($ridge <= 0) {
            throw new InvalidArgumentException('ridge must be positive');
        }
        $index = $played = $obs = [];
        $count = 0;
        foreach ($matches as $m) {
            foreach ([$m['home'], $m['away']] as $team) {
                $index[$team] ??= count($index);
                $played[$team] = ($played[$team] ?? 0) + 1;
            }
            $obs[] = [$m['home'], $m['away'], 1, (int) $m['home_goals']];
            $obs[] = [$m['away'], $m['home'], 0, (int) $m['away_goals']];
            $count++;
        }
        if ($count === 0) {
            throw new InvalidArgumentException('no training matches');
        }

        // Parameter vector: [mu, home, att_0..att_n-1, def_0..def_n-1]. Every observation touches at most four of them.
        $n = count($index);
        $size = 2 + 2 * $n;
        $b = array_fill(0, $size, 0.0);
        for ($it = 0; $it < self::MAX_ITERATIONS; $it++) {
            $hessian = array_fill(0, $size, array_fill(0, $size, 0.0));
            $gradient = [];
            for ($i = 0; $i < $size; $i++) {
                $penalty = $i < 2 ? self::FREE_PENALTY : $ridge;
                $hessian[$i][$i] = $penalty;
                $gradient[$i] = -$penalty * $b[$i];
            }
            foreach ($obs as [$for, $against, $isHome, $goals]) {
                $x = [0 => 1.0, 2 + $index[$for] => 1.0, 2 + $n + $index[$against] => -1.0];
                if ($isHome === 1) {
                    $x[1] = 1.0;
                }
                $eta = 0.0;
                foreach ($x as $i => $v) {
                    $eta += $v * $b[$i];
                }
                $rate = exp(max(-4.0, min(2.5, $eta)));
                foreach ($x as $i => $v) {
                    $gradient[$i] += $v * ($goals - $rate);
                    foreach ($x as $j => $w) {
                        $hessian[$i][$j] += $v * $w * $rate;
                    }
                }
            }
            $step = self::solve($hessian, $gradient);
            $largest = 0.0;
            foreach ($step as $i => $s) {
                $b[$i] += $s;
                $largest = max($largest, abs($s));
            }
            if ($largest < self::TOLERANCE) {
                break;
            }
        }

        $attack = $defence = [];
        foreach ($index as $team => $k) {
            $attack[$team] = $b[2 + $k];
            $defence[$team] = $b[2 + $n + $k];
        }

        return new self($b[0], $b[1], $attack, $defence, $played, $count);
    }

    /**
     * @return array{lambda_home: float, lambda_away: float, p1: float, px: float, p2: float, home_matches: int, away_matches: int}
     */
    public function predict(int $homeTeamId, int $awayTeamId): array
    {
        $lh = exp($this->mu + $this->home + ($this->attack[$homeTeamId] ?? 0.0) - ($this->defence[$awayTeamId] ?? 0.0));
        $la = exp($this->mu + ($this->attack[$awayTeamId] ?? 0.0) - ($this->defence[$homeTeamId] ?? 0.0));

        $pmfH = self::pmf($lh);
        $pmfA = self::pmf($la);
        $p1 = $px = $p2 = 0.0;
        foreach ($pmfH as $h => $ph) {
            foreach ($pmfA as $a => $pa) {
                if ($h > $a) {
                    $p1 += $ph * $pa;
                } elseif ($h === $a) {
                    $px += $ph * $pa;
                } else {
                    $p2 += $ph * $pa;
                }
            }
        }
        $sum = $p1 + $px + $p2;   // tail above MAX_GOALS is redistributed

        return [
            'lambda_home' => $lh, 'lambda_away' => $la,
            'p1' => $p1 / $sum, 'px' => $px / $sum, 'p2' => $p2 / $sum,
            'home_matches' => $this->played[$homeTeamId] ?? 0, 'away_matches' => $this->played[$awayTeamId] ?? 0,
        ];
    }

    /** @return list<float> */
    private static function pmf(float $rate): array
    {
        $p = [exp(-$rate)];
        for ($k = 1; $k <= self::MAX_GOALS; $k++) {
            $p[$k] = $p[$k - 1] * $rate / $k;
        }

        return $p;
    }

    /**
     * Gaussian elimination without pivoting: the matrix is symmetric positive definite thanks to the penalty.
     *
     * @param  list<list<float>>  $m
     * @param  list<float>  $v
     * @return list<float>
     */
    private static function solve(array $m, array $v): array
    {
        $n = count($v);
        for ($i = 0; $i < $n; $i++) {
            for ($r = $i + 1; $r < $n; $r++) {
                $f = $m[$r][$i] / $m[$i][$i];
                if ($f === 0.0) {
                    continue;
                }
                for ($c = $i; $c < $n; $c++) {
                    $m[$r][$c] -= $f * $m[$i][$c];
                }
                $v[$r] -= $f * $v[$i];
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $s = $v[$i];
            for ($c = $i + 1; $c < $n; $c++) {
                $s -= $m[$i][$c] * $x[$c];
            }
            $x[$i] = $s / $m[$i][$i];
        }

        return $x;
    }
}
