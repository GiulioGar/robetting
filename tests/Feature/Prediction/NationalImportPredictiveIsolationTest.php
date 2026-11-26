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
use App\Services\Analytics\TeamAgeProfileCalculator;
use App\Services\Analytics\TeamEloCalculator;
use App\Services\Analytics\TeamStarterContinuityCalculator;
use App\Services\Prediction\Corner\CornerFeatureBuilder;
use App\Services\Prediction\Fouls\FoulsFeatureBuilder;
use App\Services\Prediction\Sot\SotFeatureBuilder;
use App\Services\Prediction\TeamHistoryMatchEligibility;
use App\Services\Prediction\Yellows\YellowsFeatureBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Step 150 - importing the 39 national leagues (results_only + scope UNKNOWN) must not move ANY predictive input that existed before:
 * CORNER / SoT / FALLI / GIALLI windows (which scan ANY competition) exclude them explicitly; Team History and the Elo replay already
 * exclude them by scope. Competitions imported earlier (Hungary NB I) keep their previous behaviour.
 */
class NationalImportPredictiveIsolationTest extends TestCase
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
            'api-football.core_leagues'            => [],
            'api-football.additional_competitions' => [3 => 'uefa-europa-league'],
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
            'home_fouls' => 10 + $k, 'away_fouls' => 20 - $k, 'home_yellow_cards' => 1 + $k, 'away_yellow_cards' => 4 - ($k % 3),
        ]);

        return $m;
    }

    private function target(): FootballMatch
    {
        return FootballMatch::create([
            'competition_id' => $this->uefa->id, 'season_id' => $this->season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => '2026-10-01 18:00:00', 'status' => 'scheduled',
        ]);
    }

    /** @return array<string,mixed> every predictive input of the sample, in one comparable array */
    private function inputs(FootballMatch $target): array
    {
        $kickoff = Carbon::parse('2026-10-01 18:00:00');

        return [
            'corner'  => CornerFeatureBuilder::forMatch($target),
            'sot'     => SotFeatureBuilder::forMatch($target),
            'fouls'   => FoulsFeatureBuilder::forMatch($target),
            'yellows' => YellowsFeatureBuilder::forMatch($target),
            'team_history_a' => TeamHistoryMatchEligibility::matchesBefore($this->a->id, $kickoff)->pluck('id')->all(),
            'team_history_b' => TeamHistoryMatchEligibility::matchesBefore($this->b->id, $kickoff)->pluck('id')->all(),
            'elo'     => TeamEloCalculator::calculateRatingsBefore($kickoff),
        ];
    }

    private function seedUefaHistory(): void
    {
        $this->played('2026-08-05 18:00:00', $this->a, $this->c, $this->uefa, $this->season, 1);
        $this->played('2026-08-12 18:00:00', $this->c, $this->a, $this->uefa, $this->season, 2);
        $this->played('2026-08-19 18:00:00', $this->b, $this->c, $this->uefa, $this->season, 3);
        $this->played('2026-08-26 18:00:00', $this->c, $this->b, $this->uefa, $this->season, 4);
    }

    public function test_national_import_matches_do_not_change_any_predictive_input(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $before = $this->inputs($target);
        $this->assertGreaterThan(0, $before['corner']['h_n10'], 'the sample really has a window to protect');

        // 30 national matches with full statistics, MORE RECENT than the UEFA ones, so they would occupy the last-N windows
        for ($i = 0; $i < 15; $i++) {
            $this->played(Carbon::parse('2026-09-01 18:00:00')->addDays($i)->toDateTimeString(), $this->a, $this->c, $this->national, $this->natSeason, $i % 5);
            $this->played(Carbon::parse('2026-09-01 20:00:00')->addDays($i)->toDateTimeString(), $this->c, $this->b, $this->national, $this->natSeason, ($i + 2) % 5);
        }

        $this->assertEquals($before, $this->inputs($target));
    }

    public function test_previously_imported_results_only_competitions_keep_their_behaviour(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $before = CornerFeatureBuilder::forMatch($target);
        $nbSeason = Season::create(['competition_id' => $this->nbI->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);

        $this->played('2026-09-20 18:00:00', $this->a, $this->c, $this->nbI, $nbSeason, 1);

        // NB I is NOT in national_import.league_ids: it was visible to the windows before this step and must stay so (unchanged behaviour).
        $this->assertNotEquals($before, CornerFeatureBuilder::forMatch($target));
    }

    public function test_the_exclusion_is_limited_to_the_configured_leagues(): void
    {
        $this->seedUefaHistory();
        config(['api-football.national_import.league_ids' => []]);
        $target = $this->target();
        $before = CornerFeatureBuilder::forMatch($target);

        $this->played('2026-09-20 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 1);

        $this->assertNotEquals($before, CornerFeatureBuilder::forMatch($target), 'with the league unlisted the scope is not excluded (proves the rule is explicit)');
    }

    public function test_goal_inputs_schedule_history_recent_all_window_and_lineup_features_ignore_the_national_import(): void
    {
        $this->seedUefaHistory();
        $target = $this->target();
        $nat = $this->played('2026-09-25 18:00:00', $this->a, $this->c, $this->national, $this->natSeason, 1);
        $nbSeason = Season::create(['competition_id' => $this->nbI->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $nb = $this->played('2026-09-26 18:00:00', $this->a, $this->c, $this->nbI, $nbSeason, 2);

        $private = function (string $method) use ($target) {
            $r = new \ReflectionMethod(PreMatchFeatureAggregator::class, $method);
            $r->setAccessible(true);

            return $r->invoke(null, $target, $this->a->id)->pluck('id')->all();
        };

        foreach (['loadScheduleHistory', 'loadAllDefinitiveBefore'] as $method) {
            $ids = $private($method);
            $this->assertNotContains($nat->id, $ids, "$method must not see the national import");
            $this->assertContains($nb->id, $ids, "$method keeps Hungary NB I exactly as before");
        }

        // lineup-based model features (core_continuity_*, core_age_profile_*): excluded for the model, kept for the match page
        $playerId = \DB::table('players')->insertGetId(['name' => 'P', 'created_at' => now(), 'updated_at' => now()]);
        foreach (FootballMatch::where("home_team_id", $this->a->id)->orWhere("away_team_id", $this->a->id)->pluck("id") as $mid) {
            \DB::table('match_player_statistics')->insert(['match_id' => $mid, 'player_id' => $playerId, 'team_id' => $this->a->id, 'data_source_id' => $this->ds->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $forModel = TeamStarterContinuityCalculator::calculateForMatch($target, $this->a->id, true)['matches_considered'];
        $forPage  = TeamStarterContinuityCalculator::calculateForMatch($target, $this->a->id)['matches_considered'];
        $this->assertSame($forPage - 1, $forModel, 'exactly the national-import match is dropped for the model (NB I stays)');
    }
}
