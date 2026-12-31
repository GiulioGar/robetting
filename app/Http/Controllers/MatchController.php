<?php

namespace App\Http\Controllers;

use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchEvent;
use App\Models\Player;
use App\Services\Analytics\HeadToHeadCalculator;
use App\Services\Analytics\LeagueStandingsCalculator;
use App\Services\Analytics\UefaPhase;
use App\Services\Analytics\PlayerRecentLoadCalculator;
use App\Services\Analytics\TeamAgeProfileCalculator;
use App\Services\Analytics\TeamAnalyticsCalculator;
use App\Services\Analytics\TeamFormLevelCalculator;
use App\Services\Analytics\TeamScheduleLoadCalculator;
use App\Services\Analytics\TeamAbsenceImpactCalculator;
use App\Services\Analytics\TeamAvailabilityCalculator;
use App\Services\Analytics\TeamStarterContinuityCalculator;
use App\Services\Analytics\CompetitionStatisticsCalculator;
use App\Services\Analytics\TeamOpponentAdjustedPerformanceCalculator;
use App\Services\Analytics\TeamOpponentQualityCalculator;
use App\Services\Analytics\TeamStrengthComparisonCalculator;
use App\Services\Analytics\TeamTimeDecayedPerformanceCalculator;
use App\Models\Prediction;
use App\Services\Matches\ConfirmedZeroCards;
use App\Services\Matches\HomeFinishedMarketResolver;
use App\Services\Matches\HomeFinishedTimeline;
use App\Services\Matches\MatchChartsBuilder;
use App\Services\Matches\MatchDetailsBuilder;
use App\Services\Matches\MatchMarketOddsBuilder;
use App\Services\Odds\HomeOddsObservatory;
use App\Services\Odds\HomeValueComparison;
use App\Services\Odds\MarketConsensusService;
use App\Services\Odds\ModelMarketDiagnostics;
use App\Services\Matches\PreferredMatchStatisticResolver;
use App\Services\Prediction\TeamHistoryMatchEligibility;
use App\Services\DataSources\ApiFootball\ApiFootballGoalOddsSyncService;
use App\Services\Odds\GoalMarketComparator;
use App\Services\Prediction\Corner\CornerModelService;
use App\Services\Prediction\Fouls\FoulsModelService;
use App\Services\Prediction\Yellows\YellowsModelService;
use App\Services\Prediction\Sot\SotModelService;
use App\Services\Prediction\GoalMarketProbabilityCalculator;
use App\Services\Prediction\PublicMatchPredictionService;
use App\Services\Prediction\StatFamilyScope;
use App\Services\Prediction\StatPreview\MatchStatPreviewService;
use App\Services\Prediction\NationalPredictionService;
use App\Services\Prediction\PublicPredictionRefreshService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Serves scheduled, finished, and any other-status match on the same route,
 * but — Step 1B.2 — NOT with the same computation. `show()` classifies the
 * match into one of three view modes and only ever runs the heavy pre-match
 * analytics pipeline (13 calculators + their 2 historical-scan queries) for
 * 'pre_match'. 'finished' and 'other' get exclusively the real post-match
 * data (result/statistics/events/lineups) — no pre-match query/calculator is
 * executed for them, not merely hidden in the view. See $matchViewMode.
 */
class MatchController extends Controller
{
    private const H2H_LIMIT = 5;

    /**
     * Step 1B.2 — three internal view modes, deliberately NOT a general
     * enum/abstraction (per instructions, kept minimal for this step):
     *   - 'pre_match': status = scheduled. Unchanged behaviour (Step 1B.1
     *     baseline) — full pre-match analytics pipeline.
     *   - 'finished': status = finished. Real post-match content only.
     *   - 'other': anything else (today: awarded, abandoned; anticipated but
     *     never yet observed: live/postponed/suspended/cancelled/walkover).
     *     Safe fallback — same reduced computation as 'finished', no
     *     per-status special-casing invented here.
     */
    private function classifyViewMode(string $status): string
    {
        return match ($status) {
            'scheduled' => 'pre_match',
            'finished'  => 'finished',
            default     => 'other',
        };
    }
    private const DISPLAY_TIMEZONE = 'Europe/Rome';

    /** Homepage order of the competitions: 1) UEFA club competitions, 2) top-5 leagues, then everything else (also used by the odds observatory). */
    public const COMPETITION_ORDER = [
        'uefa-champions-league', 'uefa-europa-league', 'uefa-conference-league',
        'premier-league', 'serie-a', 'la-liga', 'bundesliga', 'ligue-1',
    ];

    /**
     * Day-by-day match index (Struttura portale, Step 1A). DB-only, no API
     * calls. "Day" boundaries are computed in Europe/Rome (same display
     * timezone used by matches.show) and converted to UTC for the query,
     * since kickoff_at is stored in UTC. No lower/upper bound on navigation —
     * ?date= accepts any Y-m-d, invalid/missing falls back to today.
     */
    public function index(Request $request): View
    {
        $date = $this->resolveRequestedDate($request->query('date'));

        // Step 1D — half-open interval [start of day, start of NEXT day),
        // not inclusive endOfDay(): equivalent for any normal datetime value,
        // but immune to any theoretical microsecond-boundary edge case and
        // the more conventional pattern for a day-range query. Both bounds
        // are computed from the same Europe/Rome-anchored $date, converted
        // to UTC only for the comparison, exactly as before — no change in
        // which day a match belongs to, forward or backward.
        $dayStartUtc = $date->copy()->utc();
        $nextDayStartUtc = $date->copy()->addDay()->utc();

        // Step 152: the national-league batch import is descriptive data - it never fills the daily dashboard.
        $matches = FootballMatch::visibleOnHome()->with(['competition:id,name,slug', 'homeTeam:id,name', 'awayTeam:id,name'])
            ->where('kickoff_at', '>=', $dayStartUtc)
            ->where('kickoff_at', '<', $nextDayStartUtc)
            ->orderBy('kickoff_at')
            ->get();

        // Step 1D — public_latest is only ever generated for scheduled
        // fixtures (PublicPredictionRefreshService); skipping the lookup for
        // every other status avoids a pointless IN(...) over finished/other
        // match ids on a day with a lot of past matches, and keeps the blade
        // from ever needing to special-case a stale row left over from
        // before a match was played.
        // UI phase 4.2: the read now covers every match of the day. A stored row is never rewritten after kickoff, so for live and
        // finished matches it is still the ORIGINAL pre-match estimate; nothing is generated here (no retroactive prediction).
        $kickoffs = $matches->pluck('kickoff_at', 'id');
        // Step 143 — a stored preview only counts as pre-match when it was generated BEFORE the kickoff of that match
        // (a row written after the kickoff, e.g. while the status still lags, is never shown as a pre-match probability).
        // UI phase 5.4: FINISHED matches show what happened (real totals, below) and no probability at all on the home, so their stored
        // pre-match rows are not even read here (they stay on the Match page). Live and scheduled matches keep their predictive content.
        $predictive = $matches->reject(fn (FootballMatch $m) => $m->status === 'finished');
        $predictions = $this->publicPredictions($predictive->pluck('id'))->filter(
            fn (Prediction $p) => $kickoffs->get($p->match_id) !== null && $p->generated_at !== null && $p->generated_at->lt($kickoffs->get($p->match_id))
        );
        // Selected market (validated GET parameters, safe fallback) and its Over/Under per match: GOAL = arithmetic on the lambdas of the stored
        // row; the statistical families = ONE aggregated read of match_stat_previews. No feature builder, no per-match query.
        $market = $this->resolveMarket($request);
        $marketData = $market['family'] !== null
            ? $this->statMarketOverUnder($predictive, $market['family'], $market['line'])
            : ($market['btts'] ? $this->goalBtts($predictions) : $this->goalOverUnder($predictions, $market['line']));
        // Experimental "Quota media + VALUE" (flag): scheduled, not-yet-started matches only; GOAL Over/Under (or G/G) only when GOAL is the selected market.
        $valueComparison = app(HomeValueComparison::class)->build($predictive, $predictions, $market['family'] === null ? $marketData : null, $market['family'] === null ? $market['line'] : null, null, $market['btts']);
        // Real totals of the selected market for the finished matches (any competition, with or without a prediction): batched, no feature builder.
        $finishedMarket = app(HomeFinishedMarketResolver::class)->resolve($matches, $market);
        // Goal / red-card timeline between result and statistics (one events query; only when the events reproduce the final score).
        $finishedTimeline = app(HomeFinishedTimeline::class)->build($matches);

        // Homepage order: 1) UEFA club competitions, 2) top-5 leagues, 3) everything else (alphabetical).
        $competitionOrder = self::COMPETITION_ORDER;
        $matchesByCompetition = $matches
            // Group by competition ID, never by name: different competitions share names (e.g. "Premier League" of England, Ukraine, Armenia)
            // and a name-keyed group took the slug of whichever match came first, hiding the English league among "Altre competizioni".
            ->groupBy(fn (FootballMatch $m) => $m->competition_id)
            ->sortBy(function (Collection $group) use ($competitionOrder) {
                $pos = array_search($group->first()->competition->slug, $competitionOrder, true);

                return [$pos === false ? count($competitionOrder) : $pos, $group->first()->competition->name];
            });

        $today = Carbon::now(self::DISPLAY_TIMEZONE)->startOfDay();

        // Empty day: point to the nearest days that DO have matches (two light queries, only in that case).
        $nearestPrev = $nearestNext = null;
        if ($matches->isEmpty()) {
            $prev = FootballMatch::visibleOnHome()->where('kickoff_at', '<', $dayStartUtc)->max('kickoff_at');
            $next = FootballMatch::visibleOnHome()->where('kickoff_at', '>=', $nextDayStartUtc)->min('kickoff_at');
            $nearestPrev = $prev ? Carbon::parse($prev, 'UTC')->setTimezone(self::DISPLAY_TIMEZONE)->format('Y-m-d') : null;
            $nearestNext = $next ? Carbon::parse($next, 'UTC')->setTimezone(self::DISPLAY_TIMEZONE)->format('Y-m-d') : null;
        }

        // Sidebar "Osservatorio Quote" (feature flag): stored snapshots only. Its crests are resolved in the SAME logo read as the day's matches.
        $oddsObservatory = config('odds-observatory.enabled') ? app(HomeOddsObservatory::class)->build() : null;

        return view('matches.index', [
            'date'       => $date,
            'matchesByCompetition' => $matchesByCompetition,
            'logoIds'    => $this->logoIdsFor($oddsObservatory === null ? $matches : $matches->concat($oddsObservatory['events'])),
            'oddsObservatory' => $oddsObservatory,
            'nearestPrev' => $nearestPrev,
            'nearestNext' => $nearestNext,
            'predictions' => $predictions,
            'market' => $market,
            'marketData' => $marketData,
            'finishedMarket' => $finishedMarket,
            'finishedTimeline' => $finishedTimeline,
            'valueComparison' => $valueComparison,
            'prevDate'   => $date->copy()->subDay()->format('Y-m-d'),
            'nextDate'   => $date->copy()->addDay()->format('Y-m-d'),
            'todayDate'  => $today->format('Y-m-d'),
            'isToday'    => $date->isSameDay($today),
        ]);
    }

