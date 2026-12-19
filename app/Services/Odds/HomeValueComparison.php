<?php

namespace App\Services\Odds;

use App\Models\FootballMatch;
use App\Models\Prediction;
use App\Services\Prediction\PublicPredictionRefreshService;
use App\Services\Prediction\StatFamilyScope;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Home "Quota media + VALUE" (experimental, display only). Batch, DB only: two aggregated reads (1X2 and Over/Under snapshots joined to
 * odds_quote_verifications) on top of the predictions the home already loaded. No per-match query, no API call.
 *
 * Per outcome, with p = ROBETTING probability (unrounded):
 *   mean_odd = arithmetic mean of the valid bookmaker odds of the SAME market/line   fair_odd = 1 / p   implied = 1 / mean_odd
 *   ev       = p * mean_odd - 1                                                      value  = ev > min_ev (strictly)
 * `implied` is the probability of the MEAN ODD, not the margin-free bookmaker consensus (that is a different quantity, not used here).
 * Arithmetic is done with bcmath on the stored decimal strings, so an EV of exactly 0 is exactly 0 (never a float artefact).
 *
 * VALUE is a theoretical mathematical flag: not a certification of the model, and the mean odd is not proof of an obtainable quote.
 *
 * A comparison exists only when ALL hold: feature flag on; match scheduled and not started; competition in the model's validated core scope
 * (UEFA / experimental / out-of-sample competitions are excluded); a stored Candidate47 prediction; at least `min_bookmakers` valid bookmakers
 * (same freshness / coherence / kickoff rules as the Osservatorio Quote, via HomeOddsObservatory::assessVerified: only the LATEST observation
 * of a bookmaker counts, an excluded one is never replaced by an older one). 1X2 and Over/Under are resolved independently.
 */
final class HomeValueComparison
{
    private const SCALE = 18;

    public function __construct(private readonly HomeOddsObservatory $rules)
    {
    }

    /**
     * @param  Collection<int, FootballMatch>  $matches     the day's matches (competition loaded)
     * @param  Collection<int, Prediction>     $predictions stored public_latest rows keyed by match id (already pre-match filtered)
     * @param  array<int, array{over: float, under: float}|array{yes: float, no: float}>|null  $overUnder  GOAL probabilities per match (null = not shown):
     *         Over/Under for $line, or with $btts both teams to score (yes/no, compared with the BTTS quotes; the `ou` entry then has line null)
     * @return array<int, array{x12: ?array<string, array<string, mixed>>, ou: ?array<string, mixed>}>  match id => comparison (matches without any are absent)
     */
    public function build(Collection $matches, Collection $predictions, ?array $overUnder = null, ?float $line = null, ?CarbonInterface $now = null, bool $btts = false): array
    {
        if (! config('value-comparison.enabled')) {
            return [];
        }
        $now = ($now ?? Carbon::now())->copy();
        $nowStr = $now->copy()->utc()->format('Y-m-d H:i:s');

        $eligible = $matches->filter(fn (FootballMatch $m) => $m->status === 'scheduled' && $m->kickoff_at !== null
            && $m->kickoff_at->copy()->utc()->format('Y-m-d H:i:s') > $nowStr
            && StatFamilyScope::resolve($m->competition?->slug) === StatFamilyScope::CORE
            && ($predictions[$m->id] ?? null) !== null
            && $predictions[$m->id]->model_key === PublicPredictionRefreshService::MODEL_KEY);
        if ($eligible->isEmpty()) {
            return [];
        }

        $ids = $eligible->pluck('id')->map(fn ($i) => (int) $i)->all();
        $kickoff = $eligible->mapWithKeys(fn (FootballMatch $m) => [(int) $m->id => $m->kickoff_at->copy()->utc()->format('Y-m-d H:i:s')]);
        $oneX2 = $this->oneX2Quotes($ids, $kickoff->all(), $now);
        $sides = $btts ? ['yes', 'no'] : ['over', 'under'];
        $ou = match (true) {
            $overUnder === null => [],
            $btts => $this->twoWayQuotes($ids, $kickoff->all(), 'btts', null, $sides, $now),
            $line !== null => $this->twoWayQuotes($ids, $kickoff->all(), 'total_goals', $line, $sides, $now),
            default => [],
        };

        $out = [];
        foreach ($eligible as $m) {
            $id = (int) $m->id;
            $p = $predictions[$id];
            $x12 = null;
            if (isset($oneX2[$id])) {
                $probs = ['home' => $p->probability_home, 'draw' => $p->probability_draw, 'away' => $p->probability_away];
                $x12 = $this->compare($probs, $oneX2[$id]);
            }
            $ouCmp = null;
            if (isset($ou[$id], $overUnder[$id])) {
                $ouCmp = $this->compare([$sides[0] => $overUnder[$id][$sides[0]] ?? null, $sides[1] => $overUnder[$id][$sides[1]] ?? null], $ou[$id]);
                if ($ouCmp !== null) {
                    $ouCmp['line'] = $btts ? null : $line;
                }
            }
            if ($x12 !== null || $ouCmp !== null) {
                $out[$id] = ['x12' => $x12, 'ou' => $ouCmp];
            }
        }

        return $out;
    }

