<?php

namespace App\Services\Analytics;

use App\Models\Competition;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Services\Matches\PreferredMatchStatisticResolver;
use App\Services\DataSources\ApiFootball\MatchDataScope;
use App\Services\Prediction\TeamHistoryMatchEligibility;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Aggregates all pre-match features for a single target match into one
 * deterministic, leakage-free snapshot.
 *
 * Orchestrates the existing Analytics calculator stack — never re-implements
 * formulas.  All data slicing enforces strictly kickoff_at < target; each
 * downstream calculator also applies its own independent guard.
 *
 * ── Output sections ───────────────────────────────────────────────────────────
 *   identity      — match / teams / season / competition identifiers
 *   core          — CORE V1 features; null = data not available for this match
 *                   (e.g. absence/continuity null for pre-2025/26 matches)
 *   experimental  — null-sentinel features; GBM decides relevance at training time
 *   metadata      — generated_at, cutoff, known gaps, per-block leakage audit
 *
 * ── xG gap ────────────────────────────────────────────────────────────────────
 *   No rolling xG calculator exists in App\Services\Analytics.  The
 *   experimental.xg block is always null.  A future TeamRollingXgCalculator
 *   would populate it without changing this interface.
 *
 * ── Anti-leakage guarantee ────────────────────────────────────────────────────
 *   All data-loading queries use WHERE kickoff_at < $match->kickoff_at.
 *   Calculators that accept a Collection use caller-pre-filtered input;
 *   calculators that take FootballMatch directly enforce their own inner guard.
 *
 * ── Query budget (approximate per call) ──────────────────────────────────────
 *   2  × previousMatches (home + away)                        →  2 queries
 *   2  × scheduleHistory (home + away)                        →  2 queries
 *   1  × matchStatistics (merged match-ID set)                →  1 query
 *   1  × leagueContextMatches                                 →  1 query
 *   1  × leagueContextStatistics                              →  1 query
 *   1  × h2hMatches                                           →  1 query
 *   1  × DataSource slug lookup (transfermarkt)               →  1 query
 *   1  × season->teams() for league_mean_elo  [skipped when precomputedEloContext given]
 *   1  × shared Elo replay (OPT-1B/1C)       [skipped when precomputedEloContext given]
 *   ~1 × TeamStrengthComparisonCalculator (structural only)  →  1 query
 *   ~2 × TeamOpponentQualityCalculator × 2 (structural only) →  2 queries
 *   ~2 × TeamAbsenceImpactCalculator × 2 teams               →  4 queries
 *   ~1 × TeamStarterContinuityCalculator × 2 teams           →  2 queries
 *   ~1 × TeamAgeProfileCalculator × 2 teams                  →  2 queries
 *   Total: ~24 queries.
 *
 * Top 3 optimisation targets (V2):
 *   1. [DONE — OPT-1B] Share the Elo replay across E6 (TeamStrengthComparisonCalculator)
 *      and E9 (TeamOpponentQualityCalculator): 3 replays → 1 shared context.
 *   2. Merge absence / continuity / age internal queries per team into a single
 *      shared lineup + player_absences load.
 *   3. [DONE — OPT-1B] Pass the already-computed eloContext from E9 back into E6
 *      via the shared pre-computed context in the aggregator.
 */
class PreMatchFeatureAggregator
{
    private const H2H_LIMIT = 10;

    public const RECENT_WINDOW_LEGACY       = 'legacy';
    public const RECENT_WINDOW_TEAM_HISTORY = 'team_history';
    /**
     * EXPERIMENTAL, opt-in only (never the default, never used by official predictions): the last 10 definitive matches of
     * the team in ANY competition in the DB (ELO_ONLY and results-only included), strictly before the kickoff. Same E8/TAC
     * computation as the other modes; only the match window differs.
     */
    public const RECENT_WINDOW_ALL          = 'recent_all';

    public const ELO_MODE_LEGACY   = 'legacy';
    public const ELO_MODE_NETWORK  = 'network';
    public const ELO_MODE_EXTENDED = 'extended';

    /** UEFA club competitions eligible for "network" Elo scope — national cups never included. */
    private const ELO_NETWORK_UEFA_SLUGS = [
        'uefa-champions-league',
        'uefa-europa-league',
        'uefa-conference-league',
    ];

