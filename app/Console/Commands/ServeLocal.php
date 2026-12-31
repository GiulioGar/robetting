<?php

namespace App\Console\Commands;

use App\Models\DataSource;
use App\Models\DataSyncRun;
use App\Services\DataSources\ApiFootball\ApiFootballFixtureSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballInjurySyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchEventSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchLineupSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchPlayerStatisticsSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchStatisticsSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballResultRefreshService;
use App\Services\DataSources\ApiFootball\MatchDataScope;
use App\Services\Prediction\LatentFitMatchEligibility;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class ServeLocal extends Command
{
    protected $signature = 'robetting:serve
        {--port=8000    : Port for the dev server}
        {--season=2026  : Current season year for calendar stale check}
        {--skip-server  : Skip starting the dev server (for tests)}
        {--once         : Run one refresh cycle then exit (for tests)}
        {--interval=300 : Result refresh interval in seconds}';

    protected $description = 'Start local dev environment: catch-up, calendar check, dev server + result refresh';

    /** Step 134 — cadence of the periodic official predictions capture while the server runs (12h). */
    public const OFFICIAL_CAPTURE_INTERVAL_SECONDS = 43200;

    /** Unix time of the last official capture attempt (startup or periodic); null = none yet in this process. */
    private ?int $lastOfficialCaptureAt = null;

    /** Step 145 — cadence of the periodic PUBLIC_LATEST refresh check while the server runs (12h). */
    public const PUBLIC_REFRESH_INTERVAL_SECONDS = 43200;

    /** Unix time of the last public refresh attempt (startup or periodic); null = none yet in this process. */
    private ?int $lastPublicRefreshAt = null;

    /** Player statistics (minutes, starts): checked at startup, then at most once an hour, so a match that keeps failing is not retried on every tick. */
    public const PLAYER_STATS_INTERVAL_SECONDS = 3600;

    /** Minutes after the final whistle: the feed is settled and an empty answer (stored as "no data") is not just early. */
    private const PLAYER_STATS_GRACE_MINUTES = 60;

    /** Only matches this recent are filled automatically; older gaps belong to robetting:backfill-player-statistics. */
    private const PLAYER_STATS_MAX_AGE_DAYS = 30;

    /** One API call per match: cap per run, most recent first, the rest at the next run. */
    private const PLAYER_STATS_MAX_PER_RUN = 60;

    /** Unix time of the last player statistics run (startup or periodic); null = none yet in this process. */
    private ?int $lastPlayerStatsAt = null;

    public function handle(
        ApiFootballResultRefreshService       $refreshService,
        ApiFootballFixtureSyncService         $fixtureService,
        ApiFootballMatchStatisticsSyncService $statsService,
        ApiFootballMatchEventSyncService      $eventsService,
        ApiFootballMatchLineupSyncService     $lineupsService,
        ApiFootballInjurySyncService          $injuriesService,
    ): int {
        $this->runStartup($refreshService, $fixtureService, $statsService, $eventsService, $lineupsService, $injuriesService);
        // The startup attempt (run or deliberately skipped) starts the 12h cadence: no retry storm after a failure.
        $this->lastOfficialCaptureAt = time();

        if ($this->option('once')) {
            $this->runRefresh($refreshService);
            $this->runPendingLineups($lineupsService);
            $this->runLiveEvents($eventsService);
            $this->runLiveStats($statsService);
            $this->runPendingStats($statsService);
            $this->runPendingEvents($eventsService);
            $this->runPendingInjuries($injuriesService);
            $this->info('[startup] Refreshing public predictions...');
            $this->runPublicPredictionsRefresh();
            return self::SUCCESS;
        }

        $server = null;
        if (!$this->option('skip-server')) {
            $server = $this->startDevServer();
        }

        // Step 1A.6 — deliberately AFTER the dev server is already up: the
        // first refresh of a given day can take well over a minute (full
        // Candidate47 pipeline per eligible match), and running it inside
        // runStartup() (before the server starts) made the whole site
        // unreachable for that entire time. The site is reachable the moment
        // startDevServer() returns; this call only delays the command's own
        // entry into the periodic sleep loop below, not the site itself.
        // Exactly once per process start here; afterwards the loop re-checks every
        // PUBLIC_REFRESH_INTERVAL_SECONDS (runPeriodicPublicPredictionsRefresh). The
        // per-match/per-day freshness guard already in
        // PublicPredictionRecorder/PublicPredictionRefreshService stays the only
        // source of truth for whether any work actually happens on a given call.
        $this->info('[startup] Refreshing public predictions...');
        $this->runPublicPredictionsRefresh();
        // The 12h cadence counts from the END of this (possibly long) startup refresh.
        $this->lastPublicRefreshAt = time();

        $interval = max(60, (int) $this->option('interval'));
        $this->info("Result refresh every {$interval}s. Ctrl+C to stop.");

        while (true) {
            sleep($interval);

            if ($server && !$server->isRunning()) {
                $this->error('Dev server stopped unexpectedly.');
                break;
            }

            $this->runRefresh($refreshService);
            $this->runPendingLineups($lineupsService);
            $this->runLiveEvents($eventsService);
            $this->runLiveStats($statsService);
            $this->runPendingStats($statsService);
            $this->runPendingEvents($eventsService);
            $this->runPeriodicPlayerStats();
            $this->runPendingInjuries($injuriesService);
            $this->runPeriodicOddsSync();
            $this->runPeriodicOfficialCapture();
            $this->runPeriodicPublicPredictionsRefresh();
        }

        return self::SUCCESS;
    }

    private function runStartup(
        ApiFootballResultRefreshService       $refreshService,
        ApiFootballFixtureSyncService         $fixtureService,
        ApiFootballMatchStatisticsSyncService $statsService,
        ApiFootballMatchEventSyncService      $eventsService,
        ApiFootballMatchLineupSyncService     $lineupsService,
        ApiFootballInjurySyncService          $injuriesService,
    ): void {
        // false as soon as a result/calendar sync actually FAILED (not when it
        // was legitimately skipped because the data is already fresh).
        $syncOk = true;

        $this->info('[startup] Running catch-up...');
        try {
            $catchUp = $refreshService->catchUp();
            $this->line("  candidates={$catchUp['candidates']}  updated={$catchUp['updated']}  api_calls={$catchUp['api_calls']}");
            if (($catchUp['failed_batches'] ?? 0) > 0) {
                $this->error("  [sync] catch-up: {$catchUp['failed_batches']} API batch(es) FAILED");
                $syncOk = false;
            }
        } catch (\Throwable $e) {
            $this->error('  [sync] catch-up failed: ' . $e->getMessage());
            $syncOk = false;
        }

        $this->info('[startup] Checking calendar staleness...');
        try {
            $syncOk = $this->maybeRefreshCalendar($fixtureService) && $syncOk;
        } catch (\Throwable $e) {
            $this->error('  [sync] calendar refresh failed: ' . $e->getMessage());
            $syncOk = false;
        }

        $this->info('[startup] Syncing pending lineups...');
        $this->runPendingLineups($lineupsService);

        $this->info('[startup] Syncing pending statistics...');
        $this->runPendingStats($statsService);

        $this->info('[startup] Syncing pending events...');
        $this->runPendingEvents($eventsService);

        $this->info('[startup] Syncing recent player statistics...');
        $this->runPeriodicPlayerStats();

        $this->info('[startup] Syncing pending injuries (72h window)...');
        $this->runPendingInjuries($injuriesService);

        $this->info('[startup] Syncing pre-match odds...');
        $this->runOddsSync();

        $this->info('[startup] Syncing pre-match GOAL odds...');
        $this->runGoalOddsSync();

        $this->info('[startup] Capturing learning data...');
        $this->runOfficialResultsCapture();

        // Official predictions are append-only: never capture them against
        // results that failed to sync, or a latent snapshot that is known to be
        // stale (or whose refresh failed). A failed sync also skips the latent
        // refresh, which would otherwise be fitted on incomplete data.
        if (! $syncOk) {
            $this->error('[sync] result/calendar sync FAILED — latent refresh and official predictions capture SKIPPED.');
        } elseif ($this->ensureLatentSnapshotCurrent()) {
            $this->runOfficialPredictionsCapture();
        } else {
            $this->error('[latent] official predictions capture SKIPPED — latent snapshot is not current.');
        }

        $this->info('[startup] Recording GOAL evaluations...');
        $this->runGoalEvaluationsRecord();

        $this->info('[startup] Capturing parallel Recent experiment (UEFA)...');
        $this->runRecentExperimentCapture();
    }

    /**
     * Prospective Candidate47 (Team History) vs RECENT_ALL pair on upcoming UEFA fixtures — separate purpose, never read by
     * the official Learning Loop. Fail-safe: errors are logged and never stop the startup or the official capture.
     */
    private function runRecentExperimentCapture(): void
    {
        try {
            $this->callSilently('robetting:capture-recent-experiment', ['--within-hours' => 72]);
            $this->line('[recent-exp] experiment capture completed');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[recent-exp] capture failed: ' . $e->getMessage(), ['exception' => $e]);
            $this->error('[recent-exp] capture failed: ' . $e->getMessage() . ' (startup continues)');
        }
    }

    /**
     * GOAL evaluation register — append-only pre-match photographs (official Candidate47 vs stored GOAL quotes).
     * Uses only predictions/quotes already persisted (no API). Fail-safe: errors are logged and reported but never
     * stop the startup, the portal or the official predictions capture.
     */
    private function runGoalEvaluationsRecord(): void
    {
        try {
            $this->callSilently('robetting:record-goal-evaluations');
            $this->line('[goal-eval] GOAL evaluations recorded');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[goal-eval] recording failed: ' . $e->getMessage(), ['exception' => $e]);
            $this->error('[goal-eval] recording failed: ' . $e->getMessage() . ' (startup continues)');
        }
    }

    /**
     * Refresh the Latent snapshot only when the DB holds finished matches that
     * the snapshot does not include. "Eligible" is exactly the export/fit
     * policy (LatentFitMatchEligibility, same as robetting:prediction-snapshots-status).
     * Runs after the result sync and before the official predictions capture.
     * Returns true when the snapshot is current (or was just refreshed),
     * false when it is stale and could not be refreshed.
     */
    protected function ensureLatentSnapshotCurrent(): bool
    {
        try {
            $path     = PredictionSnapshotsStatus::latentSnapshotPath();
            $snapshot = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $db       = LatentFitMatchEligibility::countAndLatestKickoff(
                CarbonImmutable::now('UTC'),
                PredictionSnapshotsStatus::LATENT_FROM_SEASON,
            );

            $reason = null;
            if (! is_array($snapshot) || ! isset($snapshot['match_count'], $snapshot['last_match_included_at'])) {
                $reason = 'snapshot missing or invalid';
            } elseif ($db['count'] > (int) $snapshot['match_count']) {
                $reason = ($db['count'] - (int) $snapshot['match_count']) . ' new eligible match(es)';
            } elseif ($db['latest_kickoff_at'] !== null
                && CarbonImmutable::parse($db['latest_kickoff_at'])->gt(CarbonImmutable::parse($snapshot['last_match_included_at']))) {
                $reason = 'newer eligible kickoff than the snapshot';
            }

            if ($reason === null) {
                $this->line('[latent] snapshot current — refresh skipped');
                return true;
            }

            $this->info("[latent] {$reason} — refreshing latent snapshot...");
            $exit = $this->callSilently('robetting:refresh-prediction-snapshots', ['--only' => 'latent', '--python' => 'py']);
            if ($exit !== self::SUCCESS) {
                $this->error('[latent] latent snapshot refresh FAILED (exit ' . $exit . ')');
                return false;
            }

            $this->line('[latent] latent snapshot refresh completed');
            return true;
        } catch (\Throwable $e) {
            $this->error('[latent] latent snapshot check/refresh failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * P27G — local-dev convenience: keep the Learning Loop's official
     * predictions/results (P27B/P27C) moving forward automatically whenever
     * the dev portal is started, instead of requiring a manual artisan call.
     * Runs once per startup only (never in the periodic refresh loop).
     *
     * Reuses the existing capture commands as-is via $this->callSilently()
     * (no logic duplicated here) — their own idempotency is what makes
     * running them on every `robetting:serve` startup safe. Output is
     * suppressed (no payload/feature dump), only a one-line status is
     * shown. A failure here is support tooling, not a hard dependency —
     * it must never prevent the dev server from starting.
     */
    private function runOfficialResultsCapture(): void
    {
        try {
            $this->callSilently('robetting:capture-official-results');
            $this->line('[learning] official results capture completed');
        } catch (\Throwable $e) {
            $this->error('[learning] official results capture failed: ' . $e->getMessage());
        }
    }

    /**
     * Step 134 — keeps the official capture going while `robetting:serve` stays up, instead of only at startup.
     * Due only once OFFICIAL_CAPTURE_INTERVAL_SECONDS have elapsed since the previous attempt (startup or periodic);
     * the timestamp is advanced BEFORE running, so a failure or a stale snapshot is retried at the next cadence, never
     * on every loop tick. Same guard as startup (latent snapshot must be current); same command, same 72h window,
     * same idempotency/safety margin (existing rows are never overwritten, no post-kickoff capture). The loop is
     * single-threaded, so runs cannot overlap. No extra API call or sync is made for the capture.
     *
     * @return bool true when the capture command was invoked
     */
    public function runPeriodicOfficialCapture(?int $now = null): bool
    {
        $now ??= time();
        if ($this->lastOfficialCaptureAt !== null
            && $now - $this->lastOfficialCaptureAt < self::OFFICIAL_CAPTURE_INTERVAL_SECONDS) {
            return false;
        }
        $this->lastOfficialCaptureAt = $now;

        $this->info('[periodic] official predictions capture due...');
        if (! $this->ensureLatentSnapshotCurrent()) {
            $this->error('[periodic] official predictions capture SKIPPED — latent snapshot is not current (next try in 12h).');
            return false;
        }

        $this->runOfficialPredictionsCapture();

        return true;
    }

    private function runOfficialPredictionsCapture(): void
    {
        try {
            $this->callSilently('robetting:capture-official-predictions', ['--within-hours' => 72]);
            $this->line('[learning] official predictions capture completed');
        } catch (\Throwable $e) {
            $this->error('[learning] official predictions capture failed: ' . $e->getMessage());
        }
    }

    /**
     * Step 1A.5/1A.6 — portal-facing PUBLIC_LATEST predictions, kept fresh
     * automatically once per process start (called from handle(), not
     * runStartup() — see the Step 1A.6 comment at the call site: the first
     * refresh of a given day can take well over a minute, so it must never
     * run before the dev server is already reachable). Still exactly once
     * per start, never in the periodic refresh loop. The command/service's
     * own per-match, per-day (Europe/Rome) freshness guard is the sole source
     * of truth for whether any work actually happens on a given call;
     * ServeLocal does not duplicate or re-check that freshness itself. Same
     * fail-safe posture as the official capture calls above: a failure here
     * must never prevent the dev server from starting.
     */
    /**
     * Step 145 — keeps the portal's PUBLIC_LATEST predictions fresh while `robetting:serve` stays up (new fixtures, new day).
     * Same cadence mechanism as runPeriodicOfficialCapture(): due only after PUBLIC_REFRESH_INTERVAL_SECONDS since the previous
     * attempt (startup or periodic); the timestamp is advanced BEFORE running, so an error is retried at the next cadence, never
     * on every 300s tick. It runs the SAME command as startup (`robetting:refresh-public-predictions --days=30`), whose per-match
     * per-day guard makes an extra check cheap (matches already refreshed today cost one light query each) and whose eligibility
     * (future kickoffs only, 5 leagues + 3 UEFA club competitions) is unchanged. The loop is single-threaded: no overlapping runs.
     *
     * @return bool true when the refresh command was invoked
     */
    public function runPeriodicPublicPredictionsRefresh(?int $now = null): bool
    {
        $now ??= time();
        if ($this->lastPublicRefreshAt !== null
            && $now - $this->lastPublicRefreshAt < self::PUBLIC_REFRESH_INTERVAL_SECONDS) {
            return false;
        }
        $this->lastPublicRefreshAt = $now;

        $this->info('[periodic] public predictions refresh due...');
        $this->runPublicPredictionsRefresh();

        return true;
    }

    private function runPublicPredictionsRefresh(): void
    {
        try {
            $this->callSilently('robetting:refresh-public-predictions', ['--days' => 30]);
            $this->line('[public] public predictions refresh completed');
        } catch (\Throwable $e) {
            $this->error('[public] public predictions refresh failed: ' . $e->getMessage());
        }
    }

    /** @return bool false only when the calendar sync actually ran and a competition FAILED. */
    private function maybeRefreshCalendar(ApiFootballFixtureSyncService $fixtureService): bool
    {
        $ds = DataSource::where('slug', 'api-football')->first();
        if (!$ds) {
            $this->warn('  API-Football data source not found — skipping.');
            return true;
        }

        $lastSync = DataSyncRun::where('data_source_id', $ds->id)
            ->where('sync_type', 'fixture_sync')
            ->orderBy('started_at', 'desc')
            ->first();

        $isStale = $lastSync === null || $lastSync->started_at->lt(now()->subHours(36));

        if (!$isStale) {
            $this->line("  Calendar fresh (last: {$lastSync->started_at->format('d/m/Y H:i')}) — skipping.");
            return true;
        }

        $reason = $lastSync === null ? 'never synced' : 'last sync > 36h ago';
        $this->info("  Calendar stale ({$reason}) — running REFRESH sync...");

        $season = (int) $this->option('season');
        $result = $fixtureService->syncAllCompetitions($season, ApiFootballFixtureSyncService::MODE_REFRESH);

        $updated = array_sum(array_column($result['results'], 'updated'));
        $calls   = array_sum(array_column($result['results'], 'api_calls'));
        $this->line("  Done: {$updated} updated, {$calls} API calls.");

        $failed = count(array_filter($result['results'], fn ($r) => ($r['status'] ?? '') === 'failed'));
        if ($failed > 0) {
            $this->error("  [sync] calendar refresh: {$failed} competition(s) FAILED");
            return false;
        }

        return true;
    }

    private function runRefresh(ApiFootballResultRefreshService $service): void
    {
        $result = $service->refresh();
        $msg    = "[refresh] candidates={$result['candidates']}  updated={$result['updated']}  api_calls={$result['api_calls']}";
        if ($result['daily_remaining'] !== null) {
            $msg .= "  [rem:{$result['daily_remaining']}]";
        }
        $this->line($msg);
    }

    /**
     * Odds V1 — pre-match 1X2 prospective collection. The service enforces its own
     * per-competition ~3h throttle and only queries competitions with upcoming
     * fixtures, so calling it on every loop tick costs nothing when nothing is due.
     * Fail-safe: an Odds failure must never stop the rest of the serve loop.
     */
    private function runOddsSync(): void
    {
        try {
            $r = app(\App\Services\DataSources\ApiFootball\ApiFootballOddsSyncService::class)->syncPending();
            if ($r['api_calls'] > 0) {
                $this->line("[odds] competitions={$r['competitions']}  api_calls={$r['api_calls']}  created={$r['created']}  duplicates={$r['duplicates']}  skipped={$r['skipped']}  errors={$r['errors']}");
            }
        } catch (\Throwable $e) {
            $this->error('[odds] sync failed: ' . $e->getMessage());
        }
    }

    /**
     * Periodic tick of the serve loop for the pre-match quotes: 1X2 then GOAL. Each service enforces its own
     * per-competition ~3h throttle, so most ticks make no API call; with serve up the GOAL verifications stay
     * within the observatory freshness window instead of ageing from the startup fetch. The GOAL evaluation
     * register is NOT run here: it stays startup-only (research sampling unchanged).
     */
    public function runPeriodicOddsSync(): void
    {
        $this->runOddsSync();
        $this->runGoalOddsSync();
    }

    /**
     * Odds GOAL — pre-match goal-market collection (core leagues + UEFA), at startup and on every loop tick
     * (runPeriodicOddsSync). The service enforces its own per-competition ~3h throttle. Fail-safe and non-blocking:
     * a GOAL-odds failure is reported but never stops the startup, the loop, the portal or the official
     * predictions capture (it does not affect the result/calendar sync gate).
     */
    private function runGoalOddsSync(): void
    {
        try {
            $r = app(\App\Services\DataSources\ApiFootball\ApiFootballGoalOddsSyncService::class)->syncPending();
            if ($r['api_calls'] > 0) {
                $this->line("[goal-odds] competitions={$r['competitions']}  api_calls={$r['api_calls']}  created={$r['created']}  duplicates={$r['duplicates']}  skipped={$r['skipped']}  errors={$r['errors']}");
            }
            if ($r['errors'] > 0) {
                $this->error("[goal-odds] {$r['errors']} competition(s) FAILED (startup continues)");
            }
        } catch (\Throwable $e) {
            $this->error('[goal-odds] sync failed: ' . $e->getMessage() . ' (startup continues)');
        }
    }

    private function runPendingStats(ApiFootballMatchStatisticsSyncService $service): void
    {
        $result = $service->syncPending();
        if ($result['candidates'] > 0) {
            $this->line("[pending-stats] candidates={$result['candidates']}  synced={$result['synced']}  failed={$result['failed']}  api_calls={$result['api_calls']}");
        }
    }

    private function runLiveStats(ApiFootballMatchStatisticsSyncService $service): void
    {
        $result = $service->syncLive();
        if ($result['candidates'] > 0) {
            $this->line("[live-stats] candidates={$result['candidates']}  synced={$result['synced']}  failed={$result['failed']}  api_calls={$result['api_calls']}");
        }
    }

    private function runLiveEvents(ApiFootballMatchEventSyncService $service): void
    {
        $result = $service->syncLive();
        if ($result['candidates'] > 0) {
            $this->line("[live-events] candidates={$result['candidates']}  synced={$result['synced']}  failed={$result['failed']}  api_calls={$result['api_calls']}");
        }
    }

    private function runPendingEvents(ApiFootballMatchEventSyncService $service): void
    {
        $result = $service->syncPending();
        if ($result['candidates'] > 0) {
            $this->line("[pending-events] candidates={$result['candidates']}  synced={$result['synced']}  failed={$result['failed']}  api_calls={$result['api_calls']}");
        }
    }

    /**
     * Player statistics (/fixtures/players) of the recent matches of the core leagues and of the cups of their teams: minutes and starts behind the squad blocks of the match
     * page, the absence weights and two Candidate47 continuity features. Fail-safe: never stops the startup or the loop.
     *
     * @return bool true when the sync was invoked
     */
    public function runPeriodicPlayerStats(?int $now = null): bool
    {
        $now ??= time();
        if ($this->lastPlayerStatsAt !== null && $now - $this->lastPlayerStatsAt < self::PLAYER_STATS_INTERVAL_SECONDS) {
            return false;
        }
        $this->lastPlayerStatsAt = $now;

        try {
            $r = app(ApiFootballMatchPlayerStatisticsSyncService::class)->syncPending(
                self::PLAYER_STATS_GRACE_MINUTES,
                self::PLAYER_STATS_MAX_AGE_DAYS,
                self::PLAYER_STATS_MAX_PER_RUN,
                [MatchDataScope::CORE, MatchDataScope::TEAM_HISTORY],
            );
            if ($r['candidates'] > 0) {
                $this->line("[player-stats] candidates={$r['candidates']}  synced={$r['synced']}  failed={$r['failed']}  api_calls={$r['api_calls']}");
            }
        } catch (\Throwable $e) {
            $this->error('[player-stats] sync failed: ' . $e->getMessage());
        }

        return true;
    }

    private function runPendingLineups(ApiFootballMatchLineupSyncService $service): void
    {
        $result = $service->syncPending();
        if ($result['candidates'] > 0) {
            $this->line("[pending-lineups] candidates={$result['candidates']}  synced={$result['synced']}  failed={$result['failed']}  empty={$result['empty']}  api_calls={$result['api_calls']}");
        }
    }

    /**
     * Availability V1 Step 5D — prospective player-absence snapshot on a
     * fixed 72h window (matches the validated manual run in Step 5C). The
     * service owns its own kickoff-distance throttle (Step 5B); nothing is
     * duplicated here. Wrapped in try/catch because an uncaught failure here
     * (e.g. missing api-football DataSource) must never block server startup
     * or the periodic refresh loop — same fail-safe posture as the P27G
     * learning-capture calls above.
     */
    private function runPendingInjuries(ApiFootballInjurySyncService $service): void
    {
        try {
            // Scoped to core_leagues: Availability has its own pipeline/coverage
            // and must never auto-extend to additional_competitions (UEFA/coppe)
            // — see A5.4/A5.5 audit.
            $coreSlugs = array_values((array) config('api-football.core_leagues', []));
            $result    = $service->syncPending(3, $coreSlugs);
            if ($result['candidates'] > 0) {
                $this->line("[pending-injuries] candidates={$result['candidates']}  synced={$result['synced']}  skipped_throttle={$result['skipped_throttle']}  failed={$result['failed']}  api_calls={$result['api_calls']}");
            }
        } catch (\Throwable $e) {
            $this->error('[pending-injuries] sync failed: ' . $e->getMessage());
        }
    }

    private function startDevServer(): Process
    {
        $port    = (int) $this->option('port');
        $artisan = base_path('artisan');
        $process = new Process([PHP_BINARY, $artisan, 'serve', "--port={$port}"]);
        $process->start(fn($type, $buf) => $this->output->write($buf));
        $this->info("Dev server started at http://localhost:{$port}");
        return $process;
    }
}
