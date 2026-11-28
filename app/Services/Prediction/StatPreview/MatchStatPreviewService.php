<?php

namespace App\Services\Prediction\StatPreview;

use App\Models\FootballMatch;
use App\Models\MatchStatPreview;
use App\Services\Prediction\Corner\CornerModelService;
use App\Services\Prediction\Fouls\FoulsModelService;
use App\Services\Prediction\Sot\SotModelService;
use App\Services\Prediction\StatFamilyScope;
use App\Services\Prediction\Yellows\YellowsModelService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Persists the pre-match previews of the statistical families (corner, sot, fouls, yellows) in match_stat_previews.
 *
 * It only REUSES the existing model services (predictForMatch): no formula, artifact, feature builder or scope is touched here.
 *  - Eligibility is exactly StatFamilyScope::resolve() (five core leagues + three UEFA club competitions): national leagues never get a row.
 *  - Writes happen only while the match is still scheduled and now < kickoff; after kickoff a row is never created nor overwritten, so for
 *    live/finished matches it stays the original pre-match estimate. Nothing is generated retroactively.
 *  - One row per (match, family) (unique key, updateOrCreate); refreshed at most once per Europe/Rome day, like the 1X2 public prediction.
 *  - A family that cannot be computed is stored as 'unavailable' + reason with NULL numbers (it replaces a previous 'available' row: no stale
 *    preview is ever left looking current). No fictitious values.
 *  - Each family is isolated: an exception in one family is logged and does not stop the others nor the caller.
 */
class MatchStatPreviewService
{
    /** family => model service class */
    public const FAMILIES = [
        'corner'  => CornerModelService::class,
        'sot'     => SotModelService::class,
        'fouls'   => FoulsModelService::class,
        'yellows' => YellowsModelService::class,
    ];

    private const DISPLAY_TIMEZONE = 'Europe/Rome';

    /**
     * @return array<string, string>  family => created|updated|unavailable|skipped_today|skipped_unsupported|error  (or a single '*' key when the whole match is skipped)
     */
    public function refreshForMatch(FootballMatch $match, CarbonImmutable $now): array
    {
        if (! config('stat-previews.enabled')) {
            return ['*' => 'disabled'];
        }
        if ($match->status !== 'scheduled' || $match->kickoff_at === null || ! $now->lt($match->kickoff_at)) {
            return ['*' => 'skipped_not_prematch'];
        }
        $match->loadMissing('competition:id,slug');
        $scope = StatFamilyScope::resolve($match->competition?->slug);
        if ($scope === null) {
            return ['*' => 'skipped_unsupported'];
        }

        $existing = MatchStatPreview::where('match_id', $match->id)->get()->keyBy('family');   // one query for the four families
        $out = [];
        foreach (self::FAMILIES as $family => $serviceClass) {
            try {
                $current = $existing->get($family);
                if ($current !== null && $current->kickoff_at?->equalTo($match->kickoff_at) && $this->sameRomeDay($current->generated_at, $now)) {
                    $out[$family] = 'skipped_today';
                    continue;
                }

                $result = app($serviceClass)->predictForMatch($match);
                if (($result['reason'] ?? null) === 'competition_not_supported') {
                    $out[$family] = 'skipped_unsupported';
                    continue;
                }

                $attributes = $this->attributes($match, $now, $scope, $result);
                // The (match, family) row was already loaded above: update it, or insert (the unique key rejects a concurrent duplicate).
                $current !== null
                    ? $current->update($attributes)
                    : MatchStatPreview::create(['match_id' => $match->id, 'family' => $family] + $attributes);
                $out[$family] = ! ($result['available'] ?? false) ? 'unavailable' : ($current === null ? 'created' : 'updated');
            } catch (Throwable $e) {
                Log::warning("match_stat_previews: {$family} failed for match {$match->id}: {$e->getMessage()}");
                $out[$family] = 'error';
            }
        }

        return $out;
    }

