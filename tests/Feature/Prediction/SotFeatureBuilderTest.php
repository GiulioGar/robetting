<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\Sot\SotFeatureBuilder;
use App\Services\Prediction\Sot\SotModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SoT pre-match features: same definitions as tools/scripts/sot_experiment.py (point-in-time, missing != 0, a match contributes only with
 * BOTH teams' SoT and BOTH teams' total shots), and the availability rules of the inference service.
 */
class SotFeatureBuilderTest extends TestCase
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

    /** $st = [home SoT, away SoT, home shots, away shots] (null entries = missing), or null for a match without a statistics row. */
    private function played(string $at, Team $h, Team $a, ?array $st, ?Competition $comp = null, string $status = 'finished'): FootballMatch
    {
        $m = FootballMatch::create([
            'competition_id' => ($comp ?? $this->serieA)->id, 'season_id' => $this->season->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => $at, 'status' => $status, 'home_score_ft' => $status === 'finished' ? 1 : null, 'away_score_ft' => $status === 'finished' ? 0 : null,
        ]);
        if ($st !== null) {
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'home_shots_on_target' => $st[0], 'away_shots_on_target' => $st[1],
                'home_shots' => $st[2], 'away_shots' => $st[3]]);
        }

        return $m;
    }

    private function target(string $at = '2026-09-01 18:00:00'): FootballMatch
    {
        return $this->played($at, $this->a, $this->b, null, null, 'scheduled');
    }

    public function test_windows_are_strictly_before_kickoff_from_the_teams_point_of_view(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [6, 3, 15, 9]);     // A home: SoT for 6 / against 3, shots for 15 / against 9
        $this->played('2026-08-08 18:00:00', $this->c, $this->a, [4, 7, 10, 13]);    // A away: SoT for 7 / against 4, shots for 13 / against 10
        $this->played('2026-09-01 18:00:00', $this->a, $this->c, [20, 20, 40, 40]);  // same kickoff as the target: excluded
        $this->played('2026-09-10 18:00:00', $this->a, $this->c, [20, 20, 40, 40]);  // future: excluded
        $f = SotFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['h_n10']);
        $this->assertEqualsWithDelta(6.5, $f['h_tf10'], 1e-12);
        $this->assertEqualsWithDelta(3.5, $f['h_ta10'], 1e-12);
        $this->assertEqualsWithDelta(14.0, $f['h_sf10'], 1e-12);
        $this->assertEqualsWithDelta(9.5, $f['h_sa10'], 1e-12);
        $this->assertSame(1, $f['h_vn']);                                           // venue = the home match only
        $this->assertEqualsWithDelta(6.0, $f['h_vtf'], 1e-12);
        $this->assertSame(0, $f['a_n10']);                                          // team B has no history
        $this->assertNull($f['a_tf10']);                                            // missing, never 0
        $this->assertNull($f['a_vtf']);
    }

    public function test_a_match_contributes_only_with_all_four_numbers(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [6, 3, 15, 9]);
        $this->played('2026-08-08 18:00:00', $this->a, $this->c, [9, 1, null, 9]);   // home shots missing: the whole match is ignored
        $this->played('2026-08-15 18:00:00', $this->a, $this->c, [9, null, 12, 9]);  // away SoT missing: ignored
        $this->played('2026-08-16 18:00:00', $this->a, $this->c, null);               // no statistics row: ignored
        $this->played('2026-08-17 18:00:00', $this->a, $this->c, [4, 5, 11, 7]);
        $f = SotFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['h_n5']);                                           // 5-match window: only two contribute
        $this->assertEqualsWithDelta(5.0, $f['h_tf5'], 1e-12);
        $this->assertEqualsWithDelta(13.0, $f['h_sf5'], 1e-12);
        $this->assertSame(2, $f['h_n10']);
    }

    public function test_competitions_are_mixed_and_a_real_zero_is_kept(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [0, 2, 3, 8], $this->other);   // A home, cup, zero SoT: a real 0, not missing
        $this->played('2026-08-08 18:00:00', $this->c, $this->a, [4, 6, 10, 12]);               // A away
        $f = SotFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['h_n10']);                                          // any competition
        $this->assertSame(1, $f['h_vn']);                                           // only the home match
        $this->assertEqualsWithDelta(0.0, $f['h_vtf'], 1e-12);
        $this->assertEqualsWithDelta(3.0, $f['h_tf10'], 1e-12);
    }

    public function test_league_mean_uses_earlier_complete_matches_of_the_same_competition_season(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [6, 4, 14, 10]);
        $this->played('2026-08-08 18:00:00', $this->c, $this->b, [4, 2, 9, 8]);
        $this->played('2026-08-15 18:00:00', $this->a, $this->b, [9, null, 12, 9]);              // incomplete: ignored
        $this->played('2026-08-16 18:00:00', $this->a, $this->b, [99, 99, 99, 99], $this->other); // another competition: ignored
        $f = SotFeatureBuilder::forMatch($this->target());

        $this->assertSame(2, $f['lg_n']);
        $this->assertEqualsWithDelta(5.0, $f['lg_home'], 1e-12);
        $this->assertEqualsWithDelta(3.0, $f['lg_away'], 1e-12);
        $first = SotFeatureBuilder::forMatch($this->target('2026-07-01 18:00:00'));
        $this->assertSame(0, $first['lg_n']);
        $this->assertNull($first['lg_home']);
    }

    public function test_builder_returns_exactly_the_artifact_features(): void
    {
        $art = json_decode((string) file_get_contents(base_path('tools/models/sot_nb_v1.json')), true);
        $f = SotFeatureBuilder::forMatch($this->target());
        $this->assertCount(29, $art['features']);
        $this->assertEqualsCanonicalizing($art['features'], array_keys($f));
    }

    public function test_service_refuses_unsupported_competitions_and_matches_without_sot_history(): void
    {
        $svc = new SotModelService();
        $cup = FootballMatch::create(['competition_id' => $this->other->id, 'season_id' => $this->season->id, 'home_team_id' => $this->a->id,
            'away_team_id' => $this->b->id, 'kickoff_at' => '2026-09-01 18:00:00', 'status' => 'scheduled']);
        $this->assertSame(['available' => false, 'reason' => 'competition_not_supported'], $svc->predictForMatch($cup->load('competition')));

        $r = $svc->predictForMatch($this->target()->load('competition'));
        $this->assertFalse($r['available']);
        $this->assertSame('insufficient_sot_history', $r['reason']);
        $this->assertArrayNotHasKey('total_lines', $r);                             // no probabilities invented

        // team A has history, team B does not -> still unavailable
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [6, 3, 15, 9]);
        $r = $svc->predictForMatch($this->target('2026-09-02 18:00:00')->load('competition'));
        $this->assertFalse($r['available']);
    }

    public function test_service_predicts_when_both_teams_have_sot_history(): void
    {
        foreach (range(1, 4) as $i) {
            $this->played(sprintf('2026-08-%02d 18:00:00', $i), $this->a, $this->c, [5, 3, 13, 9]);
            $this->played(sprintf('2026-08-%02d 20:00:00', $i), $this->b, $this->c, [4, 4, 11, 10]);
        }
        $r = (new SotModelService())->predictForMatch($this->target()->load('competition'));

        $this->assertTrue($r['available']);
        $this->assertGreaterThan(0.0, $r['mu_home']);
        $this->assertEqualsWithDelta($r['mu_home'] + $r['mu_away'], $r['expected_total'], 1e-12);
        foreach ($r['total_lines'] as $p) {
            $this->assertEqualsWithDelta(1.0, $p['over'] + $p['under'], 1e-12);
        }
    }
}
