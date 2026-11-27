<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Analytics\PreMatchFeatureAggregator;
use App\Services\Analytics\TeamEloCalculator;
use App\Services\Analytics\TeamStarterContinuityCalculator;
use App\Services\Prediction\Corner\CornerFeatureBuilder;
use App\Services\Prediction\Fouls\FoulsFeatureBuilder;
use App\Services\Prediction\Sot\SotFeatureBuilder;
use App\Services\Prediction\TeamHistoryMatchEligibility;
use App\Services\Prediction\Yellows\YellowsFeatureBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 158 - the 39 national leagues now feed the predictive windows exactly like any other competition (cups included): last 5/10 in ANY
 * competition, home/away split, finished and strictly before kickoff, NULL never counted, a window slot is a PLAYED match (not "with
 * statistics"). Team History and the Elo replay are NOT touched: they exclude the results-only scope by design (training definition).
 */
class NationalImportPredictiveInclusionTest extends TestCase
{
    use RefreshDatabase;

    private Competition $uefa;
    private Competition $national;
    private Competition $nbI;
    private Season $season;
    private Season $natSeason;
    private Team $a;
    private Team $b;
    private Team $c;
    private DataSource $ds;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'api-football.core_leagues'              => [],
            'api-football.additional_competitions'   => [3 => 'uefa-europa-league'],
            'api-football.results_only_competitions' => [271 => 'hungary-nb-i', 88 => 'netherlands-eredivisie'],
            'api-football.national_import.league_ids' => [88],
        ]);
        $country = Country::create(['name' => 'Nowhere', 'code' => 'NW']);
        $this->uefa = Competition::create(['name' => 'Europa League', 'slug' => 'uefa-europa-league', 'country_id' => $country->id]);
        $this->national = Competition::create(['name' => 'Eredivisie', 'slug' => 'netherlands-eredivisie', 'country_id' => $country->id]);
        $this->nbI = Competition::create(['name' => 'NB I', 'slug' => 'hungary-nb-i', 'country_id' => $country->id]);
        $this->season = Season::create(['competition_id' => $this->uefa->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->natSeason = Season::create(['competition_id' => $this->national->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->a = Team::create(['name' => 'Team A', 'slug' => 'a', 'country_id' => $country->id]);
        $this->b = Team::create(['name' => 'Team B', 'slug' => 'b', 'country_id' => $country->id]);
        $this->c = Team::create(['name' => 'Team C', 'slug' => 'c', 'country_id' => $country->id]);
        $this->ds = DataSource::create(['name' => 'API-Football', 'slug' => 'api-football', 'source_type' => 'api']);
    }

    private function played(string $at, Team $h, Team $a, Competition $comp, Season $season, int $k): FootballMatch
    {
        $m = FootballMatch::create([
            'competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => $at, 'status' => 'finished', 'home_score_ft' => 2, 'away_score_ft' => 1,
        ]);
        MatchStatistic::create([
            'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'stats_schema_version' => 2,
            'home_corners' => 2 + $k, 'away_corners' => 9 - $k, 'home_shots_on_target' => 3 + $k, 'away_shots_on_target' => 8 - $k,
            'home_shots' => 10 + $k, 'away_shots' => 12 - $k,
            'home_fouls' => 10 + $k, 'away_fouls' => 20 - $k, 'home_yellow_cards' => 1 + $k, 'away_yellow_cards' => 4 - ($k % 3),
        ]);

        return $m;
    }

    private function nationalWithoutStats(string $at, Team $h, Team $a): FootballMatch
    {
        return FootballMatch::create(['competition_id' => $this->national->id, 'season_id' => $this->natSeason->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => $at, 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 0]);
    }

    private function target(): FootballMatch
    {
        return FootballMatch::create([
            'competition_id' => $this->uefa->id, 'season_id' => $this->season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => '2026-10-01 18:00:00', 'status' => 'scheduled',
        ]);
    }

    private function seedUefaHistory(): void
    {
        $this->played('2026-08-05 18:00:00', $this->a, $this->c, $this->uefa, $this->season, 1);
        $this->played('2026-08-12 18:00:00', $this->c, $this->a, $this->uefa, $this->season, 2);
        $this->played('2026-08-19 18:00:00', $this->b, $this->c, $this->uefa, $this->season, 3);
        $this->played('2026-08-26 18:00:00', $this->c, $this->b, $this->uefa, $this->season, 4);
    }

    /** @return array<string,array<string,mixed>> */
    private function families(FootballMatch $t): array
    {
        return ['corner' => CornerFeatureBuilder::forMatch($t), 'sot' => SotFeatureBuilder::forMatch($t), 'fouls' => FoulsFeatureBuilder::forMatch($t), 'yellows' => YellowsFeatureBuilder::forMatch($t)];
    }

    public function test_national_matches_enter_the_windows_of_every_family(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $before = $this->families($target);

        $this->played('2026-09-10 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 3);   // team A at home: corners 5 for / 6 against

        $after = $this->families($target);
        foreach ($before as $family => $b) {
            $this->assertNotEquals($b, $after[$family], "$family: the national match is part of the window");
        }
        $this->assertSame($before['corner']['h_n10'] + 1, $after['corner']['h_n10']);
        $this->assertSame($before['corner']['a_n10'], $after['corner']['a_n10'], 'team B did not play it');
        // the formula is unchanged: plain mean over the window matches with data
        $expectedFor = ($before['corner']['h_for10'] * $before['corner']['h_n10'] + 5) / ($before['corner']['h_n10'] + 1);
        $this->assertEqualsWithDelta($expectedFor, $after['corner']['h_for10'], 1e-9);
    }

    public function test_null_statistics_take_a_window_slot_but_are_never_an_observation(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $before = CornerFeatureBuilder::forMatch($target);

        $this->nationalWithoutStats('2026-09-10 18:00:00', $this->a, $this->c);                       // no statistics row at all
        $nullRow = $this->nationalWithoutStats('2026-09-12 18:00:00', $this->c, $this->a);             // row present, corners NULL
        MatchStatistic::create(['match_id' => $nullRow->id, 'data_source_id' => $this->ds->id, 'stats_schema_version' => 2, 'home_fouls' => 9, 'away_fouls' => 8]);
        $after = CornerFeatureBuilder::forMatch($target);

        $this->assertSame($before['h_n10'], $after['h_n10'], 'matches without corner data are not valid observations');
        $this->assertEqualsWithDelta($before['h_for10'], $after['h_for10'], 1e-9, 'and never a zero in the average');
        // the window is the last 5 PLAYED matches: 2 empty national slots + the 3 most recent UEFA ones of team A (only 2 exist) -> n5 = 2
        $this->assertSame(2, $after['h_n5']);
        $this->assertSame(2, $before['h_n5'], 'A has only 2 UEFA matches: same count, but now sitting inside a window with empty slots');
    }

    public function test_empty_slots_push_old_matches_out_of_the_window(): void
    {
        $this->seedUefaHistory();
        for ($i = 0; $i < 5; $i++) {   // five more recent national matches without any statistics
            $this->nationalWithoutStats(Carbon::parse('2026-09-01 18:00:00')->addDays($i)->toDateTimeString(), $this->a, $this->c);
        }
        $target = $this->target();
        $f = CornerFeatureBuilder::forMatch($target);

        $this->assertSame(0, $f['h_n5'], 'last 5 played = the 5 empty national matches: no valid observation (window is not "last with statistics")');
        $this->assertNull($f['h_for5']);
        $this->assertSame(2, $f['h_n10'], 'the 10-window still reaches the UEFA matches');
    }

    public function test_only_finished_matches_strictly_before_kickoff_are_selected_and_each_counts_once(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $before = CornerFeatureBuilder::forMatch($target);

        $this->played('2026-10-01 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 2);   // same instant as the target: not "before"
        $this->played('2026-10-05 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 2);   // after
        $future = $this->played('2026-09-20 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 2);
        $future->update(['status' => 'scheduled']);                                                         // not finished
        $this->assertEquals($before, CornerFeatureBuilder::forMatch($target));

        $one = $this->played('2026-09-25 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 2);
        $this->assertSame($before['h_n10'] + 1, CornerFeatureBuilder::forMatch($target)['h_n10'], 'one match = one observation');
        $this->assertSame(1, MatchStatistic::where('match_id', $one->id)->count());
    }

    public function test_hungary_nb_i_and_the_national_leagues_follow_the_same_rule(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $before = CornerFeatureBuilder::forMatch($target);
        $nbSeason = Season::create(['competition_id' => $this->nbI->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);

        $this->played('2026-09-20 18:00:00', $this->a, $this->c, $this->nbI, $nbSeason, 1);
        $this->assertSame($before['h_n10'] + 1, CornerFeatureBuilder::forMatch($target)['h_n10']);
        $this->played('2026-09-21 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 1);
        $this->assertSame($before['h_n10'] + 2, CornerFeatureBuilder::forMatch($target)['h_n10']);
    }

    public function test_team_history_and_elo_still_exclude_the_results_only_scope(): void
    {
        $this->seedUefaHistory();
        $kickoff = Carbon::parse('2026-10-01 18:00:00');
        $th = TeamHistoryMatchEligibility::matchesBefore($this->a->id, $kickoff)->pluck('id')->all();
        $elo = TeamEloCalculator::calculateRatingsBefore($kickoff);

        for ($i = 0; $i < 5; $i++) {
            $this->played(Carbon::parse('2026-09-01 18:00:00')->addDays($i)->toDateTimeString(), $this->a, $this->c, $this->national, $this->natSeason, $i);
        }

        $this->assertSame($th, TeamHistoryMatchEligibility::matchesBefore($this->a->id, $kickoff)->pluck('id')->all());
        $this->assertEquals($elo, TeamEloCalculator::calculateRatingsBefore($kickoff));
    }

    public function test_goal_calendar_recent_all_window_and_lineup_features_now_see_the_national_import(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $nat = $this->played('2026-09-25 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 1);

        foreach (['loadScheduleHistory', 'loadAllDefinitiveBefore'] as $method) {
            $r = new \ReflectionMethod(PreMatchFeatureAggregator::class, $method);
            $r->setAccessible(true);
            $this->assertContains($nat->id, $r->invoke(null, $target, $this->a->id)->pluck('id')->all(), "$method counts the national match like any other");
        }

        $playerId = DB::table('players')->insertGetId(['name' => 'P', 'created_at' => now(), 'updated_at' => now()]);
        foreach (FootballMatch::where('home_team_id', $this->a->id)->orWhere('away_team_id', $this->a->id)->pluck('id') as $mid) {
            DB::table('match_player_statistics')->insert(['match_id' => $mid, 'player_id' => $playerId, 'team_id' => $this->a->id, 'data_source_id' => $this->ds->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $considered = TeamStarterContinuityCalculator::calculateForMatch($target, $this->a->id)['matches_considered'];
        $this->assertGreaterThanOrEqual(3, $considered, 'UEFA matches of A and the national one are all considered by default');
        $this->assertSame($considered, TeamStarterContinuityCalculator::calculateForMatch($target, $this->a->id, false)['matches_considered']);
    }
}