    /** Home market selector: key => label (selector), short label (column header), statistical family (null = GOAL, computed from the 1X2 lambdas). */
    private const MARKETS = [
        'goal'   => ['label' => 'GOAL',              'short' => 'GOAL',        'family' => null],
        'corner' => ['label' => 'Corner',            'short' => 'Corner',      'family' => 'corner'],
        'sot'    => ['label' => 'Tiri in porta',     'short' => 'Tiri in porta', 'family' => 'sot'],
        'falli'  => ['label' => 'Falli',             'short' => 'Falli',       'family' => 'fouls'],
        'gialli' => ['label' => 'Cartellini gialli', 'short' => 'Gialli',      'family' => 'yellows'],
    ];
    private const GOAL_DEFAULT_LINE = 2.5;
    /** ?soglia value of the GOAL "G/G" option (both teams to score), offered after the Over/Under lines. */
    public const BTTS_OPTION = 'gg';
    /** A preview whose teams have fewer valid matches than this in the last-10 window is flagged "storico limitato". */
    private const LIMITED_HISTORY_N10 = 5;

    /**
     * Validated ?mercato / ?soglia (anything unknown or unsupported falls back to GOAL / the market default line).
     * GOAL also accepts ?soglia=gg (both teams to score): `btts` is then true and `line` stays the default line (the finished cards' U/O).
     *
     * @return array{key: string, label: string, short: string, family: ?string, btts: bool, line: float, default_line: float, lines: list<float>, options: array<string, array{label: string, default_line: float}>}
     */
    private function resolveMarket(Request $request): array
    {
        $key = $request->query('mercato');
        $key = is_string($key) && isset(self::MARKETS[$key]) ? $key : 'goal';
        $def = self::MARKETS[$key];
        $lines = $def['family'] === null
            ? GoalMarketProbabilityCalculator::TOTAL_LINES
            : array_map('floatval', (array) config('stat-previews.lines.' . $def['family'], []));
        $default = $def['family'] === null ? self::GOAL_DEFAULT_LINE : (MatchStatPreviewService::mainLine($def['family']) ?? ($lines[0] ?? self::GOAL_DEFAULT_LINE));
        $raw = $request->query('soglia');
        $btts = $def['family'] === null && $raw === self::BTTS_OPTION;
        $line = ! $btts && is_string($raw) && is_numeric($raw) && in_array((float) $raw, $lines, true) ? (float) $raw : $default;

        $options = [];
        foreach (self::MARKETS as $k => $o) {
            $options[$k] = ['label' => $o['label'], 'default_line' => $o['family'] === null ? self::GOAL_DEFAULT_LINE : (MatchStatPreviewService::mainLine($o['family']) ?? 0.0)];
        }

        return ['key' => $key, 'label' => $def['label'], 'short' => $def['short'], 'family' => $def['family'], 'btts' => $btts, 'line' => $line, 'default_line' => $default, 'lines' => $lines, 'options' => $options];
    }

    /**
     * Over/Under of a statistical family per match id, ONE aggregated read (match_stat_previews). Only previews that are usable are returned:
     * available, generated BEFORE the match's current kickoff and for that same kickoff, not stale for a match that has not started,
     * competition still supported, and the requested line stored. Unavailable / obsolete / post-kickoff rows simply give no entry.
     *
     * @param  Collection<int, FootballMatch>  $matches
     * @return array<int, array{over: float, under: float, scope: string, limited: bool}>
     */
    private function statMarketOverUnder(Collection $matches, string $family, float $line): array
    {
        $rows = MatchStatPreviewService::forMatches($matches->pluck('id'), [$family]);
        $now = Carbon::now();
        $out = [];
        foreach ($matches as $m) {
            $p = $rows[$m->id][$family] ?? null;
            if ($p === null || ! $p->isAvailable() || $m->kickoff_at === null || $p->generated_at === null
                || ! $p->generated_at->lt($m->kickoff_at) || $p->isForDifferentKickoff($m->kickoff_at)
                || $p->isStale($now, $m->status !== 'scheduled')
                || StatFamilyScope::resolve($m->competition?->slug) === null) {
                continue;
            }
            $l = $p->totalLine($line);
            if ($l === null) {
                continue;
            }
            $f = (array) ($p->meta_json['features'] ?? []);
            $n = [$f['h_n10'] ?? $f['h_ny10'] ?? null, $f['a_n10'] ?? $f['a_ny10'] ?? null];
            $out[(int) $m->id] = ['over' => $l['over'], 'under' => $l['under'], 'scope' => (string) $p->scope,
                'limited' => ! in_array(null, $n, true) && min($n) < self::LIMITED_HISTORY_N10];
        }

        return $out;
    }

    /**
     * Over/Under of GOAL for the selected line per match id from the persisted Candidate47 row (no DB, no feature builder). Same conditions as
     * goalMarkets(): the stored model must be Candidate47 and lambda3 present; otherwise (or on invalid inputs) the match simply has no GOAL entry.
     *
     * @param  Collection<int, Prediction>  $predictions  keyed by match_id
     * @return array<int, array{over: float, under: float}>
     */
    private function goalOverUnder(Collection $predictions, float $totalLine): array
    {
        $out = [];
        foreach ($predictions as $matchId => $p) {
            if ($p->model_key !== PublicMatchPredictionService::MODEL_CANDIDATE_V2 || $p->lambda3 === null) {
                continue;
            }
            $lh = (float) $p->lambda_home;
            $la = (float) $p->lambda_away;
            try {
                $line = GoalMarketProbabilityCalculator::calculate($lh, $la, GoalMarketProbabilityCalculator::effectiveLambda3($lh, $la, (float) $p->lambda3))['total_goals'][number_format($totalLine, 1, '.', '')] ?? null;
            } catch (\InvalidArgumentException) {
                continue;
            }
            if ($line !== null) {
                $out[(int) $matchId] = ['over' => (float) $line['over'], 'under' => (float) $line['under']];
            }
        }

        return $out;
    }

    /**
     * GOAL "both teams to score" per match id from the persisted Candidate47 row: same model conditions as goalOverUnder() (no DB, no feature builder).
     *
     * @param  Collection<int, Prediction>  $predictions  keyed by match_id
     * @return array<int, array{yes: float, no: float}>
     */
    private function goalBtts(Collection $predictions): array
    {
        $out = [];
        foreach ($predictions as $matchId => $p) {
            if ($p->model_key !== PublicMatchPredictionService::MODEL_CANDIDATE_V2 || $p->lambda3 === null) {
                continue;
            }
            $lh = (float) $p->lambda_home;
            $la = (float) $p->lambda_away;
            try {
                $btts = GoalMarketProbabilityCalculator::calculate($lh, $la, GoalMarketProbabilityCalculator::effectiveLambda3($lh, $la, (float) $p->lambda3))['btts'];
            } catch (\InvalidArgumentException) {
                continue;
            }
            $out[(int) $matchId] = ['yes' => (float) $btts['yes'], 'no' => (float) $btts['no']];
        }

        return $out;
    }

    /**
     * API-Football logo ids already stored in the *_external_ids tables, for every team and competition of the day, in ONE
     * UNION query (no API call, no per-row lookup).
     *
     * @param  Collection<int, FootballMatch>  $matches
     * @return array{teams: array<int, string>, competitions: array<int, string>}
     */
    private function logoIdsFor(Collection $matches): array
    {
        if ($matches->isEmpty()) {
            return ['teams' => [], 'competitions' => []];
        }

        $teamIds = $matches->pluck('home_team_id')->merge($matches->pluck('away_team_id'))->unique()->values();
        $competitionIds = $matches->pluck('competition_id')->unique()->values();

        $rows = \DB::table('team_external_ids as t')
            ->join('data_sources as d', 'd.id', '=', 't.data_source_id')
            ->where('d.slug', 'api-football')
            ->whereIn('t.team_id', $teamIds)
            ->select(\DB::raw("'team' as kind"), 't.team_id as ref_id', 't.external_id')
            ->unionAll(
                \DB::table('competition_external_ids as c')
                    ->join('data_sources as d2', 'd2.id', '=', 'c.data_source_id')
                    ->where('d2.slug', 'api-football')
                    ->whereIn('c.competition_id', $competitionIds)
                    ->select(\DB::raw("'competition' as kind"), 'c.competition_id as ref_id', 'c.external_id')
            )
            ->get();

        return [
            'teams' => $rows->where('kind', 'team')->pluck('external_id', 'ref_id')->map(fn ($v) => (string) $v)->all(),
            'competitions' => $rows->where('kind', 'competition')->pluck('external_id', 'ref_id')->map(fn ($v) => (string) $v)->all(),
        ];
    }

    private function resolveRequestedDate(?string $dateParam): Carbon
    {
        if ($dateParam !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) {
            try {
                $parsed = Carbon::createFromFormat('!Y-m-d', $dateParam, self::DISPLAY_TIMEZONE);
                if ($parsed !== false && $parsed->format('Y-m-d') === $dateParam) {
                    return $parsed->startOfDay();
                }
            } catch (\Exception) {
                // falls through to today below
            }
        }

        return Carbon::now(self::DISPLAY_TIMEZONE)->startOfDay();
    }

    /**
     * Step 1A.5 — PUBLIC_LATEST 1X2 preview for the day's matches, read ONLY
     * from already-persisted `predictions` rows (purpose=public_latest,
     * model_key=candidate47_structural_log) via a single batch query. NO
     * live pipeline call, NO FULL59 fallback, NO per-match loop: a match with
     * no persisted row simply gets no entry in the returned map (the view
     * already renders that as "no percentages shown", same as before).
     *
     * The application-level invariant is "at most one current row per
     * match_id+model_key", but this query stays robust even if that were
     * ever violated: ordering ascending by generated_at before keyBy() means
     * the LAST (freshest) row for a given match_id is the one that survives
     * the dedup, never an older duplicate.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $matchIds
     * @return \Illuminate\Support\Collection<int, Prediction>  keyed by match_id
     */
    private function publicPredictions(Collection $matchIds): Collection
    {
        if ($matchIds->isEmpty()) {
            return collect();
        }

        // National leagues (results-only 1X2) have their own model_key: 1X2 only, every GOAL / VALUE consumer filters on Candidate47.
        $modelKeys = [PublicPredictionRefreshService::MODEL_KEY];
        if (NationalPredictionService::publicSlugs() !== []) {
            $modelKeys[] = NationalPredictionService::modelKey();
        }

        return Prediction::whereIn('match_id', $matchIds)
            ->where('purpose', Prediction::PURPOSE_PUBLIC_LATEST)
            ->whereIn('model_key', $modelKeys)
            ->orderBy('generated_at')
            ->get()
            ->keyBy('match_id');
    }