    /**
     * Compute the full pre-match feature snapshot for $match.
     *
     * @param  FootballMatch  $match
     * @param  array|null     $precomputedEloContext  Bulk Elo context from HistoricalPredictionDatasetBuilder
     *                                               (OPT-1C). Shape: [match_id => {home_elo, away_elo, league_mean_elo}].
     *                                               When provided, skips internal Elo replay and leagueTeamIds query.
     *                                               null = single-match OPT-1B path (default).
     * @param  string  $recentWindowMode  Controls the input window
     *                                    for core_recent_* (E8/TAC) exclusively:
     *                                      - 'team_history' (default, standard semantics): last 10
     *                                        chronologically eligible matches per
     *                                        TeamHistoryMatchEligibility (CORE+TEAM_HISTORY,
     *                                        cross-competition, cross-season).
     *                                      - 'legacy': EXPLICIT opt-in only (benchmark / historical
     *                                        backtest) — same competition+season, last 10, as pre-C1.
     *                                    Elo (E6), opponent quality (E9), opponent-adjusted (E10),
     *                                    time-decay (E12) and H2H are NEVER affected by this parameter
     *                                    — they keep using the legacy windows regardless (see Step C1 §3/§5).
     * @param  string  $eloMode  Step C-ELO — OPT-IN only. Controls the historical replay
     *                           scope for E6 Elo (core_elo_home/away_pre_match_elo and the
     *                           derived elo_gap_signed_square) EXCLUSIVELY:
     *                             - 'legacy' (default): IDENTICAL to current behaviour —
     *                               unscoped replay across every competition in the DB.
     *                               Champion/Candidate47 inference is unaffected unless
     *                               this is changed explicitly.
     *                             - 'network': replay restricted to the 5 core leagues +
     *                               UEFA Champions/Europa/Conference League only — national
     *                               cups excluded.
     *                             - 'extended': replay restricted to the 5 core leagues +
     *                               ALL of config('api-football.additional_competitions')
     *                               (3 UEFA cups + 6 national cups) — i.e. every competition
     *                               currently configured/imported, explicit and independent
     *                               of whatever competitions get added to the DB in future.
     *                           Only meaningful on the single-match path (no precomputed Elo
     *                           context) — when a bulk context is supplied, the mode must
     *                           already have been applied by the caller when building it.
     * @throws InvalidArgumentException when kickoff_at is null, or $recentWindowMode/$eloMode is unknown.
     * @return array{identity: array, core: array, experimental: array, metadata: array}
     */
    public static function aggregate(
        FootballMatch $match,
        ?array $precomputedEloContext = null,
        string $recentWindowMode = self::RECENT_WINDOW_TEAM_HISTORY,
        string $eloMode = self::ELO_MODE_LEGACY,
    ): array {
        if ($match->kickoff_at === null) {
            throw new InvalidArgumentException(
                "Cannot aggregate features for match #{$match->id}: kickoff_at is null."
            );
        }

        if (!in_array($recentWindowMode, [self::RECENT_WINDOW_LEGACY, self::RECENT_WINDOW_TEAM_HISTORY, self::RECENT_WINDOW_ALL], true)) {
            throw new InvalidArgumentException(
                "Unknown recentWindowMode '{$recentWindowMode}'. Valid: legacy, team_history, recent_all."
            );
        }

        if (!in_array($eloMode, [self::ELO_MODE_LEGACY, self::ELO_MODE_NETWORK, self::ELO_MODE_EXTENDED], true)) {
            throw new InvalidArgumentException(
                "Unknown eloMode '{$eloMode}'. Valid: legacy, network, extended."
            );
        }

        $match->loadMissing(['season', 'competition']);
        $generatedAt = now();
        $kickoff     = $match->kickoff_at;

        // ── 1. Data loading ───────────────────────────────────────────────────

        // Previous matches within the same competition+season, sorted ASC by kickoff.
        // Shared input for TAC (E8), opponent quality (E9), adjusted perf (E10), E12.
        $homePrev = self::loadPreviousMatches($match, (int) $match->home_team_id);
        $awayPrev = self::loadPreviousMatches($match, (int) $match->away_team_id);

        // Window slices used by TAC, E9, E10.
        $homeLast10    = $homePrev->slice(-10)->values();
        $homeLast5     = $homePrev->slice(-5)->values();
        $awayLast10    = $awayPrev->slice(-10)->values();
        $awayLast5     = $awayPrev->slice(-5)->values();
        $homeLast5Home = $homePrev->where('home_team_id', $match->home_team_id)->slice(-5)->values();
        $awayLast5Away = $awayPrev->where('away_team_id', $match->away_team_id)->slice(-5)->values();

        // Step C1 — OPT-IN recent window for E8/TAC ONLY. Elo (E6), E9, E10, E12
        // and H2H keep using $homeLast10/$awayLast10 (legacy) unconditionally,
        // regardless of $recentWindowMode — see docblock above.
        if ($recentWindowMode === self::RECENT_WINDOW_TEAM_HISTORY || $recentWindowMode === self::RECENT_WINDOW_ALL) {
            $homeRecentWindow = self::recentWindowFor($match, (int) $match->home_team_id, $recentWindowMode);
            $awayRecentWindow = self::recentWindowFor($match, (int) $match->away_team_id, $recentWindowMode);
        } else {
            $homeRecentWindow = $homeLast10;
            $awayRecentWindow = $awayLast10;
        }

        // Match statistics covering both teams' histories + the target match itself
        // + the team_history recent window (when it pulls in matches outside the
        // legacy competition+season scope — e.g. UEFA/coppa matches).
        $statMatchIds = collect([$match->id])
            ->merge($homePrev->pluck('id'))
            ->merge($awayPrev->pluck('id'))
            ->merge($homeRecentWindow->pluck('id'))
            ->merge($awayRecentWindow->pluck('id'))
            ->unique();
        $matchStats = PreferredMatchStatisticResolver::forMatchIds($statMatchIds);

        // Schedule history: cross-competition, cross-season (E4).
        $homeSchedHistory = self::loadScheduleHistory($match, (int) $match->home_team_id);
        $awaySchedHistory = self::loadScheduleHistory($match, (int) $match->away_team_id);

        // League context: all finished competition+season matches before cutoff (E11).
        $leagueMatches = self::loadLeagueContextMatches($match);
        $leagueStats   = PreferredMatchStatisticResolver::forMatchIds($leagueMatches->pluck('id'));

        // H2H: same competition, any season, both orderings — capped at H2H_LIMIT.
        $h2hMatches = self::loadH2HMatches($match);

        // Data source for structural / market-value lookups.
        $tmDsId = self::resolveTransfermarktDsId();

        // OPT-1B/1C: Elo context shared across E6, E9-home, and E9-away.
        // Bulk path (OPT-1C): caller pre-computed the context for the full batch —
        //   skip leagueTeamIds query and internal Elo replay.
        //   E9 still returns _elo_context for E10/E12 because param 8 != null.
        // Single-match path (OPT-1B): compute context from this match's windows in 1 replay.
        if ($precomputedEloContext !== null) {
            $leagueTeamIds    = null;
            $sharedEloContext = $precomputedEloContext;
        } else {
            $leagueTeamIds    = $match->season->teams()->pluck('teams.id');
            $allRelevantMatches = $homeLast10
                ->merge($homeLast5Home)
                ->merge($awayLast10)
                ->merge($awayLast5Away)
                ->push($match)
                ->unique('id');
            $sharedEloContext = TeamEloCalculator::calculateRatingsBeforeMatchesWithLeagueMean(
                $allRelevantMatches,
                $leagueTeamIds,
                self::resolveAllowedEloCompetitionIds($eloMode)
            );
        }

        // ── 2. Calculator calls ───────────────────────────────────────────────

        // E6 + E7: Pre-match Elo and structural rating via the combined calculator.
        $strength = TeamStrengthComparisonCalculator::calculateForMatch(
            $match,
            $sharedEloContext[$match->id] ?? null
        );

        // E8: Recent performance — TAC over the last-10 window (legacy or
        // team_history per $recentWindowMode — see docblock above).
        $homeTacL10 = TeamAnalyticsCalculator::calculate(
            $homeRecentWindow, (int) $match->home_team_id, $matchStats
        );
        $awayTacL10 = TeamAnalyticsCalculator::calculate(
            $awayRecentWindow, (int) $match->away_team_id, $matchStats
        );

        // E4: Schedule load — all definitive matches across competitions.
        $homeSchedule = TeamScheduleLoadCalculator::calculate($homeSchedHistory, $kickoff);
        $awaySchedule = TeamScheduleLoadCalculator::calculate($awaySchedHistory, $kickoff);

        // E5: Absence, starter continuity, age profile — each calculator queries
        //     internally with its own double guard (query-level + timestamp check).
        $homeAbsence    = TeamAbsenceImpactCalculator::calculateForMatch($match, (int) $match->home_team_id, true);
        $awayAbsence    = TeamAbsenceImpactCalculator::calculateForMatch($match, (int) $match->away_team_id, true);
        $homeContinuity = TeamStarterContinuityCalculator::forModelFeatures(TeamStarterContinuityCalculator::calculateForMatch($match, (int) $match->home_team_id, true));
        $awayContinuity = TeamStarterContinuityCalculator::forModelFeatures(TeamStarterContinuityCalculator::calculateForMatch($match, (int) $match->away_team_id, true));
        $homeAge        = TeamAgeProfileCalculator::calculateForMatch($match, (int) $match->home_team_id, true);
        $awayAge        = TeamAgeProfileCalculator::calculateForMatch($match, (int) $match->away_team_id, true);

        // E11: League context (home_win_rate, draw_rate, avg_goals, etc.).
        $leagueContext = CompetitionStatisticsCalculator::calculateLeagueContext($leagueMatches, $leagueStats);

        // E9: Opponent quality — passes sharedEloContext to skip internal replays.
        $homeOppQuality = TeamOpponentQualityCalculator::calculate(
            (int) $match->home_team_id,
            $homeLast5,
            $homeLast10,
            $homeLast5Home,
            $tmDsId,
            $match->season,
            $leagueTeamIds,
            $sharedEloContext
        );
        $awayOppQuality = TeamOpponentQualityCalculator::calculate(
            (int) $match->away_team_id,
            $awayLast5,
            $awayLast10,
            $awayLast5Away,
            $tmDsId,
            $match->season,
            $leagueTeamIds,
            $sharedEloContext
        );

        // E10: Adjusted performance — consumes the eloContext produced by E9.
        $homeEloCtx = $homeOppQuality['_elo_context'] ?? [];
        $awayEloCtx = $awayOppQuality['_elo_context'] ?? [];

        $homeAdjPerf = TeamOpponentAdjustedPerformanceCalculator::calculate(
            (int) $match->home_team_id,
            $homeLast5,
            $homeLast10,
            $homeLast5Home,
            $homeEloCtx,
            $matchStats
        );
        $awayAdjPerf = TeamOpponentAdjustedPerformanceCalculator::calculate(
            (int) $match->away_team_id,
            $awayLast5,
            $awayLast10,
            $awayLast5Away,
            $awayEloCtx,
            $matchStats
        );

        // H2H (experimental — weak signal in linear models per audit v2).
        $headToHead = HeadToHeadCalculator::calculate(
            $h2hMatches,
            (int) $match->home_team_id,
            (int) $match->away_team_id
        );

        // E12: Time-decayed performance — reuses homePrev/awayPrev and eloContext.
        $homeTimeDecay = TeamTimeDecayedPerformanceCalculator::calculate(
            (int) $match->home_team_id,
            $homePrev,
            $kickoff,
            $homeEloCtx,
            $matchStats
        );
        $awayTimeDecay = TeamTimeDecayedPerformanceCalculator::calculate(
            (int) $match->away_team_id,
            $awayPrev,
            $kickoff,
            $awayEloCtx,
            $matchStats
        );

        // ── 3. Assembly ───────────────────────────────────────────────────────

        return [
            'identity' => [
                'match_id'       => $match->id,
                'season_id'      => $match->season_id,
                'competition_id' => $match->competition_id,
                'home_team_id'   => (int) $match->home_team_id,
                'away_team_id'   => (int) $match->away_team_id,
                'kickoff_at'     => $kickoff->toIso8601String(),
            ],
            'core' => [
                'elo' => [
                    'home_pre_match_elo' => $strength['home_elo'],
                    'away_pre_match_elo' => $strength['away_elo'],
                    'elo_diff'           => $strength['elo_diff'],
                ],
                'recent' => [
                    'home' => self::recentBlock($homeTacL10),
                    'away' => self::recentBlock($awayTacL10),
                ],
                'structural' => [
                    'home_structural_rating' => $strength['home_structural']['structural_rating'] ?? null,
                    'home_market_value'      => $strength['home_structural']['market_value']      ?? null,
                    'away_structural_rating' => $strength['away_structural']['structural_rating'] ?? null,
                    'away_market_value'      => $strength['away_structural']['market_value']      ?? null,
                    'structural_rating_diff' => $strength['structural_rating_diff'],
                    'log_market_value_ratio' => $strength['log_market_value_ratio'],
                ],
                'schedule' => [
                    'home' => $homeSchedule,
                    'away' => $awaySchedule,
                ],
                'absence' => [
                    'home' => $homeAbsence,
                    'away' => $awayAbsence,
                ],
                'continuity' => [
                    'home' => $homeContinuity,
                    'away' => $awayContinuity,
                ],
                'age_profile' => [
                    'home' => $homeAge,
                    'away' => $awayAge,
                ],
                'league_context' => $leagueContext,
                'opponent_quality' => [
                    'home' => self::stripInternalKeys($homeOppQuality),
                    'away' => self::stripInternalKeys($awayOppQuality),
                ],
                'opponent_adjusted' => [
                    'home' => $homeAdjPerf,
                    'away' => $awayAdjPerf,
                ],
            ],
            'experimental' => [
                'xg'         => null, // GAP: no TeamRollingXgCalculator — see metadata.gaps
                'h2h'        => $headToHead,
                'time_decay' => [
                    'home' => $homeTimeDecay,
                    'away' => $awayTimeDecay,
                ],
            ],
            'metadata' => [
                'generated_at'    => $generatedAt->toIso8601String(),
                'cutoff'          => $kickoff->toIso8601String(),
                'cutoff_operator' => 'strictly_before',
                'gaps'            => ['experimental_xg_rolling_calculator_missing'],
                'leakage_audit'   => self::leakageAudit(),
            ],
        ];
    }

