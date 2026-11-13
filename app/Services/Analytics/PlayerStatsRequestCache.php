<?php

namespace App\Services\Analytics;

use App\Models\MatchPlayerStatistic;
use Illuminate\Support\Collection;

/**
 * Request-scoped reuse of match_player_statistics reads.
 *
 * PlayerRecentLoadCalculator, TeamAgeProfileCalculator and
 * TeamStarterContinuityCalculator are each called by the Match page and again
 * by PreMatchFeatureAggregator (once per prediction), issuing byte-identical
 * queries. This holder returns the rows already loaded for an identical query.
 *
 * Safety:
 *  - Opt-in: inactive by default (tests, commands, queues behave exactly as
 *    before). MatchController enables it around buildPreMatchData() and
 *    flushes it in a finally block.
 *  - The key is query kind + team_id + the exact ordered match_id list, i.e.
 *    the full SQL and bindings. Different teams, windows or filters never share.
 *  - Registered as a scoped binding: never persists across requests.
 *  - No formula or filtering is changed; callers receive the same rows.
 */
class PlayerStatsRequestCache
{
    /** Columns shared by PlayerRecentLoadCalculator and TeamAgeProfileCalculator. */
    public const KIND_MINUTES = 'minutes';

    /** Starter rows (games_substitute = false) for TeamStarterContinuityCalculator. */
    public const KIND_STARTERS = 'starters';

    private bool $active = false;

    /** @var array<string, Collection> */
    private array $rows = [];

    public function enable(): void
    {
        $this->active = true;
    }

    public function flush(): void
    {
        $this->active = false;
        $this->rows   = [];
    }

    /**
     * @param  Collection<int, int>  $matchIds  ids exactly as bound in the query
     */
    public function minutesRows(int $teamId, Collection $matchIds): Collection
    {
        return $this->remember(self::KIND_MINUTES, $teamId, $matchIds, fn () =>
            MatchPlayerStatistic::whereIn('match_id', $matchIds)
                ->where('team_id', $teamId)
                ->get(['player_id', 'match_id', 'games_minutes', 'games_substitute'])
        );
    }

    /**
     * @param  Collection<int, int>  $matchIds
     */
    public function starterRows(int $teamId, Collection $matchIds): Collection
    {
        return $this->remember(self::KIND_STARTERS, $teamId, $matchIds, fn () =>
            MatchPlayerStatistic::whereIn('match_id', $matchIds)
                ->where('team_id', $teamId)
                ->where('games_substitute', false)
                ->get(['player_id', 'match_id'])
        );
    }

    private function remember(string $kind, int $teamId, Collection $matchIds, \Closure $load): Collection
    {
        if (! $this->active) {
            return $load();
        }

        $key = $kind . '|' . $teamId . '|' . $matchIds->implode(',');

        return $this->rows[$key] ??= $load();
    }
}
