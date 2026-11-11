<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\Fouls\FoulsFeatureBuilder;
use App\Services\Prediction\Fouls\FoulsModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FOULS pre-match features: same definitions as tools/scripts/fouls_experiment.py (point-in-time, missing != 0, a match contributes only with
 * BOTH teams' fouls, a real 0 is kept), and the availability rules of the inference service.
 */
class FoulsFeatureBuilderTest extends TestCase
{
    use RefreshDatabase;

    private Competition $serieA;
    private Competition $other;
    private Season $season;
    private Team $a;
    private Team $b;
    private Team $c;
    private DataSource $ds;

    protected function setUp(): void
    {
        parent::setUp();
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $this->serieA = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $this->other = Competition::create(['name' => 'Coppa', 'slug' => 'coppa-italia', 'country_id' => $country->id]);
        $this->season = Season::create(['competition_id' => $this->serieA->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->a = Team::create(['name' => 'Team A', 'slug' => 'a', 'country_id' => $country->id]);
        $this->b = Team::create(['name' => 'Team B', 'slug' => 'b', 'country_id' => $country->id]);
        $this->c = Team::create(['name' => 'Team C', 'slug' => 'c', 'country_id' => $country->id]);
        $this->ds = DataSource::create(['name' => 'API-Football', 'slug' => 'api-football', 'source_type' => 'api']);
        config(['api-football.core_leagues' => [135 => 'serie-a']]);
    }

    /** $st = [home fouls, away fouls] (null entries = missing), or null for a match without a statistics row. */
    private function played(string $at, Team $h, Team $a, ?array $st, ?Competition $comp = null, string $status = 'finished'): FootballMatch
    {
        $m = FootballMatch::create([
            'competition_id' => ($comp ?? $this->serieA)->id, 'season_id' => $this->season->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => $at, 'status' => $status, 'home_score_ft' => $status === 'finished' ? 1 : null, 'away_score_ft' => $status === 'finished' ? 0 : null,
        ]);
        if ($st !== null) {
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'home_fouls' => $st[0], 'away_fouls' => $st[1]]);
        }

        return $m;
    }

    private function target(string $at = '2026-09-01 18:00:00'): FootballMatch
    {
        return $this->played($at, $this->a, $this->b, null, null, 'scheduled');
    }

    public function test_windows_are_strictly_before_kickoff_and_fouls_suffered_are_the_opponents(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [12, 9]);     // A home: committed 12 / suffered 9
        $this->played('2026-08-08 18:00:00', $this->c, $this->a, [10, 15]);    // A away: committed 15 / suffered 10
        $this->played('2026-09-01 18:00:00', $this->a, $this->c, [30, 30]);    // same kickoff as the target: excluded
        $this->played('2026-09-10 18:00:00', $this->a, $this->c, [30, 30]);    // future: excluded
        $f = FoulsFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['h_n10']);
        $this->assertEqualsWithDelta(13.5, $f['h_ff10'], 1e-12);
        $this->assertEqualsWithDelta(9.5, $f['h_fa10'], 1e-12);
        $this->assertSame(0, $f['a_n10']);                                      // team B has no history
        $this->assertNull($f['a_ff10']);                                        // missing, never 0
        $this->assertNull($f['a_fa5']);
    }

    public function test_a_match_contributes_only_with_both_fouls_values_and_the_window_counts_matches_not_contributions(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [12, 9]);
        $this->played('2026-08-08 18:00:00', $this->a, $this->c, [14, null]);   // away fouls missing: ignored
        $this->played('2026-08-15 18:00:00', $this->a, $this->c, [null, 9]);    // home fouls missing: ignored
        $this->played('2026-08-16 18:00:00', $this->a, $this->c, null);          // no statistics row: ignored
        $this->played('2026-08-17 18:00:00', $this->a, $this->c, [8, 11]);
        $f = FoulsFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['h_n5']);                                       // 5-match window: only two contribute
        $this->assertEqualsWithDelta(10.0, $f['h_ff5'], 1e-12);
        $this->assertEqualsWithDelta(10.0, $f['h_fa5'], 1e-12);
        $this->assertSame(2, $f['h_n10']);
    }

    public function test_window_is_taken_before_filtering_missing_matches(): void
    {
        // 6 matches: the oldest has fouls, the 5 newest have none -> the 5-window is empty, the 10-window holds the single contributing match
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [12, 9]);
        foreach (range(2, 6) as $d) {
            $this->played(sprintf('2026-08-%02d 18:00:00', $d * 3), $this->a, $this->c, null);
        }
        $f = FoulsFeatureBuilder::forMatch($this->target());

        $this->assertSame(0, $f['h_n5']);
        $this->assertNull($f['h_ff5']);
        $this->assertSame(1, $f['h_n10']);
        $this->assertEqualsWithDelta(12.0, $f['h_ff10'], 1e-12);
    }

    public function test_competitions_are_mixed_and_a_real_zero_is_kept(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [0, 14], $this->other);   // cup, zero fouls: a real 0, not missing
        $this->played('2026-08-08 18:00:00', $this->c, $this->a, [10, 12]);
        $f = FoulsFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['h_n10']);                                      // any competition
        $this->assertEqualsWithDelta(6.0, $f['h_ff10'], 1e-12);                 // (0 + 12) / 2
        $this->assertEqualsWithDelta(12.0, $f['h_fa10'], 1e-12);                // (14 + 10) / 2
    }

    public function test_league_mean_uses_earlier_complete_matches_of_the_same_competition_season(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [12, 10]);
        $this->played('2026-08-08 18:00:00', $this->c, $this->b, [14, 8]);
        $this->played('2026-08-15 18:00:00', $this->a, $this->b, [9, null]);                // incomplete: ignored
        $this->played('2026-08-16 18:00:00', $this->a, $this->b, [99, 99], $this->other);   // another competition: ignored
        $f = FoulsFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['lg_n']);
        $this->assertEqualsWithDelta(13.0, $f['lg_home'], 1e-12);
        $this->assertEqualsWithDelta(9.0, $f['lg_away'], 1e-12);
        $first = FoulsFeatureBuilder::forMatch($this->target('2026-07-01 18:00:00'));
        $this->assertSame(0, $first['lg_n']);
        $this->assertNull($first['lg_home']);
    }

    public function test_builder_returns_exactly_the_artifact_features(): void
    {
        $art = json_decode((string) file_get_contents(base_path('tools/models/fouls_nb_v1.json')), true);
        $f = FoulsFeatureBuilder::forMatch($this->target());
        $this->assertCount(15, $art['features']);
        $this->assertEqualsCanonicalizing($art['features'], array_keys($f));
    }

    public function test_service_refuses_unsupported_competitions_and_matches_without_fouls_history(): void
    {
        $svc = new FoulsModelService();
        $cup = FootballMatch::create(['competition_id' => $this->other->id, 'season_id' => $this->season->id, 'home_team_id' => $this->a->id,
            'away_team_id' => $this->b->id, 'kickoff_at' => '2026-09-01 18:00:00', 'status' => 'scheduled']);
        $this->assertSame(['available' => false, 'reason' => 'competition_not_supported'], $svc->predictForMatch($cup->load('competition')));

        $r = $svc->predictForMatch($this->target()->load('competition'));
        $this->assertFalse($r['available']);
        $this->assertSame('insufficient_fouls_history', $r['reason']);
        $this->assertArrayNotHasKey('total_lines', $r);                         // no probabilities invented

        // team A has history, team B does not -> still unavailable
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [12, 9]);
        $r = $svc->predictForMatch($this->target('2026-09-02 18:00:00')->load('competition'));
        $this->assertFalse($r['available']);
    }

    public function test_service_predicts_when_both_teams_have_fouls_history(): void
    {
        foreach (range(1, 4) as $i) {
            $this->played(sprintf('2026-08-%02d 18:00:00', $i), $this->a, $this->c, [12, 10]);
            $this->played(sprintf('2026-08-%02d 20:00:00', $i), $this->b, $this->c, [11, 13]);
        }
        $r = (new FoulsModelService())->predictForMatch($this->target()->load('competition'));

        $this->assertTrue($r['available']);
        $this->assertGreaterThan(0.0, $r['mu_home']);
        $this->assertEqualsWithDelta($r['mu_home'] + $r['mu_away'], $r['expected_total'], 1e-12);
        $this->assertSame(4, $r['history']['home_team']['matches_10']);
        foreach ($r['total_lines'] as $p) {
            $this->assertEqualsWithDelta(1.0, $p['over'] + $p['under'], 1e-12);
        }
    }
}