    /**
     * Match page sidebar "Quote principali" (market information only: no ROBETTING probability, no fair odd, no VALUE). Mean bookmaker odd
     * of 1X2, Over/Under 2.5 and BTTS for ONE scheduled, not yet started match, with exactly the same validity rules as the home (latest
     * observation per bookmaker, freshness / coherence via HomeOddsObservatory, at least `min_bookmakers`). Not tied to the VALUE feature
     * flag nor to the model scope: it shows quotes, not a comparison.
     *
     * @return array{x12: ?array, ou25: ?array, btts: ?array}|null  each market: [odds: outcome => mean odd, bookmakers: int, fetched_at: ?string]
     */
    public function mainQuotes(FootballMatch $match, ?CarbonInterface $now = null): ?array
    {
        $now = ($now ?? Carbon::now())->copy();
        if ($match->status !== 'scheduled' || $match->kickoff_at === null || $match->kickoff_at->lte($now)) {
            return null;
        }
        $id = (int) $match->id;
        $kickoff = [$id => $match->kickoff_at->copy()->utc()->format('Y-m-d H:i:s')];
        $this->seen = [];
        $markets = [
            'x12'  => [$this->oneX2Quotes([$id], $kickoff, $now)[$id] ?? [], '1x2'],
            'ou25' => [$this->twoWayQuotes([$id], $kickoff, 'total_goals', 2.5, ['over', 'under'], $now)[$id] ?? [], 'total_goals'],
            'btts' => [$this->twoWayQuotes([$id], $kickoff, 'btts', null, ['yes', 'no'], $now)[$id] ?? [], 'btts'],
        ];
        $min = max(1, (int) config('value-comparison.min_bookmakers'));
        $out = [];
        foreach ($markets as $key => [$quotes, $seenKey]) {
            if (count($quotes) < $min) {
                $out[$key] = null;
                continue;
            }
            $odds = [];
            foreach (array_keys($quotes[0]) as $outcome) {
                $sum = '0';
                foreach ($quotes as $q) {
                    $sum = bcadd($sum, $q[$outcome], 8);
                }
                $odds[$outcome] = (float) bcdiv($sum, (string) count($quotes), self::SCALE);
            }
            $out[$key] = ['odds' => $odds, 'bookmakers' => count($quotes), 'fetched_at' => $this->seen[$seenKey][$id] ?? null];
        }

        return array_filter($out) === [] ? null : $out;
    }

    /** @var array<string, array<int, string>> market => match id => latest fetched_at of the accepted observations (mainQuotes only) */
    private array $seen = [];

    private function see(string $market, int $matchId, ?string $fetchedAt): void
    {
        if ($fetchedAt !== null && strcmp($fetchedAt, $this->seen[$market][$matchId] ?? '') > 0) {
            $this->seen[$market][$matchId] = $fetchedAt;
        }
    }

    /**
     * @param  array<string, mixed>  $probabilities  outcome => ROBETTING probability
     * @param  list<array<string, string>>  $quotes  one entry per valid bookmaker: outcome => odd (decimal string)
     * @return array<string, array<string, mixed>>|null  null when there are fewer valid bookmakers than the minimum or an unusable probability
     */
    public function compare(array $probabilities, array $quotes): ?array
    {
        if (count($quotes) < max(1, (int) config('value-comparison.min_bookmakers'))) {
            return null;
        }
        $minEv = $this->dec((float) config('value-comparison.min_ev'));
        $out = [];
        foreach ($probabilities as $outcome => $p) {
            if ($p === null || ! is_numeric($p) || ! is_finite((float) $p) || (float) $p <= 0.0 || (float) $p >= 1.0) {
                return null;
            }
            $sum = '0';
            foreach ($quotes as $q) {
                $sum = bcadd($sum, $q[$outcome], 8);
            }
            $mean = bcdiv($sum, (string) count($quotes), self::SCALE);
            if (bccomp($mean, '1', self::SCALE) <= 0) {
                return null;
            }
            $ev = bcsub(bcmul($this->dec((float) $p), $mean, self::SCALE), '1', self::SCALE);
            $out[$outcome] = [
                'probability' => (float) $p,
                'mean_odd'    => (float) $mean,
                'fair_odd'    => 1.0 / (float) $p,
                'implied'     => 1.0 / (float) $mean,
                'ev'          => (float) $ev,
                'value'       => bccomp($ev, $minEv, self::SCALE) === 1,
                'bookmakers'  => count($quotes),
            ];
        }

        return $out;
    }