    public function show(Request $request, FootballMatch $match, PublicMatchPredictionService $publicPredictionService): View
    {
        $match->load(['competition.country', 'season', 'homeTeam', 'awayTeam']);

        $matchViewMode = $this->classifyViewMode($match->status);

        // Opt-in only (?debug_predict=1) — never shown by default. Diagnostic-only
        // display of model_used/fallback_reason for internal visual testing (e.g.
        // UEFA Champions League fixtures); the public "Pronostico Robetting" box
        // otherwise never leaks technical details (P17B invariant, unchanged).
        $showPredictionDiagnostics = $request->boolean('debug_predict');
        // Opt-in only (?debug_stats=1): the technical E1-E12 blocks of Statistiche Dettagliate. Display only, changes no number.
        $showTechnicalStats = $request->boolean('debug_stats');

        $lineupDsSlug = config('imports.lineups_source_slug', 'api-football');
        $lineupDs     = DataSource::where('slug', $lineupDsSlug)->first();
        $lineups      = $lineupDs
            ? $match->lineups()
                ->with('players')
                ->where('data_source_id', $lineupDs->id)
                ->get()
                ->keyBy('team_id')
            : collect();

        $matchEvents = MatchEvent::where('match_id', $match->id)
            ->orderBy('minute')
            ->orderBy('id')
            ->get();

        $data = [
            'match'         => $match,
            'matchViewMode' => $matchViewMode,
            'matchEvents'   => $matchEvents,
            'lineups'       => $lineups,
            'showPredictionDiagnostics' => $showPredictionDiagnostics,
            'showTechnicalStats' => $showTechnicalStats,
            // Raw 1X2 market (Odds V1, certified pre-match snapshots only) — information only, no value logic.
            'marketOdds'    => MatchMarketOddsBuilder::forMatch((int) $match->id),
        ];

        if ($matchViewMode === 'pre_match') {
            // Real match-level statistics are still shown for a pre-match
            // fixture if it somehow already has any (defensive — normally
            // empty before kickoff), so this stays outside the mode branch
            // in spirit but is computed together with the rest below since
            // it needs $homePrevious/$awayPrevious either way.
            // Reuse identical match_player_statistics reads (calculators + prediction) within this request only.
            $playerStatsCache = app(\App\Services\Analytics\PlayerStatsRequestCache::class);
            $playerStatsCache->enable();
            try {
                $data = array_merge($data, $this->buildPreMatchData($match, $publicPredictionService, $showPredictionDiagnostics));
            } finally {
                $playerStatsCache->flush();
            }
        } else {
            // 'finished' / 'other' — Step 1B.2: NOT merely hidden in the
            // view, genuinely never computed. No previousMatches()/
            // allCompetitionPreviousMatches() scan, none of the 13 pre-match
            // calculators, no prediction pipeline call.
            $matchStatistics = PreferredMatchStatisticResolver::forMatchIds(collect([$match->id]));
            $data['matchStatistic']   = $matchStatistics->get($match->id);
            $data['publicPrediction'] = null;
        }

        // Value Engine V1 — diagnostic only (no value/threshold/stake/recommendation).
        $data['marketComparison'] = $this->marketComparison($match, $matchViewMode, $data['publicPrediction'] ?? null);

        // GOAL markets derived from the lambdas of the SAME public prediction (no second prediction call, nothing stored).
        $data['goalMarkets'] = $this->goalMarkets($data['publicPrediction'] ?? null);

        // Robetting vs bookmaker GOAL quotes (diagnostic, no recommendation): the SAME current prediction as above,
        // evaluated as of now(). forMatch() (official predictions, historical evaluation) is deliberately not used here.
        $data['goalComparison'] = $data['goalMarkets'] === null
            ? null
            : $this->goalComparison($match, $data['publicPrediction']);
        // Distinguishes "not yet collected" from "never collected for this competition" in the empty-state message.
        $data['goalOddsInScope'] = ApiFootballGoalOddsSyncService::inScope($match->competition?->slug);

        // CORNER (experimental): pre-match only, computed live from the versioned artifact (nothing stored).
        $data['cornerAnalysis'] = $this->cornerAnalysis($match, $matchViewMode);
        $data['sotAnalysis'] = $this->sotAnalysis($match, $matchViewMode);
        $data['foulsAnalysis'] = $this->foulsAnalysis($match, $matchViewMode);
        $data['yellowsAnalysis'] = $this->yellowsAnalysis($match, $matchViewMode);
        $data['unsupportedFamilies'] = $this->unsupportedFamilies;

        $data['formLevels'] = $this->formLevels($match);
        $data['pageLayout'] = $this->pageLayoutData($match);
        $data['matchInsight'] = $this->matchInsight($match, $data);
        // Same box while Confronto Squadre is open: one comment per scope (all matches | this competition).
        $data['compareInsight'] = array_map(fn (array $scope) => \App\Services\Matches\MatchComparisonInsightBuilder::build(
            $match->homeTeam->name, $match->awayTeam->name, $scope, $match->competition->name), $data['scopes'] ?? []);
        // Same box while Statistiche Dettagliate is open: a comment on the numbers of that tab.
        $data['statsInsight'] = isset($data['matchDetails']) ? \App\Services\Matches\MatchStatsInsightBuilder::build(
            $match->homeTeam->name, $match->awayTeam->name, $data['matchDetails'],
            ['home' => $data['homeStarterContinuity']['average_starters_retained'] ?? null, 'away' => $data['awayStarterContinuity']['average_starters_retained'] ?? null],
        ) : null;
        // Sidebar "Quote principali": mean bookmaker odds only (market information, no fair odd / VALUE next to them).
        $data['mainQuotes'] = $matchViewMode === 'pre_match' ? app(HomeValueComparison::class)->mainQuotes($match) : null;

        return view('matches.show', $data);
    }

    /**
     * Presentation-only data for the Match page layout: API-Football logo ids (already stored in the *_external_ids
     * tables, no API call) and a compact league standings snapshot as of the match kickoff (finished matches only,
     * LeagueStandingsCalculator as used by the competition page). Nothing here feeds any model or probability.
     *
     * @return array{logos: array{home: ?string, away: ?string, competition: ?string}, standings: ?array}
     */
    private function pageLayoutData(FootballMatch $match): array
    {
        // One UNION query for the three logo ids (teams + competition).
        $externalIds = \DB::table('team_external_ids as t')
            ->join('data_sources as d', 'd.id', '=', 't.data_source_id')
            ->where('d.slug', 'api-football')
            ->whereIn('t.team_id', [$match->home_team_id, $match->away_team_id])
            ->select(\DB::raw("'team' as kind"), 't.team_id as ref_id', 't.external_id')
            ->unionAll(
                \DB::table('competition_external_ids as c')
                    ->join('data_sources as d2', 'd2.id', '=', 'c.data_source_id')
                    ->where('d2.slug', 'api-football')
                    ->where('c.competition_id', $match->competition_id)
                    ->select(\DB::raw("'competition' as kind"), 'c.competition_id as ref_id', 'c.external_id')
            )
            ->get();
        $teamIds = $externalIds->where('kind', 'team')->pluck('external_id', 'ref_id');
        $competitionExternal = $externalIds->firstWhere('kind', 'competition')?->external_id;

        $standings = null;
        if ($match->kickoff_at !== null && $match->competition?->format === 'league') {
            $crestSub = fn (string $col) => \DB::table('team_external_ids as te')->join('data_sources as ds', 'ds.id', '=', 'te.data_source_id')
                ->where('ds.slug', 'api-football')->whereColumn('te.team_id', $col)->limit(1)->select('te.external_id');
            // One joined query; plain objects expose the same fields LeagueStandingsCalculator reads (no Eloquent hydration).
            $rows = \DB::table('matches as m')
                ->join('teams as h', 'h.id', '=', 'm.home_team_id')
                ->join('teams as a', 'a.id', '=', 'm.away_team_id')
                ->where('m.competition_id', $match->competition_id)
                ->where('m.season_id', $match->season_id)
                ->where('m.status', 'finished')
                ->where('m.kickoff_at', '<', $match->kickoff_at)
                ->select(['m.home_team_id', 'm.away_team_id', 'm.status', 'm.home_score_ft', 'm.away_score_ft', 'h.name as home_name', 'a.name as away_name'])
                // crest ids ride along in the same query (correlated, so a team with several ids never duplicates a match row)
                ->selectSub($crestSub('m.home_team_id'), 'home_ext')
                ->selectSub($crestSub('m.away_team_id'), 'away_ext')
                ->get()
                ->map(function ($r) {
                    $r->homeTeam = (object) ['name' => $r->home_name];
                    $r->awayTeam = (object) ['name' => $r->away_name];

                    return $r;
                });
            if ($rows->isNotEmpty()) {
                $table = LeagueStandingsCalculator::calculate($rows);
                $focus = [(int) $match->home_team_id, (int) $match->away_team_id];
                $shown = array_values(array_filter($table, fn ($r) => $r['position'] <= 5 || in_array($r['team_id'], $focus, true)));
                $rowLogos = [];
                foreach ($rows as $r) {
                    if ($r->home_ext !== null) { $rowLogos[(int) $r->home_team_id] = $r->home_ext; }
                    if ($r->away_ext !== null) { $rowLogos[(int) $r->away_team_id] = $r->away_ext; }
                }
                $shown =array_map(fn ($r) => $r + ['logo' => isset($rowLogos[$r['team_id']]) ? (string) $rowLogos[$r['team_id']] : null], $shown);
                $standings = ['rows' => $shown, 'focus' => $focus, 'total' => count($table)];
            }
        }

        return [
            'logos' => [
                'home'        => isset($teamIds[$match->home_team_id]) ? (string) $teamIds[$match->home_team_id] : null,
                'away'        => isset($teamIds[$match->away_team_id]) ? (string) $teamIds[$match->away_team_id] : null,
                'competition' => $competitionExternal !== null ? (string) $competitionExternal : null,
            ],
            'standings' => $standings,
        ];
    }

