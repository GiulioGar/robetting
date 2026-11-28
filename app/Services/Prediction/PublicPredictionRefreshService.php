<?php

namespace App\Services\Prediction;

use App\Models\FootballMatch;
use App\Services\Prediction\StatPreview\MatchStatPreviewService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 1A.4 — generates/refreshes PUBLIC_LATEST (portal-facing) predictions.
 *
 * Deliberately separate from OfficialPredictionCaptureService (Learning
 * Loop): that service's persistence (append-only via OfficialPredictionRecorder)
 * and idempotency (per exact kickoff_at, never per day) are wrong for a
 * value meant to be refreshed daily. This service reuses its
 * findEligibleMatches() AS-IS (same 5-core-leagues/current-season/scheduled/
 * kickoff-window policy, single source of truth, never duplicated) but never
 * calls its capture()/preClassify() — persistence here goes exclusively
 * through PublicPredictionRecorder.
 *
 * Model: candidate47_structural_log ONLY, via the exact same validated path
 * CandidateModelService::officialPredictionData() already uses for Learning
 * Loop capture (same feature resolution, same inferRobustBP() math). NEVER
 * falls back to FULL59 — a match with no Candidate47 available is counted
 * unavailable, never given a substitute prediction.
 */
class PublicPredictionRefreshService
{
    public const MODEL_KEY = OfficialPredictionCaptureService::MODEL_KEY;

    /**
     * Test seam: builds the Candidate47 service used for UEFA club matches (production uses the Champions profile files
     * below, exactly like the match page). Null = production behaviour.
     *
     * @var (\Closure(): ?CandidateModelService)|null
     */
    public static ?\Closure $uefaCandidateServiceFactory = null;

    private ?MatchStatPreviewService $statPreviews = null;
    /** @var array<string, int> */
    private array $statPreviewCounts = [];

    private ?CandidateModelService $uefaCandidateService = null;
    private bool $uefaCandidateServiceResolved = false;

    public function __construct(
        private readonly MatchPredictionService $predictionService,
        private readonly CandidateModelService $candidateService,
        private readonly OfficialPredictionCaptureService $eligibilityService,
    ) {}

    /**
     * @return array{eligible: int, created: int, updated: int, skipped_today: int, unavailable: int, errors: int}
     */
    public function refresh(CarbonImmutable $now, int $days): array
    {
        $coreMatches = $this->eligibilityService->findEligibleMatches($now, $days * 24);
        // Step 144: the three UEFA club competitions are public-prediction eligible too (same profile as the match page);
        // OfficialPredictionCaptureService::findEligibleMatches() is untouched, so official capture stays on the 5 leagues.
        $uefaMatches = $this->findEligibleUefaMatches($now, $days * 24);
        $uefaIds = array_flip($uefaMatches->pluck('id')->all());
        $matches = $coreMatches->concat($uefaMatches)->sortBy('kickoff_at')->values();

        $counts = [
            'eligible'      => 0,
            'created'       => 0,
            'updated'       => 0,
            'skipped_today' => 0,
            'unavailable'   => 0,
            'errors'        => 0,
        ];

        $this->statPreviewCounts = [];
        foreach ($matches as $match) {
            $counts['eligible']++;
            $this->processMatch($match, $now, $counts, isset($uefaIds[$match->id]));
            // Statistical-family previews (match_stat_previews): independent of the 1X2 outcome above and fully isolated from it.
            $this->refreshStatPreviews($match, $now);
        }
        if ($this->statPreviewCounts !== []) {
            Log::info('public refresh: stat previews ' . json_encode($this->statPreviewCounts));
        }

        return $counts;
    }

    /** Outcome counts of the last refresh()'s stat previews (e.g. ['created' => 8, 'skipped_today' => 4]); not part of the 1X2 counts. */
    public function lastStatPreviewCounts(): array
    {
        return $this->statPreviewCounts;
    }

    /** Never throws: a failure of the previews must not turn a good 1X2 refresh into an error. */
    private function refreshStatPreviews(FootballMatch $match, CarbonImmutable $now): void
    {
        try {
            $this->statPreviews ??= app(MatchStatPreviewService::class);
            foreach ($this->statPreviews->refreshForMatch($match, $now) as $outcome) {
                $this->statPreviewCounts[$outcome] = ($this->statPreviewCounts[$outcome] ?? 0) + 1;
            }
        } catch (Throwable $e) {
            Log::warning("public refresh: stat previews failed for match {$match->id}: {$e->getMessage()}");
            $this->statPreviewCounts['error'] = ($this->statPreviewCounts['error'] ?? 0) + 1;
        }
    }

