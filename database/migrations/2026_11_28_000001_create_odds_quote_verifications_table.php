<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Last effective VERIFICATION of a stored quote (Fase 6A.4).
 *
 * odds_snapshots / goal_odds_snapshots are append-only and de-duplicated: when the provider returns the same quote again nothing is
 * written, so `fetched_at` is the time of the last CHANGE, not of the last confirmation. This table records, per (match, bookmaker,
 * market, line), the observation that was last confirmed by the provider and when. It is mutable state, strictly separate from the
 * immutable snapshots, and it is NEVER an as-of source: it only keeps the latest value, so history cannot be rebuilt from it.
 *
 *  - market: '1x2' | 'total_goals' | 'btts' | 'team_goals_home' | 'team_goals_away'
 *  - line: 0.0 for markets without a line (1X2, BTTS) so that the UNIQUE key works without NULLs
 *  - snapshot_ref: odds_snapshots.id (as text) for 1X2, goal_odds_snapshots.observation_id for GOAL
 *  - kickoff_at: kickoff of the match when verified (a verification is usable only while it equals the match's kickoff)
 * Rows are written only through OddsQuoteVerificationRecorder (monotonic upsert).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odds_quote_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->restrictOnDelete();
            $table->unsignedInteger('bookmaker_id');
            $table->string('market', 30);
            $table->decimal('line', 3, 1)->default(0);
            $table->char('snapshot_ref', 36);
            $table->dateTime('provider_updated_at')->nullable();
            $table->dateTime('kickoff_at');
            $table->dateTime('last_verified_at');
            $table->timestamps();

            $table->unique(['match_id', 'bookmaker_id', 'market', 'line'], 'oqv_match_bm_market_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odds_quote_verifications');
    }
};
