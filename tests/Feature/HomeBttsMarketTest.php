<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\GoalMarketProbabilityCalculator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Home GOAL "G/G" option (?soglia=gg): selector chip after the Over/Under lines, GG / NG probabilities from the stored lambdas, finished cards unchanged. */
class HomeBttsMarketTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-21';

    private Country $country;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->a = Team::create(['name' => 'Napoli', 'country_id' => $this->country->id]);
        $this->b = Team::create(['name' => 'Frosinone', 'country_id' => $this->country->id]);
    }

    private function match(string $status = 'scheduled', ?int $hg = null, ?int $ag = null): FootballMatch
    {
        $comp = Competition::where('slug', 'serie-a')->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => 'Serie A', 'slug' => 'serie-a', 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse(self::DAY . ' 18:00:00', 'Europe/Rome')->utc(), 'status' => $status, 'home_score_ft' => $hg, 'away_score_ft' => $ag]);
    }

    private function prediction(FootballMatch $m, array $o = []): Prediction
    {
        return Prediction::create(array_merge([
            'match_id' => $m->id, 'model_key' => 'candidate47_structural_log', 'purpose' => Prediction::PURPOSE_PUBLIC_LATEST, 'model_version' => '1.0.0',
            'feature_set_version' => 'core_v1', 'generated_at' => $m->kickoff_at->copy()->subHour(), 'kickoff_at' => $m->kickoff_at,
            'lambda_home' => 1.5, 'lambda_away' => 1.1, 'lambda3' => 0.1, 'probability_home' => 0.50, 'probability_draw' => 0.30, 'probability_away' => 0.20,
            'features_json' => ['a' => 1.0],
        ], $o));
    }

    private function html(array $q = []): string
    {
        return $this->get(route('home', ['date' => self::DAY] + $q, absolute: false))->assertOk()->getContent();
    }

    private function card(string $html, FootballMatch $m): string
    {
        $from = strpos($html, 'href="' . route('matches.show', $m) . '"');
        $this->assertNotFalse($from, 'card present');

        return substr($html, $from, strpos($html, '</a>', $from) - $from);
    }

    private function selector(string $html): string
    {
        $from = strpos($html, 'data-testid="home-market-selector"');

        return substr($html, $from, strpos($html, '</section>', $from) - $from);
    }

    public function test_goal_selector_offers_g_g_after_the_lines_and_marks_it_active(): void
    {
        $plain = $this->selector($this->html());
        $this->assertMatchesRegularExpression('~data-line-option="4\.5"[^>]*>4\.5</a>\s*<a class="rb-mk__chip rb-mk__chip--gg" href="[^"]*soglia=gg[^"]*" data-line-option="gg"~', $plain);
        $this->assertStringContainsString('date=' . self::DAY, $plain);

        $gg = $this->selector($this->html(['soglia' => 'gg']));
        $this->assertStringContainsString('rb-mk__chip rb-mk__chip--gg is-active', $gg);
        $this->assertStringNotContainsString('rb-mk__chip is-active', $gg, 'no Over/Under line is active at the same time');
    }

    public function test_statistical_markets_have_no_g_g_and_ignore_the_parameter(): void
    {
        $html = $this->selector($this->html(['mercato' => 'corner', 'soglia' => 'gg']));

        $this->assertStringNotContainsString('data-line-option="gg"', $html);
        $this->assertStringContainsString('rb-mk__chip is-active', $html, 'falls back to the default corner line');
    }

    public function test_scheduled_card_shows_gg_and_ng_from_the_stored_lambdas(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $btts = GoalMarketProbabilityCalculator::calculate(1.5, 1.1, GoalMarketProbabilityCalculator::effectiveLambda3(1.5, 1.1, 0.1))['btts'];

        $html = $this->html(['soglia' => 'gg']);
        $card = $this->card($html, $m);

        $this->assertStringContainsString('<span class="rb-cols__label">G/G</span>', $html);
        $this->assertStringContainsString('<span class="rb-panel__label">G/G</span>', $card);
        $this->assertStringContainsString('<span class="rb-opt__l">GG</span><span class="rb-opt__v">' . number_format($btts['yes'] * 100, 0) . '%</span>', $card);
        $this->assertStringContainsString('<span class="rb-opt__l">NG</span><span class="rb-opt__v">' . number_format($btts['no'] * 100, 0) . '%</span>', $card);
        $this->assertStringNotContainsString('rb-opt__l">Over', $card);
        $topSide = $btts['yes'] >= $btts['no'] ? 'GG' : 'NG';
        $this->assertStringContainsString('rb-opt rb-opt--top"><span class="rb-opt__l">' . $topSide . '</span>', $card);
    }

    public function test_finished_card_keeps_outcome_btts_and_u_o_at_the_default_line(): void
    {
        $m = $this->match('finished', 2, 0);

        $card = $this->card($this->html(['soglia' => 'gg']), $m);

        $this->assertStringContainsString('<b data-testid="home-final-btts">No</b>', $card);
        $this->assertStringContainsString('<small>U/O 2.5</small>', $card);
        $this->assertMatchesRegularExpression('~data-testid="home-final-verdict"[^>]*>Under<~', $card);
    }

    public function test_calendar_links_keep_the_g_g_selection(): void
    {
        $html = $this->html(['soglia' => 'gg']);

        $this->assertStringContainsString('soglia=gg&amp;date=2026-11-22"', $html);
        $this->assertStringContainsString('<input type="hidden" name="soglia" value="gg">', $html);   // date picker form
    }
}
