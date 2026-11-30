<?php

namespace App\Services\Odds;

use App\Http\Controllers\MatchController;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Home "Osservatorio Quote": every scheduled match kicking off within the next 24 hours, with its STORED bookmaker quotes,
 * 1X2 and Over/Under 2.5. DB only: three aggregated reads (candidates, 1X2 snapshots, Over/Under snapshots), no per-match query, no API.
 *
 * A snapshot is shown only if ALL hold:
 *  - certified pre-match (fetched_at < the kickoff stored with it) and its stored kickoff still equals the match's current kickoff;
 *  - complete and coherent: every selection present once, every odd > 1, implied probabilities summing inside a plausible range;
 *    an Over/Under observation is one observation_id with exactly one Over and one Under at the box line;
 *  - fresh: fetched_at within max_age_hours and, when present, provider_updated_at within provider_max_age_hours.
 *
 * Per market the FIRST bookmaker (config order) with a valid observation wins; its odds are never mixed with another bookmaker's or
 * another observation's, and each market is resolved independently (a match can have 1X2 from one bookmaker and Over/Under from another).
 * No cap on the number of matches. Order: round-robin across competitions (portal priority between competitions, chronological inside each).
 */
class HomeOddsObservatory
{
    private const TZ = 'Europe/Rome';

    /**
     * @return array{events: list<array<string, mixed>>, as_of: CarbonInterface}
     */
    public function build(?CarbonInterface $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy();
        $cfg = config('odds-observatory');
        $matches = $this->candidates($now);
        $empty = ['events' => [], 'as_of' => $now];
        if ($matches->isEmpty()) {
            return $empty;
        }

        $ids = $matches->pluck('id')->all();
        $bookmakers = array_values(array_map('intval', (array) $cfg['bookmakers']));
        $oneX2 = $this->oneX2($ids, $bookmakers, $matches, $now);
        $ou = $this->overUnder($ids, $bookmakers, $matches, $now);

        $order = MatchController::COMPETITION_ORDER;
        $events = [];
        foreach ($matches as $m) {
            $markets = ['1x2' => $oneX2[$m->id] ?? null, 'ou25' => $ou[$m->id] ?? null];
            if ($markets['1x2'] === null && $markets['ou25'] === null) {
                continue;
            }
            $pos = array_search($m->competition_slug, $order, true);
            $events[] = [
                'match_id' => (int) $m->id,
                'competition_id' => (int) $m->competition_id,
                'competition_name' => (string) $m->competition_name,
                'home_team_id' => (int) $m->home_team_id,
                'away_team_id' => (int) $m->away_team_id,
                'home_name' => (string) $m->home_name,
                'away_name' => (string) $m->away_name,
                'home_short' => (string) ($m->home_short ?: $m->home_name),
                'away_short' => (string) ($m->away_short ?: $m->away_name),
                'kickoff_at' => Carbon::parse($m->kickoff_at, 'UTC')->setTimezone(self::TZ),
                'markets' => $markets,
                '_sort' => [$pos === false ? count($order) : $pos, (string) $m->kickoff_at, (int) $m->id],
            ];
        }

        // Round-robin across competitions: availability of the two markets never changes which matches are listed (a missing market is flagged).
        $picked = $this->roundRobin($events);

        return ['events' => array_map(function (array $e) {
            unset($e['_sort']);

            return $e;
        }, $picked), 'as_of' => $now];
    }