    /**
     * "Il nostro insight" (display only): gathers the numbers the page already computed and lets MatchInsightBuilder pick the
     * headline and the most notable signals. Only with a public prediction (pre-match); nothing is queried here.
     */
    private function matchInsight(FootballMatch $match, array $data): ?array
    {
        $pp = $data['publicPrediction'] ?? null;
        if ($pp === null) {
            return null;
        }
        $families = [];
        foreach (['corner' => 'cornerAnalysis', 'sot' => 'sotAnalysis', 'fouls' => 'foulsAnalysis', 'yellows' => 'yellowsAnalysis'] as $k => $var) {
            $an = $data[$var] ?? null;
            if (! empty($an['available']) && isset($an['expected_total'])) {
                $families[$k] = (float) $an['expected_total'];
            }
        }
        $form = [];
        foreach (['home', 'away'] as $side) {
            $f = $data['formLevels'][$side] ?? null;
            $form[$side] = ($f['available'] ?? false) && (int) ($f['matches'] ?? 0) >= 5 ? (int) $f['points'] : null;
        }
        $venue = $data['awayRecentAwayAnalytics'] ?? null;
        $absences = [];
        foreach (['home', 'away'] as $side) {
            $g = $data['sideAbsences'][$side] ?? null;
            $absences[$side] = $g === null ? null
                : ['out' => count($g['suspended']) + count($g['injured']) + count($g['other']), 'suspended' => count($g['suspended'])];
        }
        $h2h = collect($data['h2hMatches'] ?? [])->take(5);
        $schedule = [];
        foreach (['home' => 'homeScheduleLoad', 'away' => 'awayScheduleLoad'] as $side => $var) {
            $s = $data[$var] ?? null;
            $schedule[$side] = $s === null ? null : ['rest_days' => $s['rest_days'] ?? null, 'm14' => $s['matches_last_14_days'] ?? null];
        }

        return \App\Services\Matches\MatchInsightBuilder::build([
            'home' => $match->homeTeam->name,
            'away' => $match->awayTeam->name,
            'x12' => ['home' => (float) $pp['probability_home'], 'draw' => (float) $pp['probability_draw'], 'away' => (float) $pp['probability_away']],
            'over25' => $data['goalMarkets']['total_goals']['2.5']['over'] ?? null,
            'btts' => $data['goalMarkets']['btts']['yes'] ?? null,
            'families' => $families,
            'form' => $form,
            'away_venue_wins' => $venue !== null && (int) ($venue['matches_played'] ?? 0) >= 5 ? (int) $venue['wins'] : null,
            'absences' => $absences,
            'h2h' => ['n' => $h2h->count(),
                'over' => $h2h->filter(fn ($m) => $m->home_score_ft + $m->away_score_ft >= 3)->count(),
                'btts' => $h2h->filter(fn ($m) => $m->home_score_ft > 0 && $m->away_score_ft > 0)->count()],
            'schedule' => $schedule,
        ]);
    }

    /**
     * Sidebar "Indisponibili" (display only, never feeds a model): the forced absentees of TeamAvailabilityCalculator split
     * into suspended / injured / other, plus the players the provider lists as doubtful ("Questionable", same certified
     * pre-match snapshot). Each player carries name, role and photo (stored photo_url, else the API-Football picture by id).
     *
     * @return array{home: ?array, away: ?array}  null side = snapshot not covered
     */
    private function sideAbsences(FootballMatch $match, array $homeAv, array $awayAv): array
    {
        $doubtful = collect();
        if ($homeAv['injuries_covered'] || $awayAv['injuries_covered']) {
            $doubtful = \App\Models\PlayerAbsence::where('match_id', $match->id)
                ->where('absence_type', 'Questionable')
                ->get(['player_id', 'team_id', 'reason']);
        }
        $ids = collect($homeAv['absentees'])->merge($awayAv['absentees'])->pluck('player_id')->merge($doubtful->pluck('player_id'))->unique()->values();
        $players = $ids->isEmpty() ? collect() : Player::whereIn('id', $ids)->get(['id', 'name', 'position', 'photo_url'])->keyBy('id');
        $apiIds = $this->apiPlayerIds($ids);
        $card = function (int $playerId, ?string $reason) use ($players, $apiIds) {
            $p = $players[$playerId] ?? null;
            $photo = $this->playerPhoto($p, $apiIds[$playerId] ?? null);

            return ['player_id' => $playerId, 'name' => $p?->name ?? ('Giocatore #' . $playerId), 'role' => self::PLAYER_ROLES[$p?->position ?? ''] ?? null,
                'photo' => $photo, 'reason' => $reason] + \App\Services\Matches\AbsenceReasonLabel::describe($reason);
        };

        $out = [];
        foreach (['home' => [$homeAv, (int) $match->home_team_id], 'away' => [$awayAv, (int) $match->away_team_id]] as $side => [$av, $teamId]) {
            if (! $av['injuries_covered']) {
                $out[$side] = null;
                continue;
            }
            $groups = ['suspended' => [], 'injured' => [], 'other' => [], 'doubtful' => []];
            foreach ($av['absentees'] as $a) {
                $c = $card((int) $a['player_id'], $a['reason']);
                $groups[$c['group']][] = $c;
            }
            $outIds = array_column($av['absentees'], 'player_id');
            foreach ($doubtful->where('team_id', $teamId) as $d) {
                if (! in_array((int) $d->player_id, $outIds, true)) {
                    $groups['doubtful'][] = $card((int) $d->player_id, $d->reason);
                }
            }
            $out[$side] = $groups;
        }

        return $out;
    }

    /**
     * "Giocatori più utilizzati" (display only): per side, the players with most minutes in the team's last 5 matches with player
     * statistics. Players without minutes in that window (e.g. sold) are left out.
     *
     * @param  array{home: array, away: array}  $load  PlayerRecentLoadCalculator output per side
     * @param  array<int, array<string,mixed>>  $people  detailPlayers()
     * @return array{home: list<array<string,mixed>>, away: list<array<string,mixed>>}
     */
    private function keyPlayers(array $load, array $people, int $limit = 6): array
    {
        $top = array_map(fn (array $rows) => collect($rows)->filter(fn ($r) => ($r['minutes_last_5_matches'] ?? 0) > 0)
            ->sortBy([['minutes_last_5_matches', 'desc'], ['starts_last_5_matches', 'desc']])->take($limit), $this->withPlayerIds($load));

        return array_map(fn (Collection $rows) => $rows->map(fn (array $r) => $people[$r['player_id']] + [
            'minutes' => (int) $r['minutes_last_5_matches'],
            'starts'  => (int) $r['starts_last_5_matches'],
        ])->values()->all(), $top);
    }

    /**
     * Everybody named in Statistiche Dettagliate, keyed by player id: short name (as in the official line-ups, else the stored one),
     * role, photo and whether the player misses this match.
     *
     * @return array<int, array{player_id: int, name: string, role: ?string, photo: ?string, absent: bool}>
     */
    private function detailPlayers(FootballMatch $match, array $eleven, array $load, array $availability, Collection $matchIds, Collection $extraIds): array
    {
        $absent = collect($availability)->flatMap(fn ($a) => array_column($a['absentees'], 'player_id'))->map(fn ($id) => (int) $id);
        $ids = collect($load)->flatMap(fn (array $rows) => array_keys(array_filter($rows, fn ($r) => ($r['minutes_last_5_matches'] ?? 0) > 0)))
            ->merge(collect($eleven)->flatMap(fn ($e) => collect($e['lines'])->flatten(1)->pluck('player_id')))
            ->merge($absent)->merge($extraIds)->unique()->values();
        $players = $ids->isEmpty() ? collect() : Player::whereIn('id', $ids)->get(['id', 'name', 'position', 'photo_url'])->keyBy('id');
        $apiIds = $this->apiPlayerIds($ids);
        $short = MatchDetailsBuilder::shortNames([(int) $match->home_team_id, (int) $match->away_team_id], $matchIds, $apiIds->values());
        $positions = $eleven['home']['positions'] + $eleven['away']['positions'];
        $byLetter = ['G' => 'Portiere', 'D' => 'Difensore', 'M' => 'Centrocampista', 'F' => 'Attaccante'];

        return $ids->mapWithKeys(function (int $id) use ($players, $apiIds, $short, $positions, $byLetter, $absent) {
            $p = $players[$id] ?? null;

            return [$id => [
                'player_id' => $id,
                'name'      => $short[$apiIds[$id] ?? ''] ?? $p?->name ?? ('Giocatore #' . $id),
                'role'      => self::PLAYER_ROLES[$p?->position ?? ''] ?? $byLetter[$positions[$id] ?? ''] ?? null,
                'photo'     => $this->playerPhoto($p, $apiIds[$id] ?? null),
                'absent'    => $absent->contains($id),
            ]];
        })->all();
    }

    /**
     * Name and crest of the teams drawn on the map of the competition.
     *
     * @param  list<int>  $ids
     * @return array<int, array{name: string, ext: ?string}>
     */
    private function mapTeams(array $ids): array
    {
        $crests = \DB::table('team_external_ids as te')->join('data_sources as ds', 'ds.id', '=', 'te.data_source_id')
            ->where('ds.slug', 'api-football')->whereIn('te.team_id', $ids)->pluck('te.external_id', 'te.team_id');

        return \DB::table('teams')->whereIn('id', $ids)->pluck('name', 'id')
            ->map(fn ($name, $id) => ['name' => (string) $name, 'ext' => isset($crests[$id]) ? (string) $crests[$id] : null])->all();
    }

    /** The load arrays are keyed by player id: copy the id into each row. */
    private function withPlayerIds(array $load): array
    {
        return array_map(function (array $rows) {
            foreach ($rows as $id => $row) {
                $rows[$id] = ['player_id' => (int) $id] + $row;
            }

            return $rows;
        }, $load);
    }

    private const PLAYER_ROLES = ['Goalkeeper' => 'Portiere', 'Defender' => 'Difensore', 'Midfielder' => 'Centrocampista', 'Attacker' => 'Attaccante'];

    /** API-Football player ids keyed by player id. */
    private function apiPlayerIds(Collection $ids): Collection
    {
        return $ids->isEmpty() ? collect() : \DB::table('player_external_ids as p')
            ->join('data_sources as d', 'd.id', '=', 'p.data_source_id')
            ->where('d.slug', 'api-football')->whereIn('p.player_id', $ids)
            ->pluck('p.external_id', 'p.player_id');
    }

    /** Stored photo, else the API-Football picture by id, else null. */
    private function playerPhoto(?Player $p, mixed $apiId): ?string
    {
        return $p?->photo_url ?: ($apiId !== null ? 'https://media.api-sports.io/football/players/' . (int) $apiId . '.png' : null);
    }

