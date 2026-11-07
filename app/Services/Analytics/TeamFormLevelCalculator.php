<?php

namespace App\Services\Analytics;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Recent-form indicator: points (3/1/0) over a team's last 5 official finished matches, mapped to five levels.
 *
 * Results only — no opponent strength, no Elo. The caller supplies the team's finished matches (any competition,
 * results-only included); this class re-applies the guards so it is safe on any input: status 'finished' with valid
 * FT scores (awarded/walkover excluded), kickoff strictly before the target, last 5 by kickoff.
 *
 * Not available (level null) with fewer than 5 matches, or when the latest of them is more than STALE_DAYS before the target.
 */
class TeamFormLevelCalculator
{
    public const WINDOW = 5;
    public const STALE_DAYS = 60;

    /** @var array<int, array{0: int, 1: string}> min points => level label, descending */
    private const LEVELS = [
        12 => 'Eccellente',
        9  => 'Buona',
        6  => 'Media',
        3  => 'Scarsa',
        0  => 'Disastrosa',
    ];

    /**
     * @param  Collection<int, \App\Models\FootballMatch>  $matches
     * @return array{available: bool, level: string|null, points: int|null, matches: int, reason: string|null}
     */
    public static function calculate(Collection $matches, int $teamId, CarbonInterface $targetKickoff): array
    {
        $window = $matches
            ->filter(static fn ($m) => $m->status === 'finished'
                && $m->home_score_ft !== null && $m->away_score_ft !== null
                && $m->kickoff_at !== null && $m->kickoff_at->lt($targetKickoff)
                && ((int) $m->home_team_id === $teamId || (int) $m->away_team_id === $teamId))
            ->sortBy('kickoff_at')
            ->values()
            ->slice(-self::WINDOW)
            ->values();

        $n = $window->count();
        if ($n < self::WINDOW) {
            return self::unavailable($n, 'insufficient_matches');
        }
        if ($window->last()->kickoff_at->lt($targetKickoff->copy()->subDays(self::STALE_DAYS))) {
            return self::unavailable($n, 'stale');
        }

        $points = $window->sum(static function ($m) use ($teamId): int {
            $isHome  = (int) $m->home_team_id === $teamId;
            $for     = (int) ($isHome ? $m->home_score_ft : $m->away_score_ft);
            $against = (int) ($isHome ? $m->away_score_ft : $m->home_score_ft);

            return $for > $against ? 3 : ($for === $against ? 1 : 0);
        });

        return ['available' => true, 'level' => self::level($points), 'points' => $points, 'matches' => $n, 'reason' => null];
    }

    public static function level(int $points): string
    {
        foreach (self::LEVELS as $min => $label) {
            if ($points >= $min) {
                return $label;
            }
        }

        return 'Disastrosa';
    }

    private static function unavailable(int $n, string $reason): array
    {
        return ['available' => false, 'level' => null, 'points' => null, 'matches' => $n, 'reason' => $reason];
    }
}