    /**
     * One event per competition before a second of the same one; competitions in portal priority order, events inside a competition
     * chronological (kickoff, match id). Never invents: it only reorders what it is given.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function roundRobin(array $events): array
    {
        usort($events, fn (array $a, array $b) => $a['_sort'] <=> $b['_sort']);
        $groups = [];
        foreach ($events as $e) {
            $groups[$e['_sort'][0] . '|' . $e['competition_id']][] = $e;     // keys inserted in priority order (events are sorted by it first)
        }
        $out = [];
        for ($round = 0; ; $round++) {
            $added = false;
            foreach ($groups as $g) {
                if (isset($g[$round])) {
                    $out[] = $g[$round];
                    $added = true;
                }
            }
            if (! $added) {
                break;
            }
        }

        return $out;
    }

    /** Scheduled matches kicking off in the next 24 hours (effective, from now) that have ANY stored quote. */
    private function candidates(CarbonInterface $now)
    {
        $from = $now->copy()->utc();
        $to = $now->copy()->utc()->addHours(24);

        return DB::table('matches as m')
            ->join('competitions as c', 'c.id', '=', 'm.competition_id')
            ->join('teams as h', 'h.id', '=', 'm.home_team_id')
            ->join('teams as a', 'a.id', '=', 'm.away_team_id')
            ->where('m.status', 'scheduled')
            ->where('m.kickoff_at', '>', $from->format('Y-m-d H:i:s'))
            ->where('m.kickoff_at', '<=', $to->format('Y-m-d H:i:s'))
            ->where(function ($q) {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('odds_snapshots as o')->whereColumn('o.match_id', 'm.id'))
                    ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('goal_odds_snapshots as g')->whereColumn('g.match_id', 'm.id'));
            })
            ->orderBy('m.kickoff_at')->orderBy('m.id')
            ->get(['m.id', 'm.kickoff_at', 'm.competition_id', 'm.home_team_id', 'm.away_team_id',
                'c.name as competition_name', 'c.slug as competition_slug', 'h.name as home_name', 'a.name as away_name', 'h.short_name as home_short', 'a.short_name as away_short']);
    }

    /** @return array<int, array{bookmaker:string, fetched_at:Carbon, provider_updated_at:?Carbon, home:float, draw:float, away:float}> match id => market */
    private function oneX2(array $ids, array $bookmakers, $matches, CarbonInterface $now): array
    {
        if ((bool) config('odds-observatory.use_verification')) {
            return $this->oneX2Verified($ids, $bookmakers, $matches, $now);
        }

        $rows = DB::table('odds_snapshots')
            ->whereIn('match_id', $ids)->whereIn('bookmaker_id', $bookmakers)
            ->where('bet_id', (int) config('api-football.odds.match_winner_bet_id', 1))
            ->where('fetched_at', '>=', $this->cutoff($now))->where('fetched_at', '<=', $now->copy()->utc()->format('Y-m-d H:i:s'))
            ->whereColumn('fetched_at', '<', 'kickoff_at')
            ->orderByDesc('fetched_at')->orderByDesc('id')
            ->get(['id', 'match_id', 'bookmaker_id', 'bookmaker_name', 'home_odd', 'draw_odd', 'away_odd', 'provider_updated_at', 'fetched_at', 'kickoff_at']);

        $kickoff = $matches->pluck('kickoff_at', 'id');
        $best = [];
        foreach ($rows as $r) {
            $key = $r->match_id . '|' . $r->bookmaker_id;
            if (isset($best[$key]) || ! $this->sameKickoff($r->kickoff_at, $kickoff[$r->match_id] ?? null)
                || ! $this->coherent([$r->home_odd, $r->draw_odd, $r->away_odd]) || ! $this->providerFresh($r->provider_updated_at, $now)) {
                continue;   // the latest VALID observation of this bookmaker is the only one that counts
            }
            $best[$key] = $r;
        }

        $out = [];
        foreach ($this->firstByPriority($best, $ids, $bookmakers) as $matchId => $r) {
            $out[$matchId] = ['bookmaker' => (string) $r->bookmaker_name, 'fetched_at' => $this->utc($r->fetched_at), 'verified_at' => null, 'provider_updated_at' => $this->utc($r->provider_updated_at),
                'home' => (float) $r->home_odd, 'draw' => (float) $r->draw_odd, 'away' => (float) $r->away_odd];
        }

        return $out;
    }

    /** @return array<int, array{bookmaker:string, fetched_at:Carbon, provider_updated_at:?Carbon, over:float, under:float}> match id => market */
    private function overUnder(array $ids, array $bookmakers, $matches, CarbonInterface $now): array
    {
        if ((bool) config('odds-observatory.use_verification')) {
            return $this->overUnderVerified($ids, $bookmakers, $matches, $now);
        }

        $rows = DB::table('goal_odds_snapshots')
            ->whereIn('match_id', $ids)->whereIn('bookmaker_id', $bookmakers)
            ->where('market', 'total_goals')->where('line', (float) config('odds-observatory.ou_line', 2.5))
            ->where('fetched_at', '>=', $this->cutoff($now))->where('fetched_at', '<=', $now->copy()->utc()->format('Y-m-d H:i:s'))
            ->whereColumn('fetched_at', '<', 'kickoff_at')
            ->orderByDesc('fetched_at')->orderByDesc('id')
            ->get(['id', 'match_id', 'bookmaker_id', 'bookmaker_name', 'observation_id', 'selection', 'odd', 'provider_updated_at', 'fetched_at', 'kickoff_at']);

        $kickoff = $matches->pluck('kickoff_at', 'id');
        $best = [];
        foreach ($rows->groupBy('observation_id') as $obs) {        // groupBy keeps the newest-first order of the first row of each group
            $first = $obs->first();
            $key = $first->match_id . '|' . $first->bookmaker_id;
            $over = $obs->where('selection', 'over');
            $under = $obs->where('selection', 'under');
            $sameOrigin = $obs->every(fn ($r) => $r->match_id === $first->match_id && $r->bookmaker_id === $first->bookmaker_id
                && $r->fetched_at === $first->fetched_at && $r->kickoff_at === $first->kickoff_at);
            if (isset($best[$key]) || $obs->count() !== 2 || $over->count() !== 1 || $under->count() !== 1 || ! $sameOrigin
                || ! $this->sameKickoff($first->kickoff_at, $kickoff[$first->match_id] ?? null)
                || ! $this->coherent([$over->first()->odd, $under->first()->odd]) || ! $this->providerFresh($first->provider_updated_at, $now)) {
                continue;
            }
            $best[$key] = (object) ['match_id' => $first->match_id, 'bookmaker_id' => $first->bookmaker_id, 'bookmaker_name' => $first->bookmaker_name,
                'fetched_at' => $first->fetched_at, 'provider_updated_at' => $first->provider_updated_at, 'over' => $over->first()->odd, 'under' => $under->first()->odd];
        }

        $out = [];
        foreach ($this->firstByPriority($best, $ids, $bookmakers) as $matchId => $r) {
            $out[$matchId] = ['bookmaker' => (string) $r->bookmaker_name, 'fetched_at' => $this->utc($r->fetched_at), 'verified_at' => null, 'provider_updated_at' => $this->utc($r->provider_updated_at),
                'over' => (float) $r->over, 'under' => (float) $r->under];
        }

        return $out;
    }

    // ── Verification-aware reading (config odds-observatory.use_verification) ─────────────────────────────────────────────────────────────
    // Only the LATEST stored observation of each (match, bookmaker) is eligible: if it is excluded (stale, incoherent, kickoff changed, not
    // certified pre-match) the bookmaker has no quote, and an older snapshot is never recovered to get around that exclusion.
    // Freshness is measured from the last verification of THAT observation when it is usable (same snapshot_ref, same kickoff, pre-match,
    // not in the future, not older than the snapshot); otherwise from fetched_at. The provider age limit is waived only for an observation
    // that is effectively verified (usable verification inside the freshness window) and otherwise valid; unverified ones keep both limits.

    /** @return array<int, array{bookmaker:string, fetched_at:Carbon, verified_at:?Carbon, provider_updated_at:?Carbon, home:float, draw:float, away:float}> */
    private function oneX2Verified(array $ids, array $bookmakers, $matches, CarbonInterface $now): array
    {
        $latestIds = DB::table('odds_snapshots')->selectRaw('MAX(id)')
            ->whereIn('match_id', $ids)->whereIn('bookmaker_id', $bookmakers)
            ->where('bet_id', (int) config('api-football.odds.match_winner_bet_id', 1))
            ->groupBy('match_id', 'bookmaker_id');

        $rows = DB::table('odds_snapshots as o')
            ->leftJoin('odds_quote_verifications as v', function ($j) {
                $j->on('v.match_id', '=', 'o.match_id')->on('v.bookmaker_id', '=', 'o.bookmaker_id')->where('v.market', '1x2')->where('v.line', 0);
            })
            ->whereIn('o.id', $latestIds)
            ->get(['o.id', 'o.match_id', 'o.bookmaker_id', 'o.bookmaker_name', 'o.home_odd', 'o.draw_odd', 'o.away_odd', 'o.provider_updated_at', 'o.fetched_at', 'o.kickoff_at',
                'v.snapshot_ref as v_ref', 'v.kickoff_at as v_kickoff', 'v.last_verified_at as v_at']);

        $kickoff = $matches->pluck('kickoff_at', 'id');
        $best = [];
        foreach ($rows as $r) {
            $verifiedAt = $this->assessVerified($r, (string) $r->id, $kickoff[$r->match_id] ?? null, [$r->home_odd, $r->draw_odd, $r->away_odd], $now);
            if ($verifiedAt === false) {
                continue;
            }
            $r->verified_at = $verifiedAt;
            $best[$r->match_id . '|' . $r->bookmaker_id] = $r;
        }

        $out = [];
        foreach ($this->firstByPriority($best, $ids, $bookmakers) as $matchId => $r) {
            $out[$matchId] = ['bookmaker' => (string) $r->bookmaker_name, 'fetched_at' => $this->utc($r->fetched_at), 'verified_at' => $this->utc($r->verified_at),
                'provider_updated_at' => $this->utc($r->provider_updated_at), 'home' => (float) $r->home_odd, 'draw' => (float) $r->draw_odd, 'away' => (float) $r->away_odd];
        }

        return $out;
    }

    /** @return array<int, array{bookmaker:string, fetched_at:Carbon, verified_at:?Carbon, provider_updated_at:?Carbon, over:float, under:float}> */
    private function overUnderVerified(array $ids, array $bookmakers, $matches, CarbonInterface $now): array
    {
        $line = (float) config('odds-observatory.ou_line', 2.5);
        $latestObservations = DB::table('goal_odds_snapshots')->select('observation_id')->whereIn('id',
            DB::table('goal_odds_snapshots')->selectRaw('MAX(id)')
                ->whereIn('match_id', $ids)->whereIn('bookmaker_id', $bookmakers)
                ->where('market', 'total_goals')->where('line', $line)->groupBy('match_id', 'bookmaker_id'));

        $rows = DB::table('goal_odds_snapshots as o')
            ->leftJoin('odds_quote_verifications as v', function ($j) use ($line) {
                $j->on('v.match_id', '=', 'o.match_id')->on('v.bookmaker_id', '=', 'o.bookmaker_id')->where('v.market', 'total_goals')->where('v.line', $line);
            })
            ->whereIn('o.observation_id', $latestObservations)
            ->get(['o.id', 'o.match_id', 'o.bookmaker_id', 'o.bookmaker_name', 'o.observation_id', 'o.selection', 'o.odd', 'o.provider_updated_at', 'o.fetched_at', 'o.kickoff_at',
                'v.snapshot_ref as v_ref', 'v.kickoff_at as v_kickoff', 'v.last_verified_at as v_at']);

        $kickoff = $matches->pluck('kickoff_at', 'id');
        $best = [];
        foreach ($rows->groupBy('observation_id') as $observationId => $obs) {
            $first = $obs->first();
            $over = $obs->where('selection', 'over');
            $under = $obs->where('selection', 'under');
            $sameOrigin = $obs->every(fn ($r) => $r->match_id === $first->match_id && $r->bookmaker_id === $first->bookmaker_id
                && $r->fetched_at === $first->fetched_at && $r->kickoff_at === $first->kickoff_at);
            if ($obs->count() !== 2 || $over->count() !== 1 || $under->count() !== 1 || ! $sameOrigin) {
                continue;
            }
            $verifiedAt = $this->assessVerified($first, (string) $observationId, $kickoff[$first->match_id] ?? null, [$over->first()->odd, $under->first()->odd], $now);
            if ($verifiedAt === false) {
                continue;
            }
            $best[$first->match_id . '|' . $first->bookmaker_id] = (object) ['match_id' => $first->match_id, 'bookmaker_id' => $first->bookmaker_id, 'bookmaker_name' => $first->bookmaker_name,
                'fetched_at' => $first->fetched_at, 'verified_at' => $verifiedAt, 'provider_updated_at' => $first->provider_updated_at, 'over' => $over->first()->odd, 'under' => $under->first()->odd];
        }

        $out = [];
        foreach ($this->firstByPriority($best, $ids, $bookmakers) as $matchId => $r) {
            $out[$matchId] = ['bookmaker' => (string) $r->bookmaker_name, 'fetched_at' => $this->utc($r->fetched_at), 'verified_at' => $this->utc($r->verified_at),
                'provider_updated_at' => $this->utc($r->provider_updated_at), 'over' => (float) $r->over, 'under' => (float) $r->under];
        }

        return $out;
    }

    /**
     * Validity of the LATEST observation of one (match, bookmaker). Public only so HomeValueComparison applies the very same freshness rules.
     *
     * @param  object  $r  needs fetched_at, kickoff_at, provider_updated_at, v_ref, v_kickoff, v_at
     * @param  list<mixed>  $odds
     * @return false|string|null  false = excluded; otherwise the usable verification time (UTC string) or null when the observation is not verified
     */
    public function assessVerified(object $r, string $ref, ?string $matchKickoff, array $odds, CarbonInterface $now): false|string|null
    {
        $nowStr = $now->copy()->utc()->format('Y-m-d H:i:s');
        // certified pre-match, for the kickoff the match still has, complete and coherent
        if ($r->fetched_at > $nowStr || $r->fetched_at >= $r->kickoff_at || ! $this->sameKickoff($r->kickoff_at, $matchKickoff) || ! $this->coherent($odds)) {
            return false;
        }

        $verifiedAt = null;
        if ($r->v_ref !== null && $r->v_ref === $ref && $this->sameKickoff($r->v_kickoff, $matchKickoff)
            && $r->v_at >= $r->fetched_at && $r->v_at <= $nowStr && $r->v_at < $matchKickoff) {
            $verifiedAt = $r->v_at;
        }

        $effective = $verifiedAt ?? $r->fetched_at;
        if ($effective < $this->cutoff($now)) {
            return false;
        }
        if ($verifiedAt === null && ! $this->providerFresh($r->provider_updated_at, $now)) {
            return false;   // legacy rule, only for observations without a usable verification
        }

        return $verifiedAt;
    }

    /** match id => the observation of the first bookmaker (config order) that has one. */
    private function firstByPriority(array $best, array $ids, array $bookmakers): array
    {
        $out = [];
        foreach ($ids as $matchId) {
            foreach ($bookmakers as $bm) {
                if (isset($best[$matchId . '|' . $bm])) {
                    $out[$matchId] = $best[$matchId . '|' . $bm];
                    break;
                }
            }
        }

        return $out;
    }

    /** Every odd > 1 and a plausible margin: implied probabilities sum inside [overround_min, overround_max]. */
    private function coherent(array $odds): bool
    {
        $sum = 0.0;
        foreach ($odds as $o) {
            if ($o === null || ! is_numeric($o) || (float) $o <= 1.0) {
                return false;
            }
            $sum += 1.0 / (float) $o;
        }

        return $sum >= (float) config('odds-observatory.overround_min') && $sum <= (float) config('odds-observatory.overround_max');
    }

    private function providerFresh(?string $providerUpdatedAt, CarbonInterface $now): bool
    {
        if ($providerUpdatedAt === null) {
            return true;    // not every provider block carries it; fetched_at already bounds the age
        }

        return Carbon::parse($providerUpdatedAt, 'UTC')->gte($now->copy()->subMinutes((int) round((float) config('odds-observatory.provider_max_age_hours') * 60)));
    }

    private function sameKickoff(?string $snapshotKickoff, ?string $matchKickoff): bool
    {
        return $snapshotKickoff !== null && $matchKickoff !== null && strtotime($snapshotKickoff . ' UTC') === strtotime($matchKickoff . ' UTC');
    }

    private function cutoff(CarbonInterface $now): string
    {
        return $now->copy()->utc()->subMinutes((int) round((float) config('odds-observatory.max_age_hours') * 60))->format('Y-m-d H:i:s');
    }

    private function utc(?string $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value, 'UTC');
    }
}