    private function dec(float $v): string
    {
        return number_format($v, 12, '.', '');
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, string>  $kickoff  match id => UTC kickoff
     * @return array<int, list<array{home: string, draw: string, away: string}>>
     */
    private function oneX2Quotes(array $ids, array $kickoff, CarbonInterface $now): array
    {
        $latestIds = DB::table('odds_snapshots')->selectRaw('MAX(id)')
            ->whereIn('match_id', $ids)
            ->where('bet_id', (int) config('api-football.odds.match_winner_bet_id', 1))
            ->groupBy('match_id', 'bookmaker_id');

        $rows = DB::table('odds_snapshots as o')
            ->leftJoin('odds_quote_verifications as v', function ($j) {
                $j->on('v.match_id', '=', 'o.match_id')->on('v.bookmaker_id', '=', 'o.bookmaker_id')->where('v.market', '1x2')->where('v.line', 0);
            })
            ->whereIn('o.id', $latestIds)
            ->get(['o.id', 'o.match_id', 'o.bookmaker_id', 'o.home_odd', 'o.draw_odd', 'o.away_odd', 'o.provider_updated_at', 'o.fetched_at', 'o.kickoff_at',
                'v.snapshot_ref as v_ref', 'v.kickoff_at as v_kickoff', 'v.last_verified_at as v_at']);

        $out = [];
        foreach ($rows as $r) {
            if ($this->rules->assessVerified($r, (string) $r->id, $kickoff[$r->match_id] ?? null, [$r->home_odd, $r->draw_odd, $r->away_odd], $now) === false) {
                continue;
            }
            $out[(int) $r->match_id][(int) $r->bookmaker_id] = ['home' => $this->odd($r->home_odd), 'draw' => $this->odd($r->draw_odd), 'away' => $this->odd($r->away_odd)];
            $this->see('1x2', (int) $r->match_id, $r->fetched_at === null ? null : (string) $r->fetched_at);
        }

        return array_map('array_values', $out);
    }

    /**
     * Two-way GOAL quotes of ONE market/line: Over/Under of a total line, or BTTS yes/no ($line null: stored with a NULL line in the snapshots
     * and line 0 in odds_quote_verifications). One observation per bookmaker with exactly one quote per side.
     *
     * @param  list<int>  $ids
     * @param  array<int, string>  $kickoff
     * @param  array{0: string, 1: string}  $sides
     * @return array<int, list<array<string, string>>>
     */
    private function twoWayQuotes(array $ids, array $kickoff, string $market, ?float $line, array $sides, CarbonInterface $now): array
    {
        $latestObservations = DB::table('goal_odds_snapshots')->select('observation_id')->whereIn('id',
            DB::table('goal_odds_snapshots')->selectRaw('MAX(id)')
                ->whereIn('match_id', $ids)
                ->where('market', $market)
                ->when($line === null, fn ($q) => $q->whereNull('line'), fn ($q) => $q->where('line', $line))
                ->groupBy('match_id', 'bookmaker_id'));

        $rows = DB::table('goal_odds_snapshots as o')
            ->leftJoin('odds_quote_verifications as v', function ($j) use ($market, $line) {
                $j->on('v.match_id', '=', 'o.match_id')->on('v.bookmaker_id', '=', 'o.bookmaker_id')->where('v.market', $market)->where('v.line', $line ?? 0);
            })
            ->whereIn('o.observation_id', $latestObservations)
            ->get(['o.id', 'o.match_id', 'o.bookmaker_id', 'o.observation_id', 'o.selection', 'o.odd', 'o.provider_updated_at', 'o.fetched_at', 'o.kickoff_at',
                'v.snapshot_ref as v_ref', 'v.kickoff_at as v_kickoff', 'v.last_verified_at as v_at']);

        $out = [];
        foreach ($rows->groupBy('observation_id') as $observationId => $obs) {
            $first = $obs->first();
            $over = $obs->where('selection', $sides[0]);
            $under = $obs->where('selection', $sides[1]);
            $sameOrigin = $obs->every(fn ($r) => $r->match_id === $first->match_id && $r->bookmaker_id === $first->bookmaker_id
                && $r->fetched_at === $first->fetched_at && $r->kickoff_at === $first->kickoff_at);
            if ($obs->count() !== 2 || $over->count() !== 1 || $under->count() !== 1 || ! $sameOrigin) {
                continue;
            }
            if ($this->rules->assessVerified($first, (string) $observationId, $kickoff[$first->match_id] ?? null, [$over->first()->odd, $under->first()->odd], $now) === false) {
                continue;
            }
            $out[(int) $first->match_id][(int) $first->bookmaker_id] = [$sides[0] => $this->odd($over->first()->odd), $sides[1] => $this->odd($under->first()->odd)];
            $this->see($market, (int) $first->match_id, $first->fetched_at === null ? null : (string) $first->fetched_at);
        }

        return array_map('array_values', $out);
    }

    /** Odd as a fixed-scale decimal string (exact, whatever the driver returned). */
    private function odd(mixed $v): string
    {
        return number_format((float) $v, 6, '.', '');
    }
}