    /**
     * Scheduled UEFA club fixtures (Champions / Europa / Conference League) of the CURRENT season of each competition with kickoff
     * in the window; same shape and rules as the core eligibility (future kickoff only, never a retroactive row).
     *
     * @return Collection<int, FootballMatch>
     */
    public function findEligibleUefaMatches(CarbonImmutable $now, int $withinHours): Collection
    {
        $competitionIds = \App\Models\Competition::whereIn('slug', StatFamilyScope::UEFA_CLUB)->pluck('id');
        if ($competitionIds->isEmpty()) {
            return new Collection();
        }

        $currentYears = \App\Models\Season::whereIn('competition_id', $competitionIds)
            ->selectRaw('competition_id, MAX(year_start) as max_year')
            ->groupBy('competition_id')
            ->pluck('max_year', 'competition_id');
        $seasonIds = \App\Models\Season::whereIn('competition_id', $competitionIds)
            ->get(['id', 'competition_id', 'year_start'])
            ->filter(fn ($s) => ($currentYears[$s->competition_id] ?? null) === $s->year_start)
            ->pluck('id');

        return FootballMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])
            ->whereIn('competition_id', $competitionIds)
            ->whereIn('season_id', $seasonIds)
            ->where('status', 'scheduled')
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', $now)
            ->where('kickoff_at', '<=', $now->addHours($withinHours))
            ->orderBy('kickoff_at')
            ->get();
    }

    /**
     * Candidate47 with the Champions profile (anchored latent + extended structural snapshots + Team History Recent artifact):
     * the SAME files PublicMatchPredictionService::predictExperimental() uses for UEFA matches on the match page, so the stored
     * numbers are the ones the page shows. Null (match counted unavailable, never a FULL59 substitute) when a file is missing.
     */
    private function uefaCandidateService(): ?CandidateModelService
    {
        if ($this->uefaCandidateServiceResolved) {
            return $this->uefaCandidateService;
        }
        $this->uefaCandidateServiceResolved = true;

        if (self::$uefaCandidateServiceFactory !== null) {
            return $this->uefaCandidateService = (self::$uefaCandidateServiceFactory)();
        }

        $files = [
            PublicMatchPredictionService::EXPERIMENTAL_CAND47_ARTIFACT,
            PublicMatchPredictionService::EXPERIMENTAL_LATENT_SNAPSHOT,
            PublicMatchPredictionService::EXPERIMENTAL_STRUCTURAL_SNAPSHOT,
        ];
        foreach ($files as $f) {
            if (! file_exists(base_path('tools/models/' . $f))) {
                return null;
            }
        }

        return $this->uefaCandidateService = new CandidateModelService(
            base_path('tools/models/' . $files[0]),
            base_path('tools/models/' . $files[1]),
            base_path('tools/models/' . $files[2]),
        );
    }

    /**
     * @param array{eligible: int, created: int, updated: int, skipped_today: int, unavailable: int, errors: int} $counts
     */
    private function processMatch(FootballMatch $match, CarbonImmutable $now, array &$counts, bool $isUefa = false): void
    {
        try {
            // Cheap pre-check (one query) BEFORE running the full pipeline —
            // this is exactly the cost this whole refresh mechanism exists to
            // avoid paying for matches already fresh today.
            if (PublicPredictionRecorder::alreadyUpdatedToday($match->id, self::MODEL_KEY, $now)) {
                $counts['skipped_today']++;
                return;
            }

            $candidate = $isUefa ? $this->uefaCandidateService() : $this->candidateService;
            if ($candidate === null) {
                $counts['unavailable']++;
                return;
            }

            $resolved = $this->resolveCandidate47Data($match, $candidate);

            if ($resolved['status'] === 'error' || $resolved['status'] === 'unavailable') {
                $counts[$resolved['status'] === 'error' ? 'errors' : 'unavailable']++;
                return;
            }

            $official = $resolved['data'];

            $result = PublicPredictionRecorder::upsert([
                'match_id'                     => $match->id,
                'model_key'                    => $official['model_key'],
                'model_version'                => $official['model_version'],
                'feature_set_version'          => $official['feature_set_version'],
                'artifact_path'                => $official['artifact_path'],
                'kickoff_at'                   => $match->kickoff_at,
                'lambda_home'                  => $official['lambda_home'],
                'lambda_away'                  => $official['lambda_away'],
                'lambda3'                      => $official['lambda3'],
                'probability_home'             => $official['probability_home'],
                'probability_draw'             => $official['probability_draw'],
                'probability_away'             => $official['probability_away'],
                'features_json'                => $official['features_json'],
                'availability_snapshot_json'   => AvailabilitySnapshotBuilder::buildOrNull($match, $now),
                'structural_snapshot_version'  => $official['structural_snapshot_generated_at'],
                'latent_snapshot_generated_at' => $official['latent_snapshot_generated_at'],
            ], $now);

            match ($result['outcome']) {
                'CREATED'       => $counts['created']++,
                'UPDATED'       => $counts['updated']++,
                'SKIPPED_TODAY' => $counts['skipped_today']++,
            };
        } catch (Throwable) {
            $counts['errors']++;
        }
    }

    /**
     * Resolve the Candidate47 (candidate47_structural_log) payload for a
     * match, WITHOUT persisting anything — mirrors
     * OfficialPredictionCaptureService::resolveOfficialData() (private there,
     * so re-implemented here rather than modifying that class) but this copy
     * exists purely to feed PublicPredictionRecorder, never
     * OfficialPredictionRecorder.
     *
     * @return array{status: 'ok', data: array}|array{status: 'unavailable'|'error', reason: string}
     */
    private function resolveCandidate47Data(FootballMatch $match, CandidateModelService $candidate): array
    {
        try {
            $base = $this->predictionService->predictWithDebug($match);
        } catch (Throwable $e) {
            return ['status' => 'error', 'reason' => 'feature extraction failed: ' . $e->getMessage()];
        }

        try {
            $official = $candidate->officialPredictionData(
                $base['features_candidate47'] ?? $base['features'],
                (int) $match->home_team_id,
                (int) $match->away_team_id,
                (string) $match->kickoff_at,
            );
        } catch (Throwable $e) {
            return ['status' => 'error', 'reason' => 'officialPredictionData() failed: ' . $e->getMessage()];
        }

        if ($official === null) {
            return ['status' => 'unavailable', 'reason' => 'Structural/Latent snapshot mancante o squadra non presente nello snapshot'];
        }

        return ['status' => 'ok', 'data' => $official];
    }
}
