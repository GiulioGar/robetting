<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-match previews of the experimental statistical families (corner, sot, fouls, yellows): ONE current row per (match, family),
 * written by the public prediction refresh only BEFORE kickoff and never touched afterwards (the stored row stays the original
 * pre-match estimate for live and finished matches). A family that cannot be computed is stored as status='unavailable' with
 * a reason and NULL numbers, so a stale 'available' row can never be shown as current. Nothing is derived from the home page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_stat_previews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->string('family', 16);                       // corner | sot | fouls | yellows
            $table->string('status', 16);                       // available | unavailable
            $table->string('reason', 64)->nullable();           // why unavailable (insufficient_*_history, mean_incompatible_with_n, ...)
            $table->string('scope', 24);                        // core | uefa_extended (out of the training sample)
            $table->dateTime('generated_at');                   // strictly before kickoff_at
            $table->dateTime('kickoff_at');                     // kickoff the preview was generated against
            $table->string('model_key', 64)->nullable();
            $table->string('model_version', 32)->nullable();
            $table->string('model_status', 24)->nullable();     // experimental ... (as returned by the service)
            $table->double('mu_home')->nullable();
            $table->double('mu_away')->nullable();
            $table->double('expected_total')->nullable();
            $table->json('lines_json')->nullable();             // {"total": {"9.5": {"over": p, "under": q}, ...}, "home": {...}, "away": {...}}
            $table->json('meta_json')->nullable();              // features, history/sample sizes, truncated mass, copula rho ... as returned
            $table->timestamps();

            $table->unique(['match_id', 'family']);
            $table->index('generated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_stat_previews');
    }
};
