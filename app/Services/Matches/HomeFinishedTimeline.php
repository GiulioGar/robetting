<?php

namespace App\Services\Matches;

use App\Models\FootballMatch;
use App\Models\MatchEvent;
use Illuminate\Support\Collection;

/**
 * Home, finished matches: the goal / red-card timeline drawn between the result and the statistics.
 *
 * ONE query for every finished match of the page (goal, own_goal, red_card events). A timeline is returned only when the
 * recorded goals reproduce the final score exactly (own_goal is credited by the provider to the BENEFITING team, verified on
 * the stored data: 99.2% of finished matches reconcile); otherwise, or without events, the match gets the simple half-time /
 * full-time summary built from the stored scores. Nothing is ever inferred or invented.
 */
class HomeFinishedTimeline
{
    private const TYPES = ['goal', 'own_goal', 'red_card'];

    /**
     * @param  Collection<int, FootballMatch>  $matches  any matches of the page; only finished ones with a final score are used
     * @return array<int, array>  match id => ['mode' => 'events', 'end' => int, 'marks' => list<array>] | ['mode' => 'halves', ...]
     */
    public function build(Collection $matches): array
    {
        $finished = $matches->filter(fn (FootballMatch $m) => $m->status === 'finished' && $m->home_score_ft !== null && $m->away_score_ft !== null)->keyBy('id');
        if ($finished->isEmpty()) {
            return [];
        }

        $events = MatchEvent::query()
            ->whereIn('match_id', $finished->keys())
            ->whereIn('event_type', self::TYPES)
            ->orderBy('minute')->orderBy('id')
            ->get(['match_id', 'event_type', 'minute', 'minute_label', 'team_id', 'player_name', 'detail'])
            ->groupBy('match_id');

        $out = [];
        foreach ($finished as $id => $m) {
            $out[$id] = $this->timeline($m, $events->get($id, collect())) ?? $this->halves($m);
        }

        return array_filter($out);
    }

    /** Goal timeline, or null when there are no events or they do not reproduce the final score. */
    private function timeline(FootballMatch $m, Collection $events): ?array
    {
        if ($events->isEmpty()) {
            // a 0-0 needs no event to be drawn truthfully: an empty axis; any other score without events gets the halves summary
            return ((int) $m->home_score_ft + (int) $m->away_score_ft) === 0 ? ['mode' => 'events', 'end' => 90, 'marks' => []] : null;
        }

        $marks = [];
        $goals = ['home' => 0, 'away' => 0];
        $shootout = false;
        foreach ($events as $e) {
            $detail = is_array($e->detail) ? $e->detail : (json_decode((string) $e->detail, true) ?: []);
            if (($detail['comments'] ?? null) === 'Penalty Shootout') {
                $shootout = true;   // penalties after extra time are not goals of the match: not drawn, not counted
                continue;
            }
            $side = $e->team_id === $m->home_team_id ? 'home' : ($e->team_id === $m->away_team_id ? 'away' : null);
            if ($side === null || $e->minute === null) {
                return null;
            }
            $kind = $e->event_type === 'red_card' ? 'red' : 'goal';
            if ($kind === 'goal') {
                $goals[$side]++;
            }
            $own = $e->event_type === 'own_goal';
            $pen = ! $own && ($detail['api_detail'] ?? null) === 'Penalty';
            $note = $own ? ' (autogol)' : ($pen ? ' (rigore)' : '');
            $label = ($e->minute_label ?: $e->minute) . "'";
            $marks[] = [
                'side' => $side,
                'kind' => $kind,
                'minute' => (int) $e->minute,
                'label' => $label,
                // tooltip: "23' · Gol" / "45+2' · Rigore" / "81' · Autogol" / "60' · Espulsione", then the player
                'head' => $label . ' · ' . ($kind === 'red' ? 'Espulsione' : ($own ? 'Autogol' : ($pen ? 'Rigore' : 'Gol'))),
                'player' => $e->player_name,
                'title' => trim($label . ' ' . ($kind === 'red' ? 'Espulsione ' : 'Gol ') . ($e->player_name ?? '') . $note),
            ];
        }

        if ($goals['home'] !== (int) $m->home_score_ft || $goals['away'] !== (int) $m->away_score_ft) {
            return null;   // incomplete or inconsistent feed: never draw a timeline that contradicts the result
        }

        $end = $shootout || max(90, ...array_map(fn ($k) => $k['minute'], $marks)) > 90 ? 120 : 90;   // a shootout implies extra time
        // Marks of the same side closer than ~8% of the axis (about one dot) are stacked on a second lane (never shifted in time).
        $last = ['home' => [-100, -100], 'away' => [-100, -100]];
        foreach ($marks as &$k) {
            $k['pos'] = round(min($k['minute'], $end) / $end * 100, 1);
            $k['lane'] = ($k['pos'] - $last[$k['side']][0]) < 8 && ($k['pos'] - $last[$k['side']][1]) >= 8 ? 1 : 0;
            $last[$k['side']][$k['lane']] = $k['pos'];
        }
        unset($k);

        return ['mode' => 'events', 'end' => $end, 'marks' => $marks];
    }

    /** Simple summary from the stored scores: goals of each half, with a "Rimonta" / "Goleada" tag only when it really happened. */
    private function halves(FootballMatch $m): ?array
    {
        if ($m->home_score_ht === null || $m->away_score_ht === null) {
            return null;
        }
        $h1 = [(int) $m->home_score_ht, (int) $m->away_score_ht];
        $h2 = [(int) $m->home_score_ft - $h1[0], (int) $m->away_score_ft - $h1[1]];
        if ($h2[0] < 0 || $h2[1] < 0) {
            return null;   // inconsistent scores
        }
        $ht = $h1[0] <=> $h1[1];
        $ft = (int) $m->home_score_ft <=> (int) $m->away_score_ft;
        $tag = null;
        if ($ht !== 0 && $ft === -$ht) {
            $tag = 'Rimonta';
        } elseif (abs((int) $m->home_score_ft - (int) $m->away_score_ft) >= 3) {
            $tag = 'Goleada';
        }

        return ['mode' => 'halves', 'first' => $h1, 'second' => $h2, 'tag' => $tag];
    }
}