    /**
     * Recent-form level per team (last 5 official finished matches before kickoff, any competition incl. results-only).
     *
     * @return array{home: array, away: array}
     */
    private function formLevels(FootballMatch $match): array
    {
        if ($match->kickoff_at === null) {
            $na = ['available' => false, 'level' => null, 'points' => null, 'matches' => 0, 'reason' => 'insufficient_matches'];

            return ['home' => $na, 'away' => $na];
        }

        $levels = [];
        $crestOf = fn (string $col) => \DB::table('team_external_ids as te')->join('data_sources as ds', 'ds.id', '=', 'te.data_source_id')
            ->where('ds.slug', 'api-football')->whereColumn('te.team_id', $col)->limit(1)->select('te.external_id');
        foreach (['home' => (int) $match->home_team_id, 'away' => (int) $match->away_team_id] as $side => $teamId) {
            $recent = FootballMatch::where('status', 'finished')
                ->whereNotNull('home_score_ft')
                ->whereNotNull('away_score_ft')
                ->where('kickoff_at', '<', $match->kickoff_at)
                ->where(fn ($q) => $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
                ->orderByDesc('kickoff_at')
                ->limit(TeamFormLevelCalculator::WINDOW)
                ->select(['id', 'status', 'kickoff_at', 'home_team_id', 'away_team_id', 'home_score_ft', 'away_score_ft', 'competition_id'])
                // Display only (pill tooltips): names, crests and competition in the same query, as correlated subselects.
                ->selectSub(\DB::table('teams')->whereColumn('teams.id', 'matches.home_team_id')->select('name')->limit(1), 'home_name')
                ->selectSub(\DB::table('teams')->whereColumn('teams.id', 'matches.away_team_id')->select('name')->limit(1), 'away_name')
                ->selectSub(\DB::table('competitions')->whereColumn('competitions.id', 'matches.competition_id')->select('name')->limit(1), 'comp_name')
                ->selectSub($crestOf('matches.home_team_id'), 'home_ext')
                ->selectSub($crestOf('matches.away_team_id'), 'away_ext')
                ->get();
            $levels[$side] = TeamFormLevelCalculator::calculate($recent, $teamId, $match->kickoff_at);
            // Display only: V/N/P of the same last-5 matches (newest first, like Confronto Squadre), for the banner pills.
            $ordered = $recent->values();
            $outcome = function ($m) use ($teamId) {
                $isHome = (int) $m->home_team_id === $teamId;
                $gf = $isHome ? $m->home_score_ft : $m->away_score_ft;
                $ga = $isHome ? $m->away_score_ft : $m->home_score_ft;

                return $gf > $ga ? 'V' : ($gf === $ga ? 'N' : 'P');
            };
            $levels[$side]['results'] = $ordered->map($outcome)->all();
            $levels[$side]['details'] = $ordered->map(fn ($m) => [
                'result' => $outcome($m),
                'date' => $m->kickoff_at?->copy()->setTimezone('Europe/Rome'),
                'competition' => $m->comp_name,
                'at_home' => (int) $m->home_team_id === $teamId,
                'home' => $m->home_name, 'away' => $m->away_name,
                'home_ext' => $m->home_ext, 'away_ext' => $m->away_ext,
                'home_score' => (int) $m->home_score_ft, 'away_score' => (int) $m->away_score_ft,
            ])->all();
        }

        return $levels;
    }

    /** Families whose model does not cover this competition (view: descriptive history only, never a prediction). */
    private array $unsupportedFamilies = [];

    /** Keeps the historical contract (null = section hidden) and records WHY, for the stats overview only. */
    private function nullIfUnsupported(string $family, array $result): ?array
    {
        if (($result['reason'] ?? null) === 'competition_not_supported') {
            $this->unsupportedFamilies[] = $family;

            return null;
        }

        return $result;
    }

    /**
     * "Analisi CORNER (sperimentale)". Null (section hidden) outside pre-match and for competitions the model does not cover
     * (the service returns before any feature query in that case); available=false renders a discreet "insufficient data" note.
     *
     * @return array<string, mixed>|null
     */
    private function cornerAnalysis(FootballMatch $match, string $matchViewMode): ?array
    {
        if ($matchViewMode !== 'pre_match') {
            return null;
        }

        try {
            $result = app(CornerModelService::class)->predictForMatch($match);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'reason' => 'error'];
        }

        return $this->nullIfUnsupported('corner', $result);
    }

    /**
     * "Analisi tiri in porta (sperimentale)". Same contract as cornerAnalysis(): null (section hidden) outside pre-match and for competitions
     * the model does not cover; available=false renders a discreet "insufficient data" note.
     *
     * @return array<string, mixed>|null
     */
    private function sotAnalysis(FootballMatch $match, string $matchViewMode): ?array
    {
        if ($matchViewMode !== 'pre_match') {
            return null;
        }

        try {
            $result = app(SotModelService::class)->predictForMatch($match);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'reason' => 'error'];
        }

