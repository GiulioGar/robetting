<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\CompetitionExternalId;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\Season;
use App\Models\SeasonExternalId;
use App\Models\Team;
use App\Services\DataSources\ApiFootball\ApiFootballFixtureSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballResultRefreshService;
use App\Services\Prediction\PublicMatchPredictionService;
use Carbon\Carbon;
use Database\Seeders\ApiFootballDataSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Step 152 - the 39 national leagues of the batch import are descriptive data: they must not appear on the home, must not be picked up by
 * the serve loops (result refresh, calendar refresh) and must not get a public prediction. Competitions present before the import
 * (including Hungary NB I) keep their previous visibility.
 */
class NationalImportPublicSurfaceTest extends TestCase
{
    use RefreshDatabase;

    private Competition $national;
    private Competition $serieA;
    private Competition $nbI;
    private Season $natSeason;
    private Season $serieSeason;
    private Season $nbSeason;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApiFootballDataSourceSeeder::class);
        Http::fake();
        config([
            'api-football.core_leagues'              => [135 => 'serie-a'],
            'api-football.additional_competitions'   => [],
            'api-football.results_only_competitions' => [271 => 'hungary-nb-i', 144 => 'belgium-jupiler-pro-league'],
            'api-football.national_import.league_ids' => [144],
        ]);
        $country = Country::create(['name' => 'Belgium', 'football_code' => 'BE']);
        $this->national = Competition::create(['country_id' => $country->id, 'name' => 'Jupiler Pro League', 'slug' => 'belgium-jupiler-pro-league', 'format' => 'league', 'is_active' => true]);
        $this->serieA = Competition::create(['country_id' => $country->id, 'name' => 'Serie A', 'slug' => 'serie-a', 'format' => 'league', 'is_active' => true]);
        $this->nbI = Competition::create(['country_id' => $country->id, 'name' => 'NB I', 'slug' => 'hungary-nb-i', 'format' => 'league', 'is_active' => true]);
        $mk = fn (Competition $c) => Season::create(['competition_id' => $c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->natSeason = $mk($this->national);
        $this->serieSeason = $mk($this->serieA);
        $this->nbSeason = $mk($this->nbI);
        $this->a = Team::create(['name' => 'Team A', 'country_id' => $country->id]);
        $this->b = Team::create(['name' => 'Team B', 'country_id' => $country->id]);
    }

    private function match(Competition $c, Season $s, string $at, string $status = 'scheduled'): FootballMatch
    {
        return FootballMatch::create(['competition_id' => $c->id, 'season_id' => $s->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => $status]);
    }

    public function test_home_hides_the_national_import_but_keeps_previous_competitions(): void
    {
        $this->match($this->national, $this->natSeason, '2026-11-21 18:00:00');
        $this->match($this->serieA, $this->serieSeason, '2026-11-21 20:45:00');
        $this->match($this->nbI, $this->nbSeason, '2026-11-21 19:00:00');

        $html = $this->get(route('home', ['date' => '2026-11-21']))->assertOk()->getContent();

        $this->assertStringNotContainsString('belgium-jupiler-pro-league', $html);
        $this->assertStringNotContainsString('Jupiler Pro League', $html);
        $this->assertStringContainsString('data-competition="serie-a"', $html);
        $this->assertStringContainsString('data-competition="hungary-nb-i"', $html, 'NB I was visible before the national import and stays so');
    }

    public function test_empty_day_navigation_ignores_national_import_days(): void
    {
        $this->match($this->national, $this->natSeason, '2026-11-25 18:00:00');

        $html = $this->get(route('home', ['date' => '2026-11-21']))->assertOk()->getContent();

        // the weekly calendar legitimately lists every day of its window: the "nearest days with matches" block is what must ignore the import
        $nearest = substr($html, strpos($html, 'data-testid="home-empty"'));
        $this->assertStringNotContainsString('2026-11-25', $nearest, 'the only upcoming day belongs to the national import: no link to it');
    }

    public function test_result_refresh_never_selects_national_import_matches(): void
    {
        $nat = $this->match($this->national, $this->natSeason, '2026-01-10 18:00:00');   // past kickoff, still scheduled
        $ser = $this->match($this->serieA, $this->serieSeason, '2026-01-10 18:00:00');

        $m = new \ReflectionMethod(ApiFootballResultRefreshService::class, 'findCandidateMatchIds');
        $m->setAccessible(true);
        $ids = $m->invoke(app(ApiFootballResultRefreshService::class), false)->all();

        $this->assertContains($ser->id, $ids);
        $this->assertNotContains($nat->id, $ids);
    }

    public function test_automatic_calendar_refresh_skips_national_import_competitions(): void
    {
        config(['api-football.api_key' => 'test-key']);
        $ds = DataSource::where('slug', 'api-football')->firstOrFail();
        foreach ([[$this->national, $this->natSeason, '144'], [$this->serieA, $this->serieSeason, '135']] as [$c, $s, $ext]) {
            CompetitionExternalId::create(['competition_id' => $c->id, 'data_source_id' => $ds->id, 'external_id' => $ext, 'external_name' => $c->name]);
            SeasonExternalId::create(['competition_id' => $c->id, 'season_id' => $s->id, 'data_source_id' => $ds->id, 'external_id' => '2026', 'external_name' => '2026']);
        }
        Http::fake(['*' => Http::response(['errors' => [], 'results' => 0, 'paging' => ['current' => 1, 'total' => 1], 'response' => []], 200)]);

        app(ApiFootballFixtureSyncService::class)->syncAllCompetitions(2026, ApiFootballFixtureSyncService::MODE_REFRESH);

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'league=135'));
    }

    public function test_no_public_prediction_for_national_import_matches(): void
    {
        $nat = $this->match($this->national, $this->natSeason, '2099-01-10 18:00:00');

        $this->assertNull(app(PublicMatchPredictionService::class)->predict($nat->load('competition')));
        $this->assertNull(app(PublicMatchPredictionService::class)->predict($nat->load('competition'), true));
    }
}
