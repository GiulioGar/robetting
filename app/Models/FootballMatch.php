<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FootballMatch extends Model
{
    protected $table = 'matches';

    protected $fillable = [
        'competition_id',
        'season_id',
        'home_team_id',
        'away_team_id',
        'kickoff_at',
        'kickoff_timezone',
        'round',
        'matchday',
        'status',
        'venue_name',
        'home_score_ht',
        'away_score_ht',
        'home_score_ft',
        'away_score_ft',
        'home_score_et',
        'away_score_et',
        'home_score_penalties',
        'away_score_penalties',
        'current_home_score',
        'current_away_score',
        'live_minute',
        'live_status',
        'definitive_at',
        'events_fetched_at',
        'lineups_fetched_at',
        'lineups_last_attempt_at',
        'player_stats_fetched_at',
        'injuries_last_attempt_at',
        'injuries_fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'kickoff_at'        => 'datetime',
            'definitive_at'          => 'datetime',
            'events_fetched_at'      => 'datetime',
            'lineups_fetched_at'       => 'datetime',
            'lineups_last_attempt_at'  => 'datetime',
            'player_stats_fetched_at'  => 'datetime',
            'injuries_last_attempt_at' => 'datetime',
            'injuries_fetched_at'      => 'datetime',
        ];
    }

    /**
     * Availability anti-leakage: the injury snapshot is certified PRE-MATCH only
     * when it was confirmed strictly before kickoff (injuries_fetched_at <
     * kickoff_at). Prospective fetches only run for future kickoffs, so they
     * always satisfy this; any snapshot acquired later (e.g. a historical
     * backfill) has injuries_fetched_at >= kickoff_at and is NOT valid for
     * pre-match prediction/evaluation. No new column: provenance is derived
     * from the two existing timestamps.
     */
    /**
     * Step 150 - excludes the matches of the 39 national leagues of the batch import (api-football.national_import.league_ids) from
     * predictive windows that scan ANY competition (CORNER / SoT / FALLI / GIALLI). Descriptive code does not use it. One
     * sub-query on slugs, no extra round trip; a no-op while the config list is empty.
     */
    public function scopeNotNationalImport($query)
    {
        $slugs = \App\Services\DataSources\ApiFootball\MatchDataScope::nationalImportSlugs();

        return $slugs === []
            ? $query
            : $query->whereNotIn($query->getModel()->getTable() . '.competition_id', fn ($s) => $s->select('id')->from('competitions')->whereIn('slug', $slugs));
    }

    /** Home listing (MatchController::index and day navigation): hides the national import only while national_import.public_visibility is off. */
    public function scopeVisibleOnHome($query)
    {
        return $this->excludeCompetitionSlugs($query, \App\Services\DataSources\ApiFootball\MatchDataScope::nationalImportHiddenFromHomeSlugs());
    }

    /** Result-refresh candidates: excludes the national import only while national_import.refresh_calendar_results is off. */
    public function scopeInResultRefresh($query)
    {
        return $this->excludeCompetitionSlugs($query, \App\Services\DataSources\ApiFootball\MatchDataScope::nationalImportExcludedFromRefreshSlugs());
    }

    private function excludeCompetitionSlugs($query, array $slugs)
    {
        return $slugs === []
            ? $query
            : $query->whereNotIn($query->getModel()->getTable() . '.competition_id', fn ($s) => $s->select('id')->from('competitions')->whereIn('slug', $slugs));
    }

    public function scopeWithPreMatchInjurySnapshot($query)
    {
        return $query->whereNotNull('injuries_fetched_at')
            ->whereNotNull('kickoff_at')
            ->whereColumn('injuries_fetched_at', '<', 'kickoff_at');
    }

    /** Injury snapshot taken (any time) but NOT certifiably pre-match. */
    public function scopeWithNonPreMatchInjurySnapshot($query)
    {
        return $query->whereNotNull('injuries_fetched_at')
            ->where(function ($q) {
                $q->whereNull('kickoff_at')
                  ->orWhereColumn('injuries_fetched_at', '>=', 'kickoff_at');
            });
    }

    public function hasPreMatchInjurySnapshot(): bool
    {
        return $this->injuries_fetched_at !== null
            && $this->kickoff_at !== null
            && $this->injuries_fetched_at->lt($this->kickoff_at);
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    public function statistics(): HasMany
    {
        return $this->hasMany(MatchStatistic::class, 'match_id');
    }

    public function lineups(): HasMany
    {
        return $this->hasMany(MatchLineup::class, 'match_id');
    }

    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }
}