        return $this->nullIfUnsupported('sot', $result);
    }

    /**
     * "Analisi falli (sperimentale)". Same contract as sotAnalysis(): null (section hidden) outside pre-match and for competitions
     * the model does not cover; available=false renders a discreet "insufficient data" note.
     *
     * @return array<string, mixed>|null
     */
    private function foulsAnalysis(FootballMatch $match, string $matchViewMode): ?array
    {
        if ($matchViewMode !== 'pre_match') {
            return null;
        }

        try {
            $result = app(FoulsModelService::class)->predictForMatch($match);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'reason' => 'error'];
        }

        return $this->nullIfUnsupported('fouls', $result);
    }

    /**
     * "Analisi cartellini gialli (sperimentale)". Same contract as foulsAnalysis(): null (section hidden) outside pre-match and for competitions the
     * model does not cover; available=false (also on a service error) renders a discreet "insufficient data" note.
     *
     * @return array<string, mixed>|null
     */
    private function yellowsAnalysis(FootballMatch $match, string $matchViewMode): ?array
    {
        if ($matchViewMode !== 'pre_match') {
            return null;
        }

        try {
            $result = app(YellowsModelService::class)->predictForMatch($match);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'reason' => 'error'];
        }

        return $this->nullIfUnsupported('yellows', $result);
    }

    /**
     * "Probabilità GOAL Robetting": Bivariate Poisson markets from the Candidate47 lambdas already used by the page.
     * Null (section hidden) when the prediction is missing, is the FULL59 fallback, or the lambdas are not valid.
     *
     * @param array<string, mixed>|null $publicPrediction
     * @return array<string, mixed>|null
     */
    private function goalMarkets(?array $publicPrediction): ?array
    {
        if ($publicPrediction === null
            || ($publicPrediction['fallback_used'] ?? true)
            || ($publicPrediction['model_used'] ?? null) !== PublicMatchPredictionService::MODEL_CANDIDATE_V2
            || ($publicPrediction['lambda3'] ?? null) === null) {
            return null;
        }

        $lh = (float) $publicPrediction['lambda_home'];
        $la = (float) $publicPrediction['lambda_away'];

        try {
            return GoalMarketProbabilityCalculator::calculate(
                $lh,
                $la,
                GoalMarketProbabilityCalculator::effectiveLambda3($lh, $la, (float) $publicPrediction['lambda3'])
            );
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $publicPrediction  eligible Candidate47 prediction (see goalMarkets())
     * @return array<string, mixed>
     */
    private function goalComparison(FootballMatch $match, array $publicPrediction): array
    {
        $asOf = now();

        return GoalMarketComparator::compare([
            'id'           => null,
            'generated_at' => $asOf,
            'lambda_home'  => (float) $publicPrediction['lambda_home'],
            'lambda_away'  => (float) $publicPrediction['lambda_away'],
            'lambda3'      => (float) $publicPrediction['lambda3'],
        ], GoalMarketComparator::quoteRows((int) $match->id, $asOf), $asOf);
    }

    /**
     * "Confronto Robetting vs mercato" (diagnostic). Candidate47 only.
     *  - pre_match: live Candidate47 prediction vs the market as of now();
     *  - finished: ONLY if an official Candidate47 prediction exists, vs the
     *    market as of that prediction's generated_at (never today's/closing odds);
     *  - otherwise: no comparison.
     *
     * @return array<string, mixed>|null
     */
    private function marketComparison(FootballMatch $match, string $mode, ?array $publicPrediction): ?array
    {
        $model = null;
        $asOf  = null;
        $source = null;
        $generatedAt = null;

        if ($mode === 'pre_match') {
            if ($publicPrediction !== null
                && ($publicPrediction['model_used'] ?? null) === PublicMatchPredictionService::MODEL_CANDIDATE_V2
                && ! ($publicPrediction['fallback_used'] ?? true)) {
                $model  = [
                    'home' => (float) $publicPrediction['probability_home'],
                    'draw' => (float) $publicPrediction['probability_draw'],
                    'away' => (float) $publicPrediction['probability_away'],
                ];
                $asOf   = now();
                $source = 'live';
            }
        } elseif ($match->status === 'finished') {
            $prediction = Prediction::where('match_id', $match->id)
                ->where('purpose', Prediction::PURPOSE_OFFICIAL)
                ->where('model_key', PublicMatchPredictionService::MODEL_CANDIDATE_V2)
                ->orderByDesc('generated_at')
                ->orderByDesc('id')
                ->first();

            if ($prediction !== null) {
                $model = [
                    'home' => (float) $prediction->probability_home,
                    'draw' => (float) $prediction->probability_draw,
                    'away' => (float) $prediction->probability_away,
                ];
                $asOf        = $prediction->generated_at;
                $generatedAt = $prediction->generated_at;
                $source      = 'official';
            }
        }

        if ($model === null) {
            return null;
        }

        $market = MarketConsensusService::asOf((int) $match->id, $asOf);
        if ($market === null) {
            return null;
        }

        return [
            'source'            => $source,
            'as_of'             => $asOf,
            'generated_at'      => $generatedAt,
            'bookmaker_count'   => $market['bookmaker_count'],
            'latest_fetched_at' => $market['latest_fetched_at'],
            'rows'              => ModelMarketDiagnostics::compare($model, $market),
        ];
    }

    /**
     * Step 1B.2 — the full pre-match analytics pipeline, unchanged from the
     * pre-Step-1B.2 behaviour (Step 1B.1 baseline): same queries, same 13
     * calculators, same public prediction call. Extracted verbatim into its
     * own method only so show() can skip it entirely for 'finished'/'other'
     * — no formula, calculator, or cutoff logic was touched.
     *
     * @return array<string, mixed>
     */
    private function buildPreMatchData(
        FootballMatch $match,
        PublicMatchPredictionService $publicPredictionService,
        bool $experimentalPrediction = false,
    ): array {
        $homePrevious = $this->previousMatches($match, $match->home_team_id);
        $awayPrevious = $this->previousMatches($match, $match->away_team_id);
        $h2hMatches   = $this->headToHead($match);

        // Team History (cross-competition, cross-season, CORE+TEAM_HISTORY, as-of
        // kickoff): the standard Recent window, same eligibility the prediction
        // pipeline (PreMatchFeatureAggregator, recentWindowMode=team_history) uses.
        // Competition-specific blocks (season trend, home/away split, E9/E10/E12,
        // league context, H2H) keep reading $homePrevious/$awayPrevious.
        $homeTeamHistory = $match->kickoff_at !== null
            ? TeamHistoryMatchEligibility::matchesBefore((int) $match->home_team_id, $match->kickoff_at)
            : collect();
        $awayTeamHistory = $match->kickoff_at !== null
            ? TeamHistoryMatchEligibility::matchesBefore((int) $match->away_team_id, $match->kickoff_at)
            : collect();

        // Descriptive scopes (Totale | Competizione) share ONE definition of "all matches available": every finished
        // match in the DB before the kickoff, any competition. "Totale" season = same season year across competitions.
        $homeAll = $this->allFinishedBefore($match, (int) $match->home_team_id);
        $awayAll = $this->allFinishedBefore($match, (int) $match->away_team_id);
        $seasonYear = (int) $match->season->year_start;
        $inSeasonYear = fn (Collection $c): Collection => $c->filter(fn ($m) => (int) $m->season?->year_start === $seasonYear)->values();
        $homeTotalSeason = $inSeasonYear($homeAll);
        $awayTotalSeason = $inSeasonYear($awayAll);

        $matchStatistics = PreferredMatchStatisticResolver::forMatchIds(
            collect([$match->id])
                ->merge($homePrevious->pluck('id'))
                ->merge($awayPrevious->pluck('id'))
                ->merge($homeTeamHistory->pluck('id'))
                ->merge($awayTeamHistory->pluck('id'))
                ->merge($homeTotalSeason->pluck('id'))
                ->merge($awayTotalSeason->pluck('id'))
                ->merge($homeAll->slice(-10)->pluck('id'))
                ->merge($awayAll->slice(-10)->pluck('id'))
        );

        $matchStatistic = $matchStatistics->get($match->id);

        // Descriptive season blocks (Confronto pre-match / Split / Trend). For UEFA club fixtures they use ONLY matches of
        // the same phase (qualification / league stage / knockout) of the same season; other blocks keep the full set.
        $isUefa    = UefaPhase::isUefaClubSlug($match->competition?->slug);
        $uefaPhase = $isUefa ? UefaPhase::fromRound($match->round) : null;
        $samePhase = fn (Collection $c): Collection => $uefaPhase === null
            ? $c
            : $c->filter(fn ($m) => UefaPhase::fromRound($m->round) === $uefaPhase)->values();
        $homeSeasonSet = $samePhase($homePrevious);
        $awaySeasonSet = $samePhase($awayPrevious);

        $homeHomeOnly = $homePrevious->where('home_team_id', $match->home_team_id)->values();
        $awayAwayOnly = $awayPrevious->where('away_team_id', $match->away_team_id)->values();

        // Extract window collections as variables so they can be reused by both
        // TeamAnalyticsCalculator (E8) and TeamOpponentQualityCalculator (E9).
        $homeLast5     = $this->lastN($homePrevious, 5);
        $homeLast10    = $this->lastN($homePrevious, 10);
        $awayLast5     = $this->lastN($awayPrevious, 5);
        $awayLast10    = $this->lastN($awayPrevious, 10);
        $homeLast5Home = $this->lastN($homeHomeOnly, 5);
        $awayLast5Away = $this->lastN($awayAwayOnly, 5);

        // Recent windows (Forma prima del match, Prestazione recente) — Team History.
        $homeRecent5     = $this->lastN($homeTeamHistory, 5);
        $homeRecent10    = $this->lastN($homeTeamHistory, 10);
        $homeRecent5Home = $this->lastN($homeTeamHistory->where('home_team_id', $match->home_team_id)->values(), 5);
        $awayRecent5     = $this->lastN($awayTeamHistory, 5);
        $awayRecent10    = $this->lastN($awayTeamHistory, 10);
        $awayRecent5Away = $this->lastN($awayTeamHistory->where('away_team_id', $match->away_team_id)->values(), 5);

        $homeSeasonAnalytics     = TeamAnalyticsCalculator::calculate($homeSeasonSet, $match->home_team_id, $matchStatistics);
        $homeLast5Analytics      = TeamAnalyticsCalculator::calculate($homeRecent5, $match->home_team_id, $matchStatistics);
        $homeLast10Analytics     = TeamAnalyticsCalculator::calculate($homeRecent10, $match->home_team_id, $matchStatistics);
        $homeHomeAnalytics       = TeamAnalyticsCalculator::calculate($homeSeasonSet->where('home_team_id', $match->home_team_id)->values(), $match->home_team_id, $matchStatistics);
        $homeRecentHomeAnalytics = TeamAnalyticsCalculator::calculate($homeRecent5Home, $match->home_team_id, $matchStatistics);

        $awaySeasonAnalytics     = TeamAnalyticsCalculator::calculate($awaySeasonSet, $match->away_team_id, $matchStatistics);
        $awayLast5Analytics      = TeamAnalyticsCalculator::calculate($awayRecent5, $match->away_team_id, $matchStatistics);
        $awayLast10Analytics     = TeamAnalyticsCalculator::calculate($awayRecent10, $match->away_team_id, $matchStatistics);
        $awayAwayAnalytics       = TeamAnalyticsCalculator::calculate($awaySeasonSet->where('away_team_id', $match->away_team_id)->values(), $match->away_team_id, $matchStatistics);
        $awayRecentAwayAnalytics = TeamAnalyticsCalculator::calculate($awayRecent5Away, $match->away_team_id, $matchStatistics);

        $headToHead = HeadToHeadCalculator::calculate($h2hMatches, $match->home_team_id, $match->away_team_id);

        // Descriptive scopes only: a card count left empty by the provider is 0 when the match events confirm it.
        $scopeStatistics = ConfirmedZeroCards::apply($matchStatistics);

        $homeScheduleLoad = TeamScheduleLoadCalculator::calculate(
            $this->scheduleHistory($match, $match->home_team_id),
            $match->kickoff_at ?? now(),
        );
        $awayScheduleLoad = TeamScheduleLoadCalculator::calculate(
            $this->scheduleHistory($match, $match->away_team_id),
            $match->kickoff_at ?? now(),
        );

        $homePlayerLoad = PlayerRecentLoadCalculator::calculateForMatch($match, $match->home_team_id);
        $awayPlayerLoad = PlayerRecentLoadCalculator::calculateForMatch($match, $match->away_team_id);

        $allPlayerIds = array_unique(array_merge(array_keys($homePlayerLoad), array_keys($awayPlayerLoad)));
        $playerNames  = $allPlayerIds
            ? Player::whereIn('id', $allPlayerIds)->get(['id', 'name'])->keyBy('id')
            : collect();

        $homeTopPlayers = $this->buildTopPlayers($homePlayerLoad, $playerNames, 8);
        $awayTopPlayers = $this->buildTopPlayers($awayPlayerLoad, $playerNames, 8);

        $homeAgeProfile = TeamAgeProfileCalculator::calculateForMatch($match, $match->home_team_id);
        $awayAgeProfile = TeamAgeProfileCalculator::calculateForMatch($match, $match->away_team_id);

        $homeStarterContinuity = TeamStarterContinuityCalculator::calculateForMatch($match, $match->home_team_id);
        $awayStarterContinuity = TeamStarterContinuityCalculator::calculateForMatch($match, $match->away_team_id);

        // Availability V1 (display only — never feeds the prediction). Fail-closed:
        // injuries_covered is false unless a PRE-MATCH-certified snapshot exists.
        $homeAvailability = TeamAvailabilityCalculator::calculateForMatch($match, (int) $match->home_team_id);
        $awayAvailability = TeamAvailabilityCalculator::calculateForMatch($match, (int) $match->away_team_id);
        $availabilityPlayerIds = collect($homeAvailability['absentees'])->merge($awayAvailability['absentees'])->pluck('player_id')->unique()->values();
        $availabilityPlayerNames = $availabilityPlayerIds->isEmpty()
            ? collect()
            : Player::whereIn('id', $availabilityPlayerIds)->pluck('name', 'id');
        $sideAbsences = $this->sideAbsences($match, $homeAvailability, $awayAvailability);
        $usualEleven  = [
            'home' => MatchDetailsBuilder::usualEleven((int) $match->home_team_id, $homeAll->reverse()->pluck('id')->values()),
            'away' => MatchDetailsBuilder::usualEleven((int) $match->away_team_id, $awayAll->reverse()->pluck('id')->values()),
        ];
        $seasonLeaders = [
            'home' => MatchDetailsBuilder::leaders((int) $match->home_team_id, $homeTotalSeason),
            'away' => MatchDetailsBuilder::leaders((int) $match->away_team_id, $awayTotalSeason),
        ];
        $leaderIds = collect($seasonLeaders)->filter()->flatMap(fn ($l) => array_merge(array_column($l['rated'], 'player_id'),
            collect($l['categories'])->flatMap(fn ($c) => array_column($c['top'], 'player_id'))->all()));
        $detailPlayers = $this->detailPlayers($match, $usualEleven, ['home' => $homePlayerLoad, 'away' => $awayPlayerLoad],
            ['home' => $homeAvailability, 'away' => $awayAvailability], $homeAll->slice(-60)->merge($awayAll->slice(-60))->pluck('id')->unique()->values(), $leaderIds);
        $keyPlayers   = $this->keyPlayers(['home' => $homePlayerLoad, 'away' => $awayPlayerLoad], $detailPlayers);

        $homeAbsenceImpact = TeamAbsenceImpactCalculator::calculateForMatch($match, $match->home_team_id);
        $awayAbsenceImpact = TeamAbsenceImpactCalculator::calculateForMatch($match, $match->away_team_id);

        // One replay gives the rating of every team: the two of this match and the whole competition (strength scale).
        $eloRatings = $match->kickoff_at !== null ? \App\Services\Analytics\TeamEloCalculator::calculateRatingsBefore($match->kickoff_at) : [];
        $strengthComparison = TeamStrengthComparisonCalculator::calculateForMatch($match, [
            'home_elo' => MatchDetailsBuilder::ratingOf($eloRatings, (int) $match->home_team_id),
            'away_elo' => MatchDetailsBuilder::ratingOf($eloRatings, (int) $match->away_team_id),
        ]);

        // Preserve the eloData shape expected by the E6 blade (no view changes needed there).
        $eloData = [
            'home_elo'       => $strengthComparison['home_elo'],
            'away_elo'       => $strengthComparison['away_elo'],
            'elo_difference' => $strengthComparison['elo_diff'],
        ];

        // E9 — Opponent Quality: Elo (pre-match) + Structural (per-match as-of).
        // E10 — Opponent-Adjusted Performance: uses the Elo context from E9.
        $rawTransfermarktId = DataSource::where('slug', 'transfermarkt')->value('id');
        $transfermarktDsId  = $rawTransfermarktId !== null ? (int) $rawTransfermarktId : null;

        // League team IDs for this season — used by E9 to compute per-match
        // league_mean_elo (required by E10).  Loaded once, shared by both teams.
        $leagueTeamIds = $match->season->teams()->pluck('teams.id');

        // One Elo replay for both teams (instead of one per team); each team then receives
        // exactly the slice its own replay would have produced.
        $sharedElo = TeamOpponentQualityCalculator::sharedEloContext(
            $homeLast10, $homeLast5Home, $awayLast10, $awayLast5Away, $leagueTeamIds
        );

        $homeOpponentQuality = TeamOpponentQualityCalculator::calculate(
            (int) $match->home_team_id,
            $homeLast5,
            $homeLast10,
            $homeLast5Home,
            $transfermarktDsId,
            $match->season,
            $leagueTeamIds,
            TeamOpponentQualityCalculator::eloContextForTeam($sharedElo, $homeLast10, $homeLast5Home)
        );
        $awayOpponentQuality = TeamOpponentQualityCalculator::calculate(
            (int) $match->away_team_id,
            $awayLast5,
            $awayLast10,
            $awayLast5Away,
            $transfermarktDsId,
            $match->season,
            $leagueTeamIds,
            TeamOpponentQualityCalculator::eloContextForTeam($sharedElo, $awayLast10, $awayLast5Away)
        );

        // Statistiche Dettagliate: plain readings of the numbers above (display only).
        $strengthScale = MatchDetailsBuilder::strength($eloRatings, $leagueTeamIds, (int) $match->home_team_id, (int) $match->away_team_id);
        $rowsOf = fn (Collection $all, Collection $set, int $teamId): array => $this->matchRows($all->whereIn('id', $set->pluck('id')->all())->values(), $teamId);
        $matchDetails = [
            'workload'  => ['home' => MatchDetailsBuilder::workload($homeScheduleLoad), 'away' => MatchDetailsBuilder::workload($awayScheduleLoad)],
            'eleven'    => $usualEleven,
            'eleven_rows' => [
                'home' => array_reverse($this->matchRows($homeAll->whereIn('id', array_keys($usualEleven['home']['changes']))->values(), (int) $match->home_team_id)),
                'away' => array_reverse($this->matchRows($awayAll->whereIn('id', array_keys($usualEleven['away']['changes']))->values(), (int) $match->away_team_id)),
            ],
            'players'   => $detailPlayers,
            'leaders'   => $seasonLeaders,
            'timing'    => [
                'home' => MatchDetailsBuilder::goalTiming((int) $match->home_team_id, $homeTotalSeason),
                'away' => MatchDetailsBuilder::goalTiming((int) $match->away_team_id, $awayTotalSeason),
            ],
            'strength'  => $strengthScale,
            'opponents' => [
                'home' => MatchDetailsBuilder::opponents($rowsOf($homeAll, $homeLast5, (int) $match->home_team_id), $sharedElo, $strengthScale),
                'away' => MatchDetailsBuilder::opponents($rowsOf($awayAll, $awayLast5, (int) $match->away_team_id), $sharedElo, $strengthScale),
            ],
            'style'     => MatchDetailsBuilder::style((int) $match->home_team_id, $homeTotalSeason, (int) $match->away_team_id, $awayTotalSeason, $matchStatistics),
        ];

        // E11 — League Context: all finished competition matches before target kickoff.
        $allCompetitionPrevious   = $this->allCompetitionPreviousMatches($match);
        $allCompetitionStatistics = PreferredMatchStatisticResolver::forMatchIds(
            $allCompetitionPrevious->pluck('id')
        );
        // Grafici (display only): goals against expected goals, map of the competition, shot zones, ratings of the usual eleven.
        $matchCharts = ['map' => MatchChartsBuilder::leagueMap($allCompetitionPrevious, $allCompetitionStatistics, (int) $match->home_team_id, (int) $match->away_team_id)];
        foreach (['home' => [(int) $match->home_team_id, $homeTotalSeason], 'away' => [(int) $match->away_team_id, $awayTotalSeason]] as $side => [$sideId, $sideMatches]) {
            $matchCharts['finishing'][$side] = MatchChartsBuilder::finishing($sideId, $sideMatches, $matchStatistics);
            $matchCharts['zones'][$side] = MatchChartsBuilder::shotZones($sideId, $sideMatches, $matchStatistics);
            $matchCharts['ratings'][$side] = MatchChartsBuilder::ratings($sideId, $sideMatches, collect($usualEleven[$side]['lines'])->flatten(1)->pluck('player_id')->all());
        }
        $matchCharts['map_teams'] = $matchCharts['map'] === null ? [] : $this->mapTeams(array_keys($matchCharts['map']['teams']));
        $leagueContext = CompetitionStatisticsCalculator::calculateLeagueContext(
            $allCompetitionPrevious,
            $allCompetitionStatistics
        );

        // E10 — extract Elo context produced by E9 and compute adjusted performance.
        $homeEloContext = $homeOpponentQuality['_elo_context'] ?? [];
        $awayEloContext = $awayOpponentQuality['_elo_context'] ?? [];

        $homeAdjustedPerformance = TeamOpponentAdjustedPerformanceCalculator::calculate(
            (int) $match->home_team_id,
            $homeLast5,
            $homeLast10,
            $homeLast5Home,
            $homeEloContext,
            $matchStatistics
        );
        $awayAdjustedPerformance = TeamOpponentAdjustedPerformanceCalculator::calculate(
            (int) $match->away_team_id,
            $awayLast5,
            $awayLast10,
            $awayLast5Away,
            $awayEloContext,
            $matchStatistics
        );

        // E12 — Recent Performance with Time Decay.
        // Reuses $homePrevious / $awayPrevious (no new queries) and the Elo context
        // already produced by E9.  Window selection (max 10, ≤ 90 days) is applied
        // inside the calculator — no pre-slicing needed here.
        $homeTimeDecay = TeamTimeDecayedPerformanceCalculator::calculate(
            (int) $match->home_team_id,
            $homePrevious,
            $match->kickoff_at ?? now(),
            $homeEloContext,
            $matchStatistics
        );
        $awayTimeDecay = TeamTimeDecayedPerformanceCalculator::calculate(
            (int) $match->away_team_id,
            $awayPrevious,
            $match->kickoff_at ?? now(),
            $awayEloContext,
            $matchStatistics
        );

        // P17B — public pre-match 1X2 (Candidate V2, FULL59 technical fallback).
        // Step C-DEBUG-EXPERIMENTAL: $experimentalPrediction (= ?debug_predict=1)
        // switches ONLY this call's internals (Team History Recent + Elo Extended +
        // the 3 experimental artifacts) — never the normal/default request path.
        $publicPrediction = $publicPredictionService->predict($match, $experimentalPrediction);

        return [
            'matchStatistic'      => $matchStatistic,
            'homeSeasonAnalytics' => $homeSeasonAnalytics,
            'homeLast5Analytics'  => $homeLast5Analytics,
            'homeLast10Analytics' => $homeLast10Analytics,
            'homeHomeAnalytics'   => $homeHomeAnalytics,
            'awaySeasonAnalytics' => $awaySeasonAnalytics,
            'awayLast5Analytics'  => $awayLast5Analytics,
            'awayLast10Analytics' => $awayLast10Analytics,
            'awayAwayAnalytics'   => $awayAwayAnalytics,
            'headToHead'          => $headToHead,
            'h2hMatches'          => $h2hMatches,
            'homeScheduleLoad'    => $homeScheduleLoad,
            'awayScheduleLoad'    => $awayScheduleLoad,
            'homeTopPlayers'      => $homeTopPlayers,
            'awayTopPlayers'      => $awayTopPlayers,
            'keyPlayers'          => $keyPlayers,
            'matchDetails'        => $matchDetails,
            'matchCharts'         => $matchCharts,
            'homeAgeProfile'           => $homeAgeProfile,
            'awayAgeProfile'           => $awayAgeProfile,
            'homeStarterContinuity'    => $homeStarterContinuity,
            'awayStarterContinuity'    => $awayStarterContinuity,
            'homeAvailability'         => $homeAvailability,
            'awayAvailability'         => $awayAvailability,
            'availabilityPlayerNames'  => $availabilityPlayerNames,
            'sideAbsences'             => $sideAbsences,
            'homeAbsenceImpact'        => $homeAbsenceImpact,
            'awayAbsenceImpact'        => $awayAbsenceImpact,
            'homeRecentHomeAnalytics'  => $homeRecentHomeAnalytics,
            'awayRecentAwayAnalytics'  => $awayRecentAwayAnalytics,
            'eloData'                  => $eloData,
            'strengthComparison'       => $strengthComparison,
            'homeOpponentQuality'         => $homeOpponentQuality,
            'awayOpponentQuality'         => $awayOpponentQuality,
            'homeAdjustedPerformance'     => $homeAdjustedPerformance,
            'awayAdjustedPerformance'     => $awayAdjustedPerformance,
            'leagueContext'               => $leagueContext,
            'homeTimeDecay'               => $homeTimeDecay,
            'awayTimeDecay'               => $awayTimeDecay,
            'publicPrediction'            => $publicPrediction,
            // Descriptive statistics, two scopes (Totale | Competizione): same definition for every block, descriptive only.
            'scopes'                      => [
                'total'       => $this->scopeData('total', 'Totale', $match, $scopeStatistics,
                    $homeTotalSeason, $awayTotalSeason, $homeAll, $awayAll, $homeAll, $awayAll),
                'competition' => $this->scopeData('competition', 'Competizione', $match, $scopeStatistics,
                    $homeSeasonSet, $awaySeasonSet, $homeSeasonSet, $awaySeasonSet, $homeAll, $awayAll),
            ],
            // UEFA fixtures only: phase of this match (descriptive, not a model input).
            'uefaPhaseLabel'              => $uefaPhase !== null ? UefaPhase::label($uefaPhase) : null,
        ];
    }

    /**
     * Every finished match of the team (any competition in the DB) strictly before the kickoff, oldest first, with the
     * relations needed by the descriptive blocks. The single query behind both scopes.
     */
    private function allFinishedBefore(FootballMatch $match, int $teamId): Collection
    {
        if ($match->kickoff_at === null) {
            return collect();
        }

        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name', 'competition:id,name,slug', 'season:id,name,year_start'])
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where(fn ($q) => $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
            ->orderBy('kickoff_at')
            // Display only (Confronto Squadre crests): API-Football team ids in the same query, as correlated subselects.
            ->select('matches.*')
            ->selectSub($this->crestSub('matches.home_team_id'), 'home_ext')
            ->selectSub($this->crestSub('matches.away_team_id'), 'away_ext')
            ->get();
    }

    /** Correlated subselect: API-Football external id of the team in $column (crest URL), or NULL. */
    private function crestSub(string $column): \Illuminate\Database\Query\Builder
    {
        return \DB::table('team_external_ids as te')->join('data_sources as ds', 'ds.id', '=', 'te.data_source_id')
            ->where('ds.slug', 'api-football')->whereColumn('te.team_id', $column)->limit(1)->select('te.external_id');
    }

    /**
     * One descriptive scope (Totale | Competizione): season set (Confronto/Split/Trend), form windows (last 5/10),
     * popover texts, sample info and national-league coverage — all computed from the same two sets per team.
     *
     * @return array<string,mixed>
     */
    private function scopeData(
        string $key, string $label, FootballMatch $match, Collection $stats,
        Collection $homeSeason, Collection $awaySeason, Collection $homeForm, Collection $awayForm,
        Collection $homeAll, Collection $awayAll,
    ): array {
        $homeId = (int) $match->home_team_id;
        $awayId = (int) $match->away_team_id;
        $homeRows = $this->matchRows($this->lastN($homeForm, 10), $homeId, $match->competition);
        $awayRows = $this->matchRows($this->lastN($awayForm, 10), $awayId, $match->competition);
        // National leagues present in the DB: the 5 core leagues + imported results-only leagues (config).
        $coreSlugs = array_values(array_merge(
            (array) config('api-football.core_leagues', []),
            (array) config('api-football.results_only_competitions', []),
        ));
        $covered = fn (Collection $all): bool => $all->contains(fn ($m) => in_array($m->competition?->slug, $coreSlugs, true));

        return [
            'key'   => $key,
            'label' => $label,
            // Points only mean something inside one league table: a national league or a UEFA league stage, never mixed competitions or cups.
            'show_points' => $key === 'competition' && (in_array($match->competition?->slug, $coreSlugs, true)
                || (UefaPhase::isUefaClubSlug($match->competition?->slug) && UefaPhase::fromRound($match->round) === 'league_stage')),
            'season' => [
                'home' => TeamAnalyticsCalculator::calculate($homeSeason, $homeId, $stats),
                'away' => TeamAnalyticsCalculator::calculate($awaySeason, $awayId, $stats),
            ],
            'split' => [
                'home' => TeamAnalyticsCalculator::calculate($homeSeason->where('home_team_id', $homeId)->values(), $homeId, $stats),
                'away' => TeamAnalyticsCalculator::calculate($awaySeason->where('away_team_id', $awayId)->values(), $awayId, $stats),
            ],
            'form' => [
                'home' => ['last5'  => TeamAnalyticsCalculator::calculate($this->lastN($homeForm, 5), $homeId, $stats),
                           'last10' => TeamAnalyticsCalculator::calculate($this->lastN($homeForm, 10), $homeId, $stats)],
                'away' => ['last5'  => TeamAnalyticsCalculator::calculate($this->lastN($awayForm, 5), $awayId, $stats),
                           'last10' => TeamAnalyticsCalculator::calculate($this->lastN($awayForm, 10), $awayId, $stats)],
            ],
            // Structured rows behind the W/D/L popovers (oldest first) and the "Ultimi 5 incontri" list of this scope.
            'tooltips' => [
                'home' => ['last5' => array_slice($homeRows, -5), 'last10' => $homeRows],
                'away' => ['last5' => array_slice($awayRows, -5), 'last10' => $awayRows],
            ],
            'recent' => ['home' => array_slice($homeRows, -5), 'away' => array_slice($awayRows, -5)],
            'sample' => [
                'season' => ['home' => $this->sampleInfo($homeSeason), 'away' => $this->sampleInfo($awaySeason)],
                'form10' => ['home' => $this->sampleInfo($this->lastN($homeForm, 10)), 'away' => $this->sampleInfo($this->lastN($awayForm, 10))],
            ],
            // National league present in the DB (a core-league match exists for the team)? Drives the coverage note.
            'covered' => ['home' => $covered($homeAll), 'away' => $covered($awayAll)],
        ];
    }

    /**
     * Structured rows for a window of matches (oldest first), from the point of view of $teamId: used by the W/D/L
     * popovers and by the "Ultimi 5 incontri" lists. Phase is set only for UEFA club competitions.
     *
     * @return list<array<string,mixed>>
     */
    private function matchRows(Collection $window, int $teamId, ?\App\Models\Competition $fallbackCompetition = null): array
    {
        return $window->map(function ($m) use ($teamId, $fallbackCompetition) {
            $home = (int) $m->home_team_id === $teamId;
            $for = (int) ($home ? $m->home_score_ft : $m->away_score_ft);
            $against = (int) ($home ? $m->away_score_ft : $m->home_score_ft);
            $competition = $m->competition ?? $fallbackCompetition;
            $phase = UefaPhase::isUefaClubSlug($competition?->slug) ? UefaPhase::fromRound($m->round) : null;

            return [
                'match_id'    => (int) $m->id,
                'date'        => $m->kickoff_at,
                'competition' => $competition?->name,
                'phase'       => $phase,
                'phase_label' => $phase !== null ? UefaPhase::label($phase) : null,
                'home'        => $m->homeTeam?->name ?? '?',
                'away'        => $m->awayTeam?->name ?? '?',
                'home_ext'    => $m->home_ext ?? null,
                'away_ext'    => $m->away_ext ?? null,
                'home_score'  => (int) $m->home_score_ft,
                'away_score'  => (int) $m->away_score_ft,
                'opponent'    => ($home ? $m->awayTeam : $m->homeTeam)?->name ?? '?',
                'venue'       => $home ? 'C' : 'T',
                'score'       => $for . '-' . $against,
                'result'      => $for > $against ? 'W' : ($for === $against ? 'D' : 'L'),
            ];
        })->values()->all();
    }
    /** Size and date range of a match sample (shown next to the statistics built from it). */
    private function sampleInfo(Collection $matches): array
    {
        return [
            'n'     => $matches->count(),
            'first' => $matches->min('kickoff_at'),
            'last'  => $matches->max('kickoff_at'),
        ];
    }

    /**
     * All finished competition+season matches strictly before target kickoff,
     * regardless of which teams played — used for E11 league-level statistics.
     * Only the columns needed by CompetitionStatisticsCalculator::calculateLeagueContext()
     * are selected to keep the result set slim.
     */
    private function allCompetitionPreviousMatches(FootballMatch $match): Collection
    {
        if ($match->kickoff_at === null) {
            return collect();
        }

        return FootballMatch::where('competition_id', $match->competition_id)
            ->where('season_id', $match->season_id)
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->get(['id', 'competition_id', 'season_id', 'kickoff_at', 'status',
                   'home_team_id', 'away_team_id', 'home_score_ft', 'away_score_ft']);
    }

    /**
     * Every finished match of the same competition/season for $teamId strictly
     * before this match's kickoff — the as-of-kickoff cutoff that keeps every
     * pre-match analytics block free of data leakage. Never includes the
     * match itself (kickoff_at is never "<" its own value) or any later match.
     * Applies identically whether $match itself is finished or still scheduled.
     */
    private function previousMatches(FootballMatch $match, int $teamId): Collection
    {
        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])
            ->where('competition_id', $match->competition_id)
            ->where('season_id', $match->season_id)
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where(function ($query) use ($teamId) {
                $query->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->orderBy('kickoff_at')
            ->get();
    }

    /**
     * Last N matches chronologically. $matches is already ordered ascending
     * by kickoff_at (see previousMatches()), so this is just a tail slice.
     */
    private function lastN(Collection $matches, int $n): Collection
    {
        return $matches->slice(-$n)->values();
    }

    /**
     * Sort enriched player-load rows by minutes_last_30_days DESC (null last),
     * then by player_id ASC as a stable tiebreaker. Returns the top $limit rows.
     */
    private function buildTopPlayers(array $load, Collection $playerNames, int $limit): array
    {
        $enriched = [];
        foreach ($load as $playerId => $metrics) {
            $enriched[] = array_merge(
                ['player_id' => $playerId, 'name' => $playerNames->get($playerId)?->name ?? "Player #{$playerId}"],
                $metrics,
            );
        }

        usort($enriched, function (array $a, array $b): int {
            $diff = ($b['minutes_last_30_days'] ?? -1) <=> ($a['minutes_last_30_days'] ?? -1);
            return $diff !== 0 ? $diff : $a['player_id'] <=> $b['player_id'];
        });

        return array_slice($enriched, 0, $limit);
    }

    /**
     * All definitive matches (finished/awarded/walkover) for $teamId across ALL
     * competitions, strictly before this match's kickoff. Used only for the
     * schedule load calculator — no competition/season filter, no score filter.
     */
    private function scheduleHistory(FootballMatch $match, int $teamId): Collection
    {
        if ($match->kickoff_at === null) {
            return collect();
        }

        return FootballMatch::whereIn('status', ['finished', 'awarded', 'walkover'])
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where(function ($q) use ($teamId) {
                $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->get(['id', 'kickoff_at']);
    }

    /**
     * Previous meetings between the two teams, either side, within the same
     * competition (never crossing competitions), strictly before this match's
     * kickoff — may span earlier seasons of that competition. Bounded by
     * ORDER BY kickoff_at DESC + LIMIT, so this is one dedicated, capped
     * query rather than a scan of the full match history.
     */
    private function headToHead(FootballMatch $match): Collection
    {
        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name', 'season:id,name'])
            ->where('competition_id', $match->competition_id)
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where(function ($query) use ($match) {
                $query->where(function ($q) use ($match) {
                    $q->where('home_team_id', $match->home_team_id)->where('away_team_id', $match->away_team_id);
                })->orWhere(function ($q) use ($match) {
                    $q->where('home_team_id', $match->away_team_id)->where('away_team_id', $match->home_team_id);
                });
            })
            ->orderByDesc('kickoff_at')
            ->limit(self::H2H_LIMIT)
            ->get();
    }
}
