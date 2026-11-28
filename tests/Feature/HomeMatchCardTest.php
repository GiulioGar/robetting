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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** UI/UX phase 4.2 - match cards of the home (Concept B): 1X2 + GOAL O/U 2.5 from the STORED pre-match row, states, query budget. DB only. */
class HomeMatchCardTest extends TestCase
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

    private function match(string $status = 'scheduled', string $slug = 'serie-a', ?int $hg = null, ?int $ag = null, string $at = self::DAY . ' 18:00:00'): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => ucfirst($slug), 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => $status, 'home_score_ft' => $hg, 'away_score_ft' => $ag]);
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

    private function html(): string
    {
        return $this->get(route('home', ['date' => self::DAY], absolute: false))->assertOk()->getContent();
    }

    /** the card (anchor) of one match */
    private function card(string $html, FootballMatch $m): string
    {
        $from = strpos($html, 'href="' . route('matches.show', $m) . '"');
        $this->assertNotFalse($from, 'card present');

        return substr($html, $from, strpos($html, '</a>', $from) - $from);
    }

    public function test_scheduled_card_shows_1x2_with_bar_and_goal_over_under_from_the_stored_lambdas(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $expected = GoalMarketProbabilityCalculator::calculate(1.5, 1.1, GoalMarketProbabilityCalculator::effectiveLambda3(1.5, 1.1, 0.1))['total_goals']['2.5'];

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString('1 50%', $card);
        $this->assertStringContainsString('X 30%', $card);
        $this->assertStringContainsString('2 20%', $card);
        $this->assertStringContainsString('width: 50.0%', $card);
        $this->assertStringContainsString('data-testid="home-market"', $card);
        $this->assertStringContainsString('Over 2.5 ' . number_format($expected['over'] * 100, 0) . '%', $card);
        $this->assertStringContainsString('Under 2.5 ' . number_format($expected['under'] * 100, 0) . '%', $card);
        $this->assertStringNotContainsString('Pre-match', $card, 'a scheduled match shows the live estimate unlabelled');
        $this->assertStringContainsString('Programmata', $card);
    }

    public function test_1x2_and_goal_availability_are_independent(): void
    {
        $m = $this->match();
        $this->prediction($m, ['lambda3' => null]);

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString('data-testid="home-probs"', $card);
        $this->assertStringContainsString('data-testid="home-market-na"', $card);
        $this->assertStringNotContainsString('data-testid="home-market"', $card);
    }

    public function test_goal_is_hidden_for_a_row_that_is_not_candidate47_or_has_invalid_lambdas(): void
    {
        $bad = $this->match();
        $this->prediction($bad, ['lambda_home' => 0.0]);           // calculator rejects non-positive lambdas

        $card = $this->card($this->html(), $bad);

        $this->assertStringContainsString('data-testid="home-probs"', $card);
        $this->assertStringContainsString('data-testid="home-market-na"', $card);
    }

    public function test_live_card_keeps_minute_score_and_labels_the_original_prematch_estimate(): void
    {
        $m = $this->match('live');
        $m->update(['current_home_score' => 1, 'current_away_score' => 0, 'live_minute' => 63, 'live_status' => '2H']);
        $this->prediction($m);

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString("63'", $card);
        $this->assertStringContainsString('rb-pill--live', $card);
        $this->assertStringContainsString('1 - 0', $card);
        $this->assertStringContainsString('data-testid="home-prematch"', $card);
        $this->assertStringContainsString('1 50%', $card);
        $this->assertStringNotContainsString('data-actual', $card, 'no outcome highlight while the match is live');
    }

    public function test_finished_card_highlights_the_actual_outcome_without_judging_the_prediction(): void
    {
        $m = $this->match('finished', 'serie-a', 2, 1);          // home win, 3 goals -> Over 2.5
        $this->prediction($m, ['probability_home' => 0.20, 'probability_draw' => 0.30, 'probability_away' => 0.50]);   // the model favoured the away side

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString('2 - 1', $card);
        $this->assertStringContainsString('Pre-match', $card);
        $this->assertSame(2, substr_count($card, 'data-actual="1"'), 'one actual cell in 1X2 and one in GOAL');
        $this->assertMatchesRegularExpression('/rb-cell[^"]*rb-cell--actual[^>]*data-actual="1"[^>]*><span class="rb-cell__l">1<\/span>/', $card);
        $this->assertDoesNotMatchRegularExpression('/vincent|corrett|azzeccat|sbagliat|esatt/i', $card, 'no automatic hit/miss classification');
    }

    public function test_prediction_written_after_kickoff_or_for_finished_without_row_is_not_invented(): void
    {
        $late = $this->match('finished', 'serie-a', 1, 0);
        $this->prediction($late, ['generated_at' => $late->kickoff_at->copy()->addMinutes(10), 'probability_home' => 0.77]);
        $none = $this->match('finished', 'serie-a', 0, 0, self::DAY . ' 20:45:00');

        $html = $this->html();

        $this->assertStringNotContainsString('77%', $this->card($html, $late));
        foreach ([$late, $none] as $m) {
            $card = $this->card($html, $m);
            $this->assertStringContainsString('Analisi partita', $card);
            $this->assertStringContainsString('Previsione non disponibile', $card);
            $this->assertStringNotContainsString('Pre-match', $card);
        }
    }

    public function test_postponed_suspended_and_cancelled_show_the_status_and_no_result_or_probabilities(): void
    {
        $cards = [];
        foreach (['postponed' => 'Rinviata', 'suspended' => 'Sospesa', 'cancelled' => 'Annullata'] as $status => $label) {
            $m = $this->match($status);
            $this->prediction($m);
            $cards[$label] = $this->card($this->html(), $m);
        }

        foreach ($cards as $label => $card) {
            $this->assertStringContainsString($label, $card);
            $this->assertStringNotContainsString('home-probs', $card);
            $this->assertStringNotContainsString('50%', $card);
            $this->assertStringContainsString('Analisi partita', $card);
            $this->assertStringContainsString('rb-row__vs', $card);
            $this->assertStringNotContainsString('visually-hidden', $card, 'no score is invented');
        }
    }

    public function test_competitions_without_predictions_show_analysis_label_and_discreet_unavailability(): void
    {
        $m = $this->match('scheduled', 'netherlands-eredivisie');     // no stored row (e.g. a national league)

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString('Analisi partita', $card);
        $this->assertStringContainsString('Previsione non disponibile', $card);
        $this->assertStringNotContainsString('data-testid="home-market', $card);
    }

    public function test_uefa_cards_carry_the_experimental_out_of_sample_tag_and_core_cards_do_not(): void
    {
        $uefa = $this->match('scheduled', 'uefa-champions-league');
        $core = $this->match('scheduled', 'serie-a', null, null, self::DAY . ' 20:45:00');
        $this->prediction($uefa);
        $this->prediction($core);

        $html = $this->html();

        $this->assertStringContainsString('Sperimentale', $this->card($html, $uefa));
        $this->assertStringNotContainsString('Sperimentale', $this->card($html, $core));
    }

    public function test_column_headers_are_shared_per_competition_and_absent_without_predictions(): void
    {
        $a = $this->match('scheduled', 'serie-a');
        $b = $this->match('scheduled', 'serie-a', null, null, self::DAY . ' 20:45:00');
        $this->prediction($a);
        $this->prediction($b);
        $this->match('scheduled', 'netherlands-eredivisie');        // competition without any prediction

        $html = $this->html();
        $serie = substr($html, strpos($html, 'data-competition="serie-a"'), strpos($html, 'data-competition="netherlands-eredivisie"') - strpos($html, 'data-competition="serie-a"'));
        $eredivisie = substr($html, strpos($html, 'data-competition="netherlands-eredivisie"'));

        $this->assertSame(1, substr_count($serie, 'data-testid="home-cols"'), 'one shared header for the competition, not one per match');
        $this->assertSame(2, substr_count($serie, 'data-testid="home-probs"'));
        $this->assertStringContainsString('<span class="rb-cols__label">Probabilità 1X2</span>', $serie);
        $this->assertStringContainsString('<span class="rb-cols__label">GOAL 2.5</span>', $serie);
        $this->assertStringNotContainsString('data-testid="home-cols"', $eredivisie, 'no useless header where nothing is predicted');
    }

    public function test_goal_panel_puts_over_and_under_side_by_side_and_marks_the_higher_one_separately_from_the_actual_outcome(): void
    {
        $m = $this->match('finished', 'serie-a', 0, 1);            // 1 goal: Under happened
        $this->prediction($m, ['lambda_home' => 2.0, 'lambda_away' => 1.6]);   // high lambdas -> Over is the more probable side

        $card = $this->card($this->html(), $m);

        $this->assertSame(2, substr_count($card, 'class="rb-opt '), 'Over and Under, same structure');
        $this->assertMatchesRegularExpression('/rb-opt rb-opt--top [^>]*><span class="rb-opt__l">Over<\/span>/', $card, 'higher probability = Over');
        $this->assertMatchesRegularExpression('/rb-opt  rb-opt--actual[^>]*data-actual="1"[^>]*><span class="rb-opt__l">Under<\/span>/', $card, 'actual outcome = Under, a different element');
        $this->assertSame(2, substr_count($card, '<i class="'), 'two-segment proportional bar');
        $this->assertStringContainsString('rb-panel__bar', $card);
    }

    public function test_card_is_a_single_keyboard_reachable_link_with_decorative_chevron(): void
    {
        $m = $this->match();
        $this->prediction($m);

        $html = $this->html();

        $this->assertSame(1, substr_count($html, 'href="' . route('matches.show', $m) . '"'));
        $this->assertStringContainsString('class="rb-row__chev"', $html);
        $this->assertMatchesRegularExpression('/<svg class="rb-row__chev"[^>]*aria-hidden="true"/', $html);
        $this->assertMatchesRegularExpression('/aria-label="Probabilità 1X2 prepartita: 1 50%, X 30%, 2 20%"/', $html);
    }

    public function test_query_budget_does_not_grow_with_matches_and_no_feature_builder_runs(): void
    {
        $first = $this->match();
        $this->prediction($first);
        DB::enableQueryLog();
        $this->html();
        $few = count(DB::getQueryLog());

        for ($i = 0; $i < 10; $i++) {
            $m = $this->match($i % 2 ? 'finished' : 'scheduled', $i % 3 ? 'serie-a' : 'uefa-champions-league', $i % 2 ? 1 : null, $i % 2 ? 1 : null, self::DAY . ' 1' . $i . ':00:00');
            $this->prediction($m);
        }
        DB::flushQueryLog();
        $this->html();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($few, count($log), 'same number of queries with 11 matches as with 1');
        $this->assertSame([], array_values(array_filter($log, fn ($q) => str_contains($q['query'], 'match_statistics') || str_contains($q['query'], 'match_lineups'))), 'no statistics / feature queries on the home');
    }
}