    /**
     * Flatten the hierarchical snapshot into a single-level associative array.
     *
     * Key convention: path segments joined with underscores, e.g.
     *   core.elo.home_pre_match_elo → core_elo_home_pre_match_elo
     *
     * Null values are preserved.  Sequential (non-associative) arrays and scalars
     * are kept as leaf values without further flattening.
     *
     * @param  array  $snapshot  Return value of aggregate().
     * @return array<string, mixed>
     */
    public static function flatten(array $snapshot): array
    {
        $flat = [];
        self::flattenRecursive($snapshot, '', $flat);
        return $flat;
    }

    /**
     * Competition IDs eligible for "network" Elo scope: the 5 core leagues
     * (config('api-football.core_leagues')) + the 3 UEFA club competitions —
     * national cups (also in config('api-football.additional_competitions'))
     * are deliberately excluded. Resolved via Competition.slug (never a
     * hardcoded internal ID), same resolution idiom used throughout the
     * api-football sync services (e.g. MatchDataScope::competitionIdsForSlugs()).
     *
     * @return array<int, int>
     */
    public static function resolveEloNetworkCompetitionIds(): array
    {
        $slugs = array_merge(
            array_values((array) config('api-football.core_leagues', [])),
            self::ELO_NETWORK_UEFA_SLUGS,
        );

        return Competition::whereIn('slug', $slugs)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Competition IDs eligible for "extended" Elo scope: the 5 core leagues +
     * EVERY competition in config('api-football.additional_competitions') (the
     * 3 UEFA club competitions AND the 6 national cups) — i.e. every
     * competition this project currently imports at all. Resolved entirely
     * from these two existing config lists (no separate hardcoded slug list,
     * no internal DB ID) — any competition imported in the future that is
     * NOT added to either config list is excluded automatically.
     *
     * @return array<int, int>
     */
    public static function resolveEloExtendedCompetitionIds(): array
    {
        $slugs = array_merge(
            array_values((array) config('api-football.core_leagues', [])),
            array_values((array) config('api-football.additional_competitions', [])),
        );

        return Competition::whereIn('slug', $slugs)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Resolve the $allowedCompetitionIds argument for TeamEloCalculator from an
     * eloMode string — single source of truth shared by the single-match path
     * here and HistoricalPredictionDatasetBuilder's bulk path.
     *
     * @return ?array<int, int>  null for 'legacy' (unscoped, current behaviour).
     */
    public static function resolveAllowedEloCompetitionIds(string $eloMode): ?array
    {
        return match ($eloMode) {
            self::ELO_MODE_NETWORK  => self::resolveEloNetworkCompetitionIds(),
            self::ELO_MODE_EXTENDED => self::resolveEloExtendedCompetitionIds(),
            default                 => null,
        };
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * All finished competition+season matches involving $teamId, strictly before
     * $match->kickoff_at, ordered ASC — shared input for TAC, E9, E10, E12.
     */
    private static function loadPreviousMatches(FootballMatch $match, int $teamId): Collection
    {
        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])
            ->where('competition_id', $match->competition_id)
            ->where('season_id', $match->season_id)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where(function ($q) use ($teamId): void {
                $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->orderBy('kickoff_at')
            ->get();
    }

    /**
     * The last-10 Recent window of a team for the opt-in modes (team_history | recent_all), strictly before the match
     * kickoff, oldest first. Single definition shared by aggregate() and by the parallel-prediction capture, so the
     * window reported next to a prediction is exactly the one that fed it.
     *
     * @return Collection<int, FootballMatch>
     */
    public static function recentWindowFor(FootballMatch $match, int $teamId, string $mode): Collection
    {
        return match ($mode) {
            self::RECENT_WINDOW_TEAM_HISTORY => TeamHistoryMatchEligibility::matchesBefore($teamId, $match->kickoff_at)->slice(-10)->values(),
            self::RECENT_WINDOW_ALL          => self::loadAllDefinitiveBefore($match, $teamId)->slice(-10)->values(),
            default                          => throw new InvalidArgumentException("recentWindowFor() supports team_history and recent_all, got '{$mode}'."),
        };
    }

    /**
     * EXPERIMENTAL (RECENT_WINDOW_ALL): every finished match with a valid FT score of $teamId, any competition/season,
     * strictly before the target kickoff, ascending. No MatchDataScope filter (ELO_ONLY / results-only included).
     */
    private static function loadAllDefinitiveBefore(FootballMatch $match, int $teamId): Collection
    {
        // Step 150: same exclusion as the schedule history (keeps the RECENT_ALL experiment inputs unchanged).
        return FootballMatch::notNationalImport()->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where(function ($q) use ($teamId): void {
                $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->orderBy('kickoff_at')
            ->get();
    }

    /**
     * All definitive matches (any competition, any season) for $teamId before
     * $match->kickoff_at — used exclusively for TeamScheduleLoadCalculator (E4).
     */
    private static function loadScheduleHistory(FootballMatch $match, int $teamId): Collection
    {
        // Schedule describes the real calendar: official concluded matches of ANY competition count, results-only
        // ones (config results_only_competitions) included. They stay excluded from Elo, Team History and the model's
        // other inputs. No training row changes: results-only clubs never play in the 5 core leagues.
        // Step 150: the 39 national leagues of the batch import (api-football.national_import.league_ids) are NOT part of this
        // calendar yet - the pilot showed that counting them moves GOAL (rest days / congestion). Hungary NB I is unchanged.
        return FootballMatch::notNationalImport()->whereIn('status', ['finished', 'awarded', 'walkover'])
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where(function ($q) use ($teamId): void {
                $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            })
            ->get(['id', 'kickoff_at']);
    }

    /**
     * All finished competition+season matches (any teams) before $match->kickoff_at
     * — used by CompetitionStatisticsCalculator::calculateLeagueContext (E11).
     */
    private static function loadLeagueContextMatches(FootballMatch $match): Collection
    {
        return FootballMatch::where('competition_id', $match->competition_id)
            ->where('season_id', $match->season_id)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->get([
                'id', 'competition_id', 'season_id', 'kickoff_at', 'status',
                'home_team_id', 'away_team_id', 'home_score_ft', 'away_score_ft',
            ]);
    }

    /**
     * Previous meetings between the two teams in the same competition (any season),
     * most recent first, capped at H2H_LIMIT.
     */
    private static function loadH2HMatches(FootballMatch $match): Collection
    {
        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name', 'season:id,name'])
            ->where('competition_id', $match->competition_id)
            ->where('status', 'finished')
            ->whereNotNull('home_score_ft')
            ->whereNotNull('away_score_ft')
            ->where('kickoff_at', '<', $match->kickoff_at)
            ->where(function ($q) use ($match): void {
                $q->where(function ($inner) use ($match): void {
                    $inner->where('home_team_id', $match->home_team_id)
                          ->where('away_team_id', $match->away_team_id);
                })->orWhere(function ($inner) use ($match): void {
                    $inner->where('home_team_id', $match->away_team_id)
                          ->where('away_team_id', $match->home_team_id);
                });
            })
            ->orderByDesc('kickoff_at')
            ->limit(self::H2H_LIMIT)
            ->get();
    }

    private static function resolveTransfermarktDsId(): ?int
    {
        $id = DataSource::where('slug', 'transfermarkt')->value('id');
        return $id !== null ? (int) $id : null;
    }

    /**
     * Extract the six rolling-average metrics (goals, shots, SoT for/against)
     * from a TeamAnalyticsCalculator result.
     */
    private static function recentBlock(array $tac): array
    {
        $summary   = $tac['summary']   ?? [];
        $technical = $tac['technical'] ?? [];

        return [
            'matches_considered'          => $summary['matches_played']                ?? 0,
            'avg_goals_for'               => $summary['avg_goals_for']                 ?? null,
            'avg_goals_against'           => $summary['avg_goals_against']             ?? null,
            'avg_shots_for'               => $technical['avg_shots_for']               ?? null,
            'avg_shots_against'           => $technical['avg_shots_against']           ?? null,
            'avg_shots_on_target_for'     => $technical['avg_shots_on_target_for']     ?? null,
            'avg_shots_on_target_against' => $technical['avg_shots_on_target_against'] ?? null,
        ];
    }

    /** Remove internal-use keys (prefixed with _) before exposing to callers. */
    private static function stripInternalKeys(array $data): array
    {
        return array_filter(
            $data,
            static fn (string $key): bool => !str_starts_with($key, '_'),
            ARRAY_FILTER_USE_KEY
        );
    }

    private static function leakageAudit(): array
    {
        return [
            'elo'               => 'CLEAN — TeamStrengthComparisonCalculator replays all matches strictly < kickoff_at',
            'recent'            => 'CLEAN — homePrev/awayPrev enforce kickoff_at < target; TAC performs no DB query',
            'structural'        => 'CLEAN — snapshot_date <= referenceDate; null for matches predating first snapshot',
            'schedule'          => 'CLEAN — TeamScheduleLoadCalculator internal guard: kickoff_at < targetKickoff',
            'absence'           => 'CLEAN — double guard (query + timestamp) in TeamAbsenceImpactCalculator',
            'continuity'        => 'CLEAN — double guard (query + timestamp) in TeamStarterContinuityCalculator',
            'age_profile'       => 'CLEAN — double guard (query + timestamp) in TeamAgeProfileCalculator',
            'league_context'    => 'CLEAN — leagueMatches query enforces kickoff_at < target',
            'opponent_quality'  => 'CLEAN — Elo replay on caller-filtered windows; structural uses season-baseline semantics',
            'opponent_adjusted' => 'CLEAN — 0 DB queries; consumes pre-loaded eloContext + matchStats',
            'xg'                => 'N/A — calculator not yet implemented (see gaps)',
            'h2h'               => 'CLEAN — h2hMatches query enforces kickoff_at < target; spans seasons within competition',
            'time_decay'        => 'CLEAN — internal guard: kickoff_at < targetKickoff + max_horizon_days cap',
        ];
    }

    /**
     * Recursively flatten nested associative arrays with underscore-joined keys.
     * Sequential (integer-indexed 0..N) arrays and scalars/null are leaf values.
     *
     * @param  array<string, mixed>  $data
     * @param  string                $prefix
     * @param  array<string, mixed>  &$flat
     */
    private static function flattenRecursive(array $data, string $prefix, array &$flat): void
    {
        foreach ($data as $key => $value) {
            $fullKey = $prefix === '' ? (string) $key : $prefix . '_' . $key;

            if (is_array($value) && !empty($value) && self::isAssociative($value)) {
                self::flattenRecursive($value, $fullKey, $flat);
            } else {
                $flat[$fullKey] = $value;
            }
        }
    }

    private static function isAssociative(array $arr): bool
    {
        return array_keys($arr) !== range(0, count($arr) - 1);
    }
}
