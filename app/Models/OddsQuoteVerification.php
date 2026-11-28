<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Last effective verification of a stored quote (see the odds_quote_verifications migration).
 * Mutable state, separate from the append-only snapshots. Written ONLY by App\Services\Odds\OddsQuoteVerificationRecorder
 * (monotonic upsert); never an as-of source and never read by models, comparators or backtests.
 */
class OddsQuoteVerification extends Model
{
    protected $table = 'odds_quote_verifications';

    protected $fillable = [
        'match_id',
        'bookmaker_id',
        'market',
        'line',
        'snapshot_ref',
        'provider_updated_at',
        'kickoff_at',
        'last_verified_at',
    ];

    protected function casts(): array
    {
        return [
            'line'                => 'float',
            'provider_updated_at' => 'datetime',
            'kickoff_at'          => 'datetime',
            'last_verified_at'    => 'datetime',
        ];
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'match_id');
    }
}
