<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\NationalPredictionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Public 1X2 estimates of the national leagues: storage rules, home and match page, isolation from the Candidate47 markets. */
class NationalPredictionServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<Team> */
    private array $teams;
    private Country $country;
    private Competition $league;
    private Season $season;
    private FootballMatch $next;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2027-01-10 12:00:00');
        config(['national-prediction.min_training_matches' => 6, 'national-prediction.limited_history_matches' => 6]);
        $this->country = Country::create(['name' => 'Turkey', 'football_code' => 'TR']);
        [$this->league, $this->season] = $this->league('turkey-super-lig');
        $this->teams = array_map(fn ($n) => Team::create(['name' => $n, 'country_id' => $this->country->id]), ['Alfa', 'Beta', 'Gamma', 'Delta', 'Nuova']);
        $day = 0;
        foreach (array_slice($this->teams, 0, 4) as $i => $home) {
            foreach (array_slice($this->teams, 0, 4) as $j => $away) {
                if ($i !== $j) {
                    $this->match($home, $away, Carbon::parse('2026-10-01 18:00:00')->addDays($day++), 'finished', max(0, $j - $i) + 1, max(0, $i - $j));
                }
            }
        }
        $this->next = $this->match($this->teams[0], $this->teams[3], Carbon::parse('2027-01-15 17:00:00'), 'scheduled');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    /** @return array{0: Competition, 1: Season} */
    private function league(string $slug): array
    {
        $c = Competition::create(['country_id' => $this->country->id, 'name' => $slug, 'slug' => $slug, 'format' => 'league', 'is_active' => true]);

        return [$c, Season::create(['competition_id' => $c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027])];
    }

    private function match(Team $home, Team $away, Carbon $at, string $status, ?int $h = null, ?int $a = null): FootballMatch
    {
        return FootballMatch::create(['competition_id' => $this->league->id, 'season_id' => $this->season->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
            'kickoff_at' => $at, 'status' => $status, 'home_score_ft' => $h, 'away_score_ft' => $a]);
    }

    private function refresh(): array
    {
        return app(NationalPredictionService::class)->refresh(CarbonImmutable::now(), 30);
    }

    private function home(string $query = ''): string
    {
        return $this->get('/?date=2027-01-15' . $query)->assertOk()->getContent();
    }

    private function row(): Prediction
    {
        return Prediction::where('match_id', $this->next->id)->sole();
    }

    public function test_one_public_row_per_match_refreshed_at_most_once_a_day(): void
    {
        $this->assertSame(1, $this->refresh()['created']);
        $this->assertSame(1, $this->refresh()['skipped_today']);
        $first = $this->row();
        $this->assertSame([Prediction::PURPOSE_PUBLIC_LATEST, 'national_results_poisson_v1', null], [$first->purpose, $first->model_key, $first->lambda3]);
        $this->assertGreaterThan($first->probability_away, $first->probability_home);
        $this->assertEqualsWithDelta(1.0, $first->probability_home + $first->probability_draw + $first->probability_away, 1e-9);

        $this->match($this->teams[3], $this->teams[0], Carbon::parse('2027-01-11 17:00:00'), 'finished', 6, 0);
        $this->at('2027-01-12 12:00:00');
        $this->assertSame(1, $this->refresh()['updated']);
        $this->assertLessThan($first->probability_home, $this->row()->probability_home, 'the new result is learnt');
    }

    public function test_started_and_far_matches_and_other_leagues_get_nothing(): void
    {
        $this->match($this->teams[1], $this->teams[2], Carbon::parse('2027-01-10 11:00:00'), 'scheduled');   // kickoff passed, status late
        $this->match($this->teams[1], $this->teams[2], Carbon::parse('2027-04-01 17:00:00'), 'scheduled');   // beyond the horizon
        [$other, $season] = $this->league('netherlands-eredivisie');
        FootballMatch::create(['competition_id' => $other->id, 'season_id' => $season->id, 'home_team_id' => $this->teams[0]->id, 'away_team_id' => $this->teams[1]->id,
            'kickoff_at' => Carbon::parse('2027-01-15 17:00:00'), 'status' => 'scheduled']);

        $this->assertSame(1, $this->refresh()['eligible']);
        $this->assertSame(1, Prediction::count());
    }

    public function test_every_configured_league_is_a_known_national_import_and_the_core_leagues_are_never_listed(): void
    {
        $slugs = NationalPredictionService::publicSlugs();

        $this->assertCount(21, array_unique($slugs));
        $this->assertSame([], array_diff($slugs, \App\Services\DataSources\ApiFootball\MatchDataScope::nationalImportSlugs()));
        $this->assertSame([], array_intersect($slugs, (array) config('api-football.core_leagues')));
    }

    public function test_too_few_training_matches_give_no_estimate(): void
    {
        config(['national-prediction.min_training_matches' => 100]);

        $this->assertSame(1, $this->refresh()['unavailable']);
        $this->assertSame(0, Prediction::count());
    }

    public function test_home_shows_the_stored_1x2_and_no_goal_market(): void
    {
        $this->refresh();
        foreach (['', '&soglia=gg'] as $query) {
            $html = $this->home($query);
            $this->assertStringContainsString('data-testid="home-probs"', $html);
            $this->assertStringContainsString(number_format($this->row()->probability_home * 100, 0) . '%', $html);
            $this->assertStringContainsString('data-testid="home-market-na"', $html);
            $this->assertStringNotContainsString('data-testid="home-market"', $html);
            $this->assertStringNotContainsString('data-testid="home-x12-limited"', $html);
        }
    }

    public function test_match_page_shows_the_same_1x2_without_goal_markets_or_model_names(): void
    {
        $this->refresh();
        $html = $this->get(route('matches.show', $this->next, absolute: false))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="public-prediction"', $html);
        $this->assertStringContainsString(number_format($this->row()->probability_home * 100, 0) . '%', $html);
        $this->assertStringNotContainsString('national_results_poisson', $html);
        $this->assertStringNotContainsString('data-testid="goal-markets"', $html);
        $this->assertStringNotContainsString('data-testid="prediction-limited"', $html);
    }

    public function test_a_promoted_team_is_flagged_as_limited_history_on_both_pages(): void
    {
        $this->next->update(['away_team_id' => $this->teams[4]->id]);
        $this->refresh();

        $this->assertStringContainsString('data-testid="home-x12-limited"', $this->home());
        $this->get(route('matches.show', $this->next, absolute: false))->assertOk()->assertSee('data-testid="prediction-limited"', false);
    }

    public function test_the_switch_hides_everything(): void
    {
        $this->refresh();
        config(['national-prediction.public' => false]);

        $this->assertStringNotContainsString('data-testid="home-probs"', $this->home());
        $this->get(route('matches.show', $this->next, absolute: false))->assertOk()->assertDontSee('data-testid="public-prediction"', false);
        $this->assertSame(0, $this->refresh()['eligible']);
    }

    public function test_the_daily_command_generates_them(): void
    {
        $this->artisan('robetting:refresh-public-predictions', ['--days' => 30])->assertSuccessful();

        $this->assertSame('national_results_poisson_v1', $this->row()->model_key);
    }
}
