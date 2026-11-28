<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pre-match preview of one statistical family for one match (see the migration for the persistence contract).
 * Read it in bulk with App\Services\Prediction\StatPreview\MatchStatPreviewService::forMatches(), never per match.
 */
class MatchStatPreview extends Model
{
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_UNAVAILABLE = 'unavailable';

    /** A scheduled match whose preview is older than this is stale and must not be presented as current. */
    public const STALE_AFTER_HOURS = 36;

    protected $table = 'match_stat_previews';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
            'kickoff_at' => 'datetime',
            'mu_home' => 'float',
            'mu_away' => 'float',
            'expected_total' => 'float',
            'lines_json' => 'array',
            'meta_json' => 'array',
        ];
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'match_id');
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_AVAILABLE;
    }

    /** True when the preview was generated for an earlier kickoff than the match's current one (the match was moved). */
    public function isForDifferentKickoff(?CarbonInterface $currentKickoff): bool
    {
        return $currentKickoff === null || $this->kickoff_at === null || ! $this->kickoff_at->equalTo($currentKickoff);
    }

    /** Stale = old for a match that has not kicked off yet. Frozen (live/finished) previews are never "stale": they are the original pre-match estimate. */
    public function isStale(CarbonInterface $now, bool $matchStarted): bool
    {
        return ! $matchStarted && $this->generated_at !== null && $this->generated_at->lt($now->copy()->subHours(self::STALE_AFTER_HOURS));
    }

    /** @return array{line: float, over: float, under: float}|null  total-goals style Over/Under of one line, null when unavailable or the line is not stored */
    public function totalLine(float $line): ?array
    {
        $key = number_format($line, 1, '.', '');
        $p = $this->isAvailable() ? ($this->lines_json['total'][$key] ?? null) : null;

        return $p === null ? null : ['line' => $line, 'over' => (float) $p['over'], 'under' => (float) $p['under']];
    }
}