    /**
     * ONE query for any number of matches (never per match): [match_id => [family => MatchStatPreview]].
     *
     * @param  iterable<int>  $matchIds
     * @param  list<string>|null  $families  null = all four
     * @return array<int, array<string, MatchStatPreview>>
     */
    public static function forMatches(iterable $matchIds, ?array $families = null): array
    {
        $ids = collect($matchIds)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $rows = MatchStatPreview::whereIn('match_id', $ids)
            ->when($families !== null, fn ($q) => $q->whereIn('family', $families))
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->match_id][$row->family] = $row;
        }

        return $out;
    }

    /** Configured default total line of a family (null for an unknown family). */
    public static function mainLine(string $family): ?float
    {
        $v = config("stat-previews.main_lines.{$family}");

        return $v === null ? null : (float) $v;
    }

    /**
     * @param  array<string, mixed>  $result  predictForMatch() output
     * @return array<string, mixed>
     */
    private function attributes(FootballMatch $match, CarbonImmutable $now, string $scope, array $result): array
    {
        $base = [
            'generated_at' => $now,
            'kickoff_at' => $match->kickoff_at,
            'scope' => (string) ($result['scope'] ?? $scope),
        ];

        if (! ($result['available'] ?? false)) {
            return $base + [
                'status' => MatchStatPreview::STATUS_UNAVAILABLE,
                'reason' => substr((string) ($result['reason'] ?? 'unavailable'), 0, 64),
                'model_key' => null, 'model_version' => null, 'model_status' => null,
                'mu_home' => null, 'mu_away' => null, 'expected_total' => null,
                'lines_json' => null, 'meta_json' => null,
            ];
        }

        // Corner returns its total Over/Under under over/under (by threshold); the other families under total_lines.
        $total = isset($result['total_lines'])
            ? $result['total_lines']
            : $this->zipOverUnder((array) ($result['over'] ?? []), (array) ($result['under'] ?? []));
        $meta = array_filter([
            'features' => $result['features'] ?? null,
            'history' => $result['history'] ?? null,
            'truncated_mass' => $result['truncated_mass'] ?? null,
            'mass' => $result['mass'] ?? null,
            'copula_rho' => $result['copula_rho'] ?? null,
            'n_home' => $result['n_home'] ?? null,
            'n_away' => $result['n_away'] ?? null,
        ], fn ($v) => $v !== null);

        return $base + [
            'status' => MatchStatPreview::STATUS_AVAILABLE,
            'reason' => null,
            'model_key' => $result['model_key'] ?? null,
            'model_version' => isset($result['model_version']) ? (string) $result['model_version'] : null,
            'model_status' => $result['status'] ?? null,
            'mu_home' => (float) $result['mu_home'],
            'mu_away' => (float) $result['mu_away'],
            'expected_total' => (float) $result['expected_total'],
            'lines_json' => [
                'total' => $this->normalizeLines($total),
                'home' => $this->normalizeLines((array) ($result['team_lines']['home'] ?? [])),
                'away' => $this->normalizeLines((array) ($result['team_lines']['away'] ?? [])),
            ],
            'meta_json' => $meta === [] ? null : $meta,
        ];
    }

    /** @return array<string, array{over: float, under: float}> */
    private function zipOverUnder(array $over, array $under): array
    {
        $out = [];
        foreach ($over as $line => $p) {
            $out[(string) $line] = ['over' => (float) $p, 'under' => (float) ($under[$line] ?? (1.0 - (float) $p))];
        }

        return $out;
    }

    /** @return array<string, array{over: float, under: float}> keys formatted like "9.5" */
    private function normalizeLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line => $p) {
            $out[number_format((float) $line, 1, '.', '')] = ['over' => (float) $p['over'], 'under' => (float) $p['under']];
        }

        return $out;
    }

    private function sameRomeDay(?\DateTimeInterface $generatedAt, CarbonImmutable $now): bool
    {
        return $generatedAt !== null
            && Carbon::instance($generatedAt)->copy()->setTimezone(self::DISPLAY_TIMEZONE)->isSameDay($now->copy()->setTimezone(self::DISPLAY_TIMEZONE));
    }
}
