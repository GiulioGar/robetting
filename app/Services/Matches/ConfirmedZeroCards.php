<?php

namespace App\Services\Matches;

use App\Models\FootballMatch;
use App\Models\MatchEvent;
use Illuminate\Support\Collection;

/**
 * API-Football often sends NULL instead of 0 when nobody was booked / sent off, so averages over the non-null matches only are too high.
 * Display helper: a card count missing on BOTH sides becomes 0-0 only when the definitive event list of that match confirms it (events
 * fetched, at least one event stored, none of that card). Anything else stays NULL. Works on copies: the given rows, the database and
 * the model features never change.
 */
class ConfirmedZeroCards
{
    private const CARDS = ['yellow' => ['home_yellow_cards', 'away_yellow_cards'], 'red' => ['home_red_cards', 'away_red_cards']];

    /**
     * @param  Collection  $stats  MatchStatistic rows keyed by match_id
     * @return Collection  same keys, confirmed zeros filled in
     */
    public static function apply(Collection $stats): Collection
    {
        $missing = static fn ($s, array $cols): bool => $s->{$cols[0]} === null && $s->{$cols[1]} === null;
        $ids = $stats->filter(fn ($s) => $missing($s, self::CARDS['yellow']) || $missing($s, self::CARDS['red']))->keys();
        if ($ids->isEmpty()) {
            return $stats;
        }

        $events = MatchEvent::whereIn('match_id', $ids)
            ->whereIn('match_id', FootballMatch::whereIn('id', $ids)->whereNotNull('events_fetched_at')->select('id'))
            ->groupBy('match_id')
            ->selectRaw("match_id, sum(event_type = 'yellow_card') as yellow, sum(event_type = 'red_card') as red")
            ->toBase()->get()->keyBy('match_id');

        return $stats->map(function ($s, $id) use ($events, $missing) {
            $e = $events->get($id);
            if ($e === null) {
                return $s;
            }
            $copy = clone $s;
            foreach (self::CARDS as $card => $cols) {
                if ($missing($s, $cols) && (int) $e->{$card} === 0) {
                    $copy->{$cols[0]} = 0;
                    $copy->{$cols[1]} = 0;
                }
            }

            return $copy;
        });
    }
}
